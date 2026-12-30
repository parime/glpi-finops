<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Finops;

use CommonITILActor;
use CommonITILObject;
use DbUtils;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Finops\Install\CostTables;
use Ticket;

/**
 * Rapport des coûts du support (issue #166) : coûts saisis dans GLPI sur les tickets, les problèmes et
 * les changements (temps, coût fixe, coût matériel) et durée de leurs tâches, par entité, catégorie,
 * groupe, technicien, demandeur ou type, et par mois. Lecture seule, dans la limite de ce que
 * l'utilisateur lit dans GLPI (SupportAccess).
 *
 * Règles de calcul, écrites à l'écran :
 * - un coût compte en entier dans le mois de sa date de début (sinon de fin, sinon de saisie), une
 *   tâche en entier dans le mois de sa date, même à cheval sur deux mois ;
 * - un élément qui a plusieurs techniciens, groupes ou demandeurs forme une ligne avec tous leurs
 *   noms : son coût n'est ni réparti ni compté plusieurs fois ;
 * - les coûts de GLPI n'ont pas de devise : celle réglée par défaut dans le plugin ;
 * - la durée des tâches et le temps des coûts sont deux saisies différentes, jamais additionnées.
 */
final class SupportCost
{
    public const DIMENSIONS = ['entity', 'category', 'group', 'technician', 'requester', 'type'];

    /** Axes de la répartition (showback) auxquels les coûts du support peuvent s'ajouter. */
    public const SHOWBACK_DIMENSIONS = [AllocationMath::DIMENSION_ENTITY, AllocationMath::DIMENSION_COST_CENTER];

    /** Lignes affichées au plus ; l'export les contient toutes. */
    public const MAX_ROWS = 200;

    /**
     * @return array<string, string>
     */
    public static function dimensions(): array
    {
        return [
            'entity'     => __('Entity (customer)', 'finops'),
            'category'   => __('Ticket category', 'finops'),
            'group'      => __('Assigned group', 'finops'),
            'technician' => __('Technician'),
            'requester'  => __('Requester', 'finops'),
            'type'       => __('Type', 'finops'),
        ];
    }

    /**
     * Période, regroupement et filtres nettoyés. Par défaut : six mois jusqu'au mois en cours et
     * l'entité active avec ses sous-entités.
     *
     * @param array<string, mixed> $input
     * @return array{from: string, to: string, by: string, entity: int, category: int, group: int,
     *     technician: int, requester: int}
     */
    public static function filters(array $input, int $activeEntity, ?string $today = null): array
    {
        $current = substr($today ?? date('Y-m-d'), 0, 7);
        $to = AllocationMath::month($input['to'] ?? null, $current);
        $from = AllocationMath::month($input['from'] ?? null, SupportMath::shift($to, -5));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $by = $input['by'] ?? '';
        $id = static fn (string $key): int => is_scalar($input[$key] ?? null) ? max(0, (int) $input[$key]) : 0;

        return [
            'from'       => SupportMath::months($from, $to)[0],
            'to'         => $to,
            'by'         => in_array($by, self::DIMENSIONS, true) ? $by : 'entity',
            'entity'     => isset($input['entity']) ? $id('entity') : $activeEntity,
            'category'   => $id('category'),
            'group'      => $id('group'),
            'technician' => $id('technician'),
            'requester'  => $id('requester'),
        ];
    }

    /**
     * Rapport : totaux, une ligne par valeur du regroupement et une par mois. Un montant ou une durée
     * que rien ne renseigne vaut null (« non saisi »), jamais 0. null si l'entité n'est pas accessible.
     *
     * @param array{from: string, to: string, by: string, entity: int, category: int, group: int,
     *     technician: int, requester: int} $filters
     * @return array{rows: list<array<string, mixed>>, months: list<array<string, mixed>>,
     *     total: array<string, mixed>, cells: list<array<string, mixed>>, currency: string,
     *     levels: array<string, array{cost: string, task: string}>, undated: array{cost: int, task: int}}|null
     */
    public static function report(array $filters): ?array
    {
        $scope = SupportAccess::scope($filters['entity'], true);
        if ($scope === null) {
            return null;
        }
        $cells = [];
        $levels = [];
        $undated = ['cost' => 0, 'task' => 0];
        foreach (array_keys(SupportAccess::TYPES) as $itemtype) {
            foreach (['cost', 'task'] as $kind) {
                $levels[$itemtype][$kind] = SupportAccess::level($itemtype, $kind);
                $where = self::where($itemtype, $kind, $filters, $scope);
                if ($where === null) {
                    continue;
                }
                foreach (self::aggregate($itemtype, $kind, $filters, $where) as $row) {
                    self::add($cells, $filters['by'], $itemtype, $kind, $row);
                }
                $undated[$kind] += self::undated($itemtype, $kind, $where);
            }
        }

        return self::present($cells, $filters) + [
            'currency' => Config::defaultCurrency(), 'levels' => $levels, 'undated' => $undated,
        ];
    }

    /**
     * Ce que l'utilisateur ne lit pas, ou en partie seulement, en clair pour l'écran.
     *
     * @param array<string, array{cost: string, task: string}> $levels
     * @return array{hidden: list<string>, partial: list<string>}
     */
    public static function missing(array $levels): array
    {
        $missing = [SupportAccess::NONE => [], SupportAccess::PARTIAL => [], SupportAccess::FULL => []];
        foreach ($levels as $itemtype => $byKind) {
            foreach ($byKind as $kind => $level) {
                $missing[$level][] = sprintf(
                    $kind === 'cost' ? __('costs (%s)', 'finops') : __('tasks (%s)', 'finops'),
                    $itemtype::getTypeName(2)
                );
            }
        }

        return ['hidden' => $missing[SupportAccess::NONE], 'partial' => $missing[SupportAccess::PARTIAL]];
    }

    /**
     * Critères communs : droits, entités du client et filtres.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @param array<string, int|string> $filters
     * @param list<int> $scope
     * @return array<mixed>|null
     */
    private static function where(string $itemtype, string $kind, array $filters, array $scope): ?array
    {
        $where = $kind === 'cost' ? SupportAccess::costs($itemtype) : SupportAccess::tasks($itemtype);
        if ($where === null) {
            return null;
        }
        $table = $itemtype::getTable();
        $where[] = [$table . '.entities_id' => $scope];
        if ($filters['category'] > 0) {
            $where[] = [$table . '.itilcategories_id' => array_values(
                getSonsOf('glpi_itilcategories', (int) $filters['category'])
            )];
        }
        if ($filters['group'] > 0) {
            $where[] = SupportAccess::actorIn(
                $itemtype,
                'group',
                [(int) $filters['group']],
                [CommonITILActor::ASSIGN]
            );
        }
        if ($filters['requester'] > 0) {
            $where[] = SupportAccess::actorIn(
                $itemtype,
                'user',
                [(int) $filters['requester']],
                [CommonITILActor::REQUESTER]
            );
        }
        if ($filters['technician'] > 0) {
            // Une tâche a son propre technicien ; un coût suit les techniciens affectés à l'élément.
            $where[] = $kind === 'task'
                ? [SupportAccess::table($itemtype, 'task') . '.users_id_tech' => (int) $filters['technician']]
                : SupportAccess::actorIn(
                    $itemtype,
                    'user',
                    [(int) $filters['technician']],
                    [CommonITILActor::ASSIGN]
                );
        }

        return $where;
    }

    /**
     * Coûts ou tâches agrégés en base par mois et par valeur du regroupement. Le tarif horaire d'un
     * coût fait partie du regroupement : durée x tarif se calcule ensuite, sans expression SQL.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @param array<string, int|string> $filters
     * @param array<mixed> $where
     * @return iterable<array<string, mixed>>
     */
    private static function aggregate(string $itemtype, string $kind, array $filters, array $where): iterable
    {
        global $DB;

        $table = SupportAccess::table($itemtype, $kind);
        $lastDay = SupportMath::lastDay((string) $filters['to']);
        $where[] = self::between($table, $kind, $filters['from'] . '-01', $lastDay);
        [$column, $join] = self::dimension($itemtype, $kind, (string) $filters['by']);
        $date = $kind === 'cost'
            ? QueryFunction::coalesce(array_map(
                static fn (string $field): string => $table . '.' . $field,
                self::costDates($table)
            ))
            : $table . '.date';
        $select = [QueryFunction::dateFormat($date, '%Y-%m', 'support_month')];
        $groups = ['support_month'];
        if ($column !== null) {
            $select[] = $column . ' AS dimension_key';
            $groups[] = 'dimension_key';
        }
        if ($kind === 'cost') {
            $select[] = $table . '.cost_time';
            $groups[] = $table . '.cost_time';
            $select['SUM'] = [
                $table . '.actiontime AS seconds', $table . '.cost_fixed AS fixed',
                $table . '.cost_material AS material',
            ];
        } else {
            // Tâches dont la durée est saisie : les autres sont signalées, pas comptées pour 0 heure.
            $select[] = QueryFunction::count(
                QueryFunction::nullif($table . '.actiontime', new QueryExpression('0')),
                false,
                'timed'
            );
            $select['SUM'] = $table . '.actiontime AS seconds';
        }
        $select['COUNT'] = $table . '.id AS nb';

        return $DB->request([
            'SELECT'     => $select,
            'FROM'       => $table,
            'INNER JOIN' => self::itemJoin($itemtype, $table),
            'LEFT JOIN'  => $join,
            'WHERE'      => $where,
            'GROUPBY'    => $groups,
        ]);
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     * @return array<string, mixed>
     */
    private static function itemJoin(string $itemtype, string $table): array
    {
        return [$itemtype::getTable() => ['ON' => [
            $itemtype::getTable() => 'id',
            $table                => $itemtype::getForeignKeyField(),
        ]]];
    }

    /**
     * Colonne du regroupement et jointure qui la fournit. Acteurs : tous ceux d'un élément en une
     * seule valeur (« 4,12 »), pour qu'un coût reste sur une seule ligne.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return array{0: string|null, 1: array<mixed>}
     */
    private static function dimension(string $itemtype, string $kind, string $by): array
    {
        if ($by === 'type') {
            return [null, []];
        }
        if ($by === 'entity' || $by === 'category') {
            return [$itemtype::getTable() . ($by === 'entity' ? '.entities_id' : '.itilcategories_id'), []];
        }
        if ($by === 'technician' && $kind === 'task') {
            return [SupportAccess::table($itemtype, 'task') . '.users_id_tech', []];
        }
        $actors = SupportAccess::table($itemtype, $by === 'group' ? 'group' : 'user');
        $field = $by === 'group' ? 'groups_id' : 'users_id';
        $key = $itemtype::getForeignKeyField();

        return ['actors.ids', [[
            'TABLE' => new QuerySubQuery([
                'SELECT'  => [$key, QueryFunction::groupConcat($field, ',', true, $field, 'ids')],
                'FROM'    => $actors,
                'WHERE'   => [
                    'type' => $by === 'requester' ? CommonITILActor::REQUESTER : CommonITILActor::ASSIGN,
                ],
                'GROUPBY' => $key,
            ], 'actors'),
            'ON'    => ['actors' => $key, $itemtype::getTable() => 'id'],
        ]]];
    }

    /**
     * Dates d'un coût, par ordre de préférence. Le jour de saisie n'existe pas dans GLPI 11 : un coût
     * sans date de début ni de fin n'y est dans aucun mois et il est signalé.
     *
     * @return list<string>
     */
    private static function costDates(string $table): array
    {
        global $DB;

        $dates = ['begin_date', 'end_date'];
        if ($DB->fieldExists($table, 'date_creation')) {
            $dates[] = 'date_creation';
        }

        return $dates;
    }

    /**
     * Coûts ou tâches de la période. Coût : date de début, sinon de fin, sinon de saisie.
     *
     * @return array<mixed>
     */
    public static function between(string $table, string $kind, string $first, string $last): array
    {
        $range = static fn (string $field, bool $time): array => [
            [$field => ['>=', $time ? $first . ' 00:00:00' : $first]],
            [$field => ['<=', $time ? $last . ' 23:59:59' : $last]],
        ];
        if ($kind === 'task') {
            return $range($table . '.date', true);
        }

        $or = [];
        $before = [];
        foreach (self::costDates($table) as $field) {
            $or[] = [...$before, ...$range($table . '.' . $field, $field === 'date_creation')];
            $before[] = [$table . '.' . $field => null];
        }

        return ['OR' => $or];
    }

    /**
     * Coûts ou tâches sans aucune date : dans aucun mois, donc signalés.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @param array<mixed> $where
     */
    private static function undated(string $itemtype, string $kind, array $where): int
    {
        global $DB;

        $table = SupportAccess::table($itemtype, $kind);
        $fields = $kind === 'cost' ? self::costDates($table) : ['date'];
        foreach ($fields as $field) {
            $where[] = [$table . '.' . $field => null];
        }

        return (int) $DB->request([
            'COUNT'      => 'nb',
            'FROM'       => $table,
            'INNER JOIN' => self::itemJoin($itemtype, $table),
            'WHERE'      => $where,
        ])->current()['nb'];
    }

    /**
     * Ajoute une ligne agrégée à sa case (mois, valeur du regroupement).
     *
     * @param array<string, array<string, mixed>> $cells
     * @param array<string, mixed> $row
     */
    private static function add(array &$cells, string $by, string $itemtype, string $kind, array $row): void
    {
        $key = $by === 'type' ? $itemtype : (string) ($row['dimension_key'] ?? '');
        $month = (string) $row['support_month'];
        $index = $month . ' ' . $key;
        $cells[$index] ??= ['month' => $month, 'key' => $key] + self::EMPTY;
        $cell = &$cells[$index];
        if ($kind === 'cost') {
            $cell['time'] += (int) $row['seconds'] * (float) $row['cost_time'] / 3600;
            $cell['fixed'] += (float) $row['fixed'];
            $cell['material'] += (float) $row['material'];
            $cell['costs'] += (int) $row['nb'];

            return;
        }
        $cell['seconds'] += (int) $row['seconds'];
        $cell['tasks'] += (int) $row['nb'];
        $cell['untimed'] += (int) $row['nb'] - (int) $row['timed'];
    }

    private const EMPTY = [
        'time' => 0.0, 'fixed' => 0.0, 'material' => 0.0, 'costs' => 0, 'seconds' => 0, 'tasks' => 0, 'untimed' => 0,
    ];

    /**
     * @param array<string, array<string, mixed>> $cells
     * @param array<string, int|string> $filters
     * @return array{rows: list<array<string, mixed>>, months: list<array<string, mixed>>,
     *     total: array<string, mixed>, cells: list<array<string, mixed>>}
     */
    private static function present(array $cells, array $filters): array
    {
        $sums = [];
        $months = array_fill_keys(
            SupportMath::months((string) $filters['from'], (string) $filters['to']),
            self::EMPTY
        );
        $total = self::EMPTY;
        foreach ($cells as $cell) {
            $sums[$cell['key']] ??= self::EMPTY;
            $months[$cell['month']] ??= self::EMPTY;
            foreach (array_keys(self::EMPTY) as $field) {
                $sums[$cell['key']][$field] += $cell[$field];
                $months[$cell['month']][$field] += $cell[$field];
                $total[$field] += $cell[$field];
            }
        }
        $labels = self::labels((string) $filters['by'], array_map('strval', array_keys($sums)));
        $rows = [];
        foreach ($sums as $key => $sum) {
            $rows[] = ['label' => $labels[$key]] + self::known($sum);
        }
        usort($rows, static fn (array $a, array $b): int => [$b['total'] ?? -1.0, $b['hours'] ?? -1.0, $a['label']]
            <=> [$a['total'] ?? -1.0, $a['hours'] ?? -1.0, $b['label']]);
        ksort($months);
        $trend = [];
        $previous = null;
        foreach ($months as $month => $sum) {
            $line = ['month' => (string) $month] + self::known($sum);
            $line['change'] = SupportMath::change($previous, $line['total']);
            $previous = $line['total'];
            $trend[] = $line;
        }
        ksort($cells, SORT_STRING);
        $details = [];
        foreach ($cells as $cell) {
            $details[] = ['month' => $cell['month'], 'label' => $labels[$cell['key']]] + self::known($cell);
        }

        return ['rows' => $rows, 'months' => $trend, 'total' => self::known($total), 'cells' => $details];
    }

    /**
     * Montants et heures d'une somme ; null quand aucun coût ou aucune durée n'est saisi.
     *
     * @param array<string, mixed> $sum
     * @return array<string, mixed>
     */
    private static function known(array $sum): array
    {
        $cost = $sum['costs'] > 0;

        return [
            'time'     => $cost ? round($sum['time'], 2) : null,
            'fixed'    => $cost ? round($sum['fixed'], 2) : null,
            'material' => $cost ? round($sum['material'], 2) : null,
            'total'    => $cost ? round($sum['time'] + $sum['fixed'] + $sum['material'], 2) : null,
            'costs'    => $sum['costs'],
            'hours'    => $sum['tasks'] > $sum['untimed'] ? SupportMath::hours($sum['seconds']) : null,
            'tasks'    => $sum['tasks'],
            'untimed'  => $sum['untimed'],
        ];
    }

    /**
     * Libellé de chaque valeur du regroupement.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    private static function labels(string $by, array $keys): array
    {
        if ($by === 'type') {
            $labels = [];
            foreach ($keys as $key) {
                $labels[$key] = $key::getTypeName(2);
            }

            return $labels;
        }
        $ids = [];
        foreach ($keys as $key) {
            foreach (explode(',', $key) as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if ($by !== 'entity') {
            unset($ids[0]);
        }
        $ids = array_values($ids);
        $names = match ($by) {
            'entity'   => SupportNames::tree('glpi_entities', $ids),
            'category' => SupportNames::tree('glpi_itilcategories', $ids),
            'group'    => SupportNames::tree('glpi_groups', $ids),
            default    => SupportNames::users($ids),
        };
        $none = match ($by) {
            'category'   => __('Without category', 'finops'),
            'group'      => __('Without assigned group', 'finops'),
            'technician' => __('Without technician', 'finops'),
            default      => __('Without requester in GLPI', 'finops'),
        };
        $labels = [];
        foreach ($keys as $key) {
            $labels[$key] = implode(' + ', array_map(
                static fn (string $id): string => $names[(int) $id] ?? $none,
                explode(',', $key)
            ));
        }

        return $labels;
    }

    /**
     * Export CSV : une ligne par mois et par valeur du regroupement (tableau croisé possible dans un
     * tableur), cellule vide pour ce qui n'est pas saisi.
     *
     * @param array<string, mixed> $report Résultat de report().
     */
    public static function csv(array $report, string $by): string
    {
        $rows = [];
        foreach ($report['cells'] as $cell) {
            $rows[] = [
                $cell['month'], $cell['label'], $cell['time'] ?? '', $cell['fixed'] ?? '', $cell['material'] ?? '',
                $cell['total'] ?? '', $cell['total'] === null ? '' : $report['currency'], $cell['costs'],
                $cell['hours'] ?? '', $cell['tasks'], $cell['untimed'],
            ];
        }

        return AccountingCsv::build([
            __('Month', 'finops'), self::dimensions()[$by], __('Time cost', 'finops'), __('Fixed cost', 'finops'),
            __('Material cost', 'finops'), __('Total', 'finops'), __('Currency', 'finops'),
            __('Number of costs entered', 'finops'), __('Task time (hours)', 'finops'),
            __('Number of tasks', 'finops'), __('Tasks without duration', 'finops'),
        ], $rows, AccountingCsv::DEFAULTS);
    }

    /**
     * Coûts du support au format des lignes de coût de la répartition (Allocation::showback()) :
     * entité de l'élément, et centre de coût porté par les ressources FinOps rattachées aux
     * matériels de l'élément.
     *
     * @return list<array{currency: string, entities_id: int, tags: string, total: float}>
     */
    public static function showbackLines(string $from, string $to): array
    {
        // Étiquettes virtuelles (issue #168) : un mois clos se calcule à part, avec ses propres règles.
        $virtual = VirtualTagResolver::forPeriod([Allocation::costCenterTag()], $from, $to);
        $lines = [];
        foreach ($virtual->segments($from, $to) as $segment) {
            array_push($lines, ...self::segmentLines($segment, $virtual));
        }

        return $lines;
    }

    /**
     * @param array{from: string, to: string, month: string} $segment
     * @return list<array{currency: string, entities_id: int, tags: string, total: float}>
     */
    private static function segmentLines(array $segment, VirtualTagResolver $virtual): array
    {
        global $DB;

        $tag = Allocation::costCenterTag();
        $lines = [];
        foreach (array_keys(SupportAccess::TYPES) as $itemtype) {
            $where = SupportAccess::costs($itemtype);
            if ($where === null) {
                continue;
            }
            $table = SupportAccess::table($itemtype, 'cost');
            if ($itemtype === Ticket::class) {
                // Coûts écrits depuis un forfait dont le contrat est déjà compté (issue #156).
                $where[] = ['NOT' => [$table . '.id' => TimeCreditCosts::alreadyPaid()]];
            }
            $where[] = self::between($table, 'cost', $segment['from'] . '-01', SupportMath::lastDay($segment['to']));
            $key = $itemtype::getForeignKeyField();
            $rows = iterator_to_array($DB->request([
                'SELECT'     => [
                    $itemtype::getTable() . '.entities_id', $table . '.cost_time', 'assets.resources',
                    'SUM' => [
                        $table . '.actiontime AS seconds', $table . '.cost_fixed AS fixed',
                        $table . '.cost_material AS material',
                    ],
                ],
                'FROM'       => $table,
                'INNER JOIN' => self::itemJoin($itemtype, $table),
                'LEFT JOIN'  => [[
                    'TABLE' => new QuerySubQuery(self::assetResources($itemtype) + [
                        'SELECT'  => [
                            $key,
                            QueryFunction::groupConcat(
                                CostTables::RESOURCES . '.id',
                                ',',
                                true,
                                CostTables::RESOURCES . '.id',
                                'resources'
                            ),
                        ],
                        'GROUPBY' => $key,
                    ], 'assets'),
                    'ON'    => ['assets' => $key, $itemtype::getTable() => 'id'],
                ]],
                'WHERE'      => $where,
                'GROUPBY'    => [
                    $itemtype::getTable() . '.entities_id', $table . '.cost_time', 'assets.resources',
                ],
            ]), false);
            $centers = self::costCenters(array_map(
                static fn (array $row): string => (string) ($row['resources'] ?? ''),
                $rows
            ), $tag, $virtual, $segment['month']);
            foreach ($rows as $row) {
                $center = $centers[(string) ($row['resources'] ?? '')];
                $lines[] = [
                    'currency'    => Config::defaultCurrency(),
                    'entities_id' => (int) $row['entities_id'],
                    'tags'        => $center === '' ? '' : (string) json_encode([$tag => $center]),
                    'total'       => (int) $row['seconds'] * (float) $row['cost_time'] / 3600
                        + (float) $row['fixed'] + (float) $row['material'],
                ];
            }
        }

        return $lines;
    }

    /**
     * Ressources FinOps (entités de la session) rattachées aux matériels d'un type d'élément.
     *
     * @param class-string<CommonITILObject> $itemtype
     * @return array<string, mixed>
     */
    private static function assetResources(string $itemtype): array
    {
        global $DB;

        $assets = SupportAccess::table($itemtype, 'asset');
        $resources = CostTables::RESOURCES;

        return [
            'FROM'       => $assets,
            'INNER JOIN' => [$resources => ['ON' => [
                $resources => 'items_id',
                $assets    => 'items_id',
                ['AND' => [$resources . '.itemtype' => new QueryExpression($DB::quoteName($assets . '.itemtype'))]],
            ]]],
            'WHERE'      => (new DbUtils())->getEntitiesRestrictCriteria($resources, '', '', false),
        ];
    }

    /**
     * Centre de coût de chaque liste de ressources (« 4,12 ») : celui qu'elles portent, vide si elles
     * n'en portent aucun ou plusieurs différents (le coût reste alors « non affecté »).
     *
     * @param list<string> $lists
     * @param string $closedMonth Mois clos dont les règles s'appliquent, vide pour les règles en cours.
     * @return array<string, string>
     */
    private static function costCenters(
        array $lists,
        string $tag,
        VirtualTagResolver $virtual,
        string $closedMonth = ''
    ): array {
        global $DB;

        $centers = [];
        $ids = SupportRates::ids(explode(',', implode(',', $lists)));
        if ($ids !== []) {
            $rows = $DB->request([
                'SELECT' => [
                    'id', 'entities_id', 'provider', 'account', 'service', 'region', 'resource', 'tags',
                    new QueryExpression($DB::quoteValue($closedMonth), 'usage_month'),
                ],
                'FROM'   => CostTables::RESOURCES,
                'WHERE'  => ['id' => $ids],
            ]);
            foreach ($virtual->apply($rows) as $row) {
                $centers[(int) $row['id']] = AllocationMath::dimensionValue(
                    $row,
                    AllocationMath::DIMENSION_COST_CENTER,
                    $tag
                );
            }
        }
        $found = ['' => ''];
        foreach ($lists as $list) {
            $values = [];
            foreach (explode(',', $list) as $id) {
                $center = $centers[(int) $id] ?? '';
                if ($center !== '') {
                    $values[AllocationMath::groupKey($center)] = $center;
                }
            }
            $found[$list] = count($values) === 1 ? (string) reset($values) : '';
        }

        return $found;
    }

    /**
     * Centre de coût des tickets d'un relevé.
     *
     * @param list<int> $tickets
     * @return array<int, string>
     */
    public static function ticketCostCenters(array $tickets): array
    {
        global $DB;

        if ($tickets === []) {
            return [];
        }
        $criteria = self::assetResources(Ticket::class);
        $criteria['WHERE'][] = [SupportAccess::table(Ticket::class, 'asset') . '.tickets_id' => $tickets];
        $lists = [];
        $rows = $DB->request(['SELECT' => ['tickets_id', CostTables::RESOURCES . '.id']] + $criteria);
        foreach ($rows as $row) {
            $lists[(int) $row['tickets_id']][] = (int) $row['id'];
        }
        $lists = array_map(static fn (array $ids): string => implode(',', $ids), $lists);
        $tag = Allocation::costCenterTag();
        $centers = self::costCenters(array_values($lists), $tag, VirtualTagResolver::forResources([$tag]));

        return array_map(static fn (string $list): string => $centers[$list], $lists);
    }
}
