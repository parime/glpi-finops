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

use DbUtils;
use Dropdown;
use GlpiPlugin\Finops\Install\CostTables;

/**
 * Showback et chargeback (issue #7) à partir des coûts importés, toujours limités aux entités de la
 * session et jamais additionnés entre devises (un relevé par devise) :
 * - showback : consommation par entité, centre de coût, étiquette, service, fournisseur ou compte sur
 *   une période de mois, avec la ligne « non affecté » (coûts qui ne portent pas la valeur) ;
 * - chargeback : relevé d'une règle de refacturation, coûts directs de chaque destinataire plus sa
 *   part des coûts partagés, et le reste non réparti toujours affiché.
 * Lecture seule : aucun montant n'est écrit dans GLPI (ni budget, ni comptabilité).
 */
final class Allocation
{
    /** Clé de regroupement de la ligne « non affecté » (jamais une valeur d'étiquette : vide). */
    public const UNALLOCATED = '';

    /**
     * Période par défaut : le dernier mois présent dans les coûts des entités de la session (le mois
     * en cours sans donnée).
     *
     * @return array{from: string, to: string}
     */
    public static function defaultPeriod(): array
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['MAX' => 'usage_month AS last'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => self::sessionWhere(),
        ])->current();
        $month = (string) ($row['last'] ?? '');
        if ($month === '') {
            $month = date('Y-m');
        }

        return ['from' => $month, 'to' => $month];
    }

    /**
     * Période choisie (mois de début et de fin, AAAA-MM), remise dans l'ordre.
     *
     * @param array<string, mixed> $input
     * @return array{from: string, to: string}
     */
    public static function period(array $input): array
    {
        $default = self::defaultPeriod();
        $from = AllocationMath::month($input['from'] ?? null, $default['from']);
        $to = AllocationMath::month($input['to'] ?? null, $default['to']);

        return $from <= $to ? ['from' => $from, 'to' => $to] : ['from' => $to, 'to' => $from];
    }

    /**
     * Showback : coût de chaque valeur de l'axe sur la période, par devise, du plus cher au moins
     * cher, la ligne « non affecté » à part. $extra ajoute des lignes au même format que les coûts
     * importés (coûts du support, issue #166).
     *
     * @param iterable<array<string, mixed>> $extra
     * @return list<array{currency: string, rows: list<array{key: string, label: string, cost: float,
     *     share: float}>, unallocated: float, unallocated_share: float, total: float}>
     */
    public static function showback(
        string $from,
        string $to,
        string $dimension,
        string $tagKey = '',
        iterable $extra = []
    ): array {
        $tagKey = self::tagKey($dimension, $tagKey);
        $sums = [];
        $labels = [];
        $lineSets = [self::lines($from, $to, [$tagKey], null, self::readsNamespace($dimension, $tagKey)), $extra];
        foreach ($lineSets as $lines) {
            foreach ($lines as $line) {
                $value = AllocationMath::dimensionValue($line, $dimension, $tagKey);
                $key = AllocationMath::groupKey($value);
                $currency = (string) $line['currency'];
                $sums[$currency][$key] = ($sums[$currency][$key] ?? 0.0) + (float) $line['total'];
                $labels[$key] ??= $value;
            }
        }
        ksort($sums);
        $tables = [];
        foreach ($sums as $currency => $byKey) {
            $total = round(array_sum($byKey), 4);
            $unallocated = round($byKey[self::UNALLOCATED] ?? 0.0, 4);
            unset($byKey[self::UNALLOCATED]);
            arsort($byKey);
            $rows = [];
            foreach ($byKey as $key => $cost) {
                $rows[] = [
                    'key'   => (string) $key,
                    'label' => self::label($dimension, (string) $labels[$key]),
                    'cost'  => round($cost, 4),
                    'share' => AllocationMath::share($cost, $total),
                ];
            }
            $tables[] = [
                'currency'          => (string) $currency,
                'rows'              => $rows,
                'unallocated'       => $unallocated,
                'unallocated_share' => AllocationMath::share($unallocated, $total),
                'total'             => $total,
            ];
        }

        return $tables;
    }

    /**
     * Chargeback : relevé d'une règle sur la période, par devise. Coûts directs de chaque
     * destinataire ; coûts partagés (non affectés et portée partagée de la règle) répartis selon la
     * règle ; reste non réparti affiché.
     *
     * @param array<string, mixed> $rule Ligne de la table des règles.
     * @return list<array{currency: string, rows: list<array{key: string, label: string, direct: float,
     *     shared: float, total: float, share: float}>, shared: float, unallocated: float, total: float}>
     */
    public static function chargeback(array $rule, string $from, string $to): array
    {
        $dimension = (string) $rule['dimension'];
        $tagKey = self::tagKey($dimension, (string) $rule['tag_key']);
        $costCenterTag = self::costCenterTag();
        $entities = (int) $rule['is_recursive'] === 1
            ? array_values(getSonsOf('glpi_entities', (int) $rule['entities_id']))
            : [(int) $rule['entities_id']];
        // Étiquettes que lit la règle : destinataires, et portée des coûts partagés.
        $names = [$tagKey];
        if ((string) $rule['shared_scope'] === CostBudget::SCOPE_COST_CENTER) {
            $names[] = $costCenterTag;
        } elseif ((string) $rule['shared_scope'] === CostBudget::SCOPE_TAG) {
            $names[] = explode('=', (string) $rule['shared_value'], 2)[0];
        }
        $direct = [];
        $shared = [];
        $labels = [];
        $byNamespace = self::readsNamespace($dimension, $tagKey);
        foreach (self::lines($from, $to, $names, $entities, $byNamespace) as $line) {
            $currency = (string) $line['currency'];
            $direct[$currency] ??= [];
            $shared[$currency] ??= 0.0;
            $value = AllocationMath::dimensionValue($line, $dimension, $tagKey);
            $key = AllocationMath::groupKey($value);
            if (
                $key === self::UNALLOCATED
                || AllocationMath::matchesShared(
                    $line,
                    (string) $rule['shared_scope'],
                    (string) $rule['shared_value'],
                    $costCenterTag
                )
            ) {
                $shared[$currency] += (float) $line['total'];
                continue;
            }
            $direct[$currency][$key] = ($direct[$currency][$key] ?? 0.0) + (float) $line['total'];
            $labels[$key] ??= $value;
        }
        $keys = AllocationMath::parseKeys((string) ($rule['allocation_keys'] ?? '')) ?? [];
        if ($dimension === AllocationMath::DIMENSION_ENTITY) {
            $keys = self::entityKeys($keys);
        }
        foreach ($keys as $key => $entry) {
            $labels[$key] ??= $entry['label'];
        }
        ksort($direct);
        $tables = [];
        foreach ($direct as $currency => $byKey) {
            $result = AllocationMath::allocate($byKey, round($shared[$currency], 4), (string) $rule['method'], $keys);
            $total = round(array_sum($byKey) + $shared[$currency], 4);
            $rows = [];
            foreach ($result['rows'] as $key => $row) {
                $rows[] = [
                    'key'    => (string) $key,
                    'label'  => self::label($dimension, (string) ($labels[$key] ?? $key)),
                    'direct' => $row['direct'],
                    'shared' => $row['shared'],
                    'total'  => $row['total'],
                    'share'  => AllocationMath::share($row['total'], $total),
                ];
            }
            usort(
                $rows,
                static fn (array $a, array $b): int => [$b['total'], $a['label']] <=> [$a['total'], $b['label']]
            );
            $tables[] = [
                'currency'    => (string) $currency,
                'rows'        => $rows,
                'shared'      => round($shared[$currency], 4),
                'unallocated' => $result['unallocated'],
                'total'       => $total,
            ];
        }

        return $tables;
    }

    /**
     * Relevé en CSV (séparateur point-virgule, montants à point décimal), une section par devise.
     * Showback : destinataire, coût, part ; chargeback : destinataire, coûts directs, part des coûts
     * partagés, total, part. La ligne « non affecté » termine chaque devise.
     *
     * @param list<array<string, mixed>> $tables Résultat de showback() ou chargeback().
     * @param array<string, string> $context En-têtes de contexte (libellé => valeur).
     */
    public static function csv(array $tables, bool $chargeback, array $context): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        $put = static function (array $cells) use ($stream): void {
            fputcsv($stream, AccountingCsv::neutralizeRow(array_map(
                static fn ($cell): mixed => is_float($cell) ? number_format($cell, 4, '.', '') : $cell,
                $cells
            )), ';', '"', '');
        };
        foreach ($context as $label => $value) {
            $put([$label, $value]);
        }
        $unallocated = __('Unallocated', 'finops');
        foreach ($tables as $table) {
            $put([]);
            if ($chargeback) {
                $put([
                    __('Recipient', 'finops'), __('Direct costs', 'finops'), __('Share of the shared costs', 'finops'),
                    __('Total', 'finops'), __('Share (%)', 'finops'), __('Currency', 'finops'),
                ]);
                foreach ($table['rows'] as $row) {
                    $put([
                        $row['label'], $row['direct'], $row['shared'], $row['total'], $row['share'], $table['currency'],
                    ]);
                }
                $put([$unallocated, 0.0, $table['unallocated'], $table['unallocated'],
                    AllocationMath::share($table['unallocated'], $table['total']), $table['currency']]);
            } else {
                $put([
                    __('Recipient', 'finops'), __('Cost', 'finops'),
                    __('Share (%)', 'finops'), __('Currency', 'finops'),
                ]);
                foreach ($table['rows'] as $row) {
                    $put([$row['label'], $row['cost'], $row['share'], $table['currency']]);
                }
                $put([$unallocated, $table['unallocated'], $table['unallocated_share'], $table['currency']]);
            }
            $put($chargeback
                ? [__('Total', 'finops'), '', '', $table['total'], '', $table['currency']]
                : [__('Total', 'finops'), $table['total'], '', $table['currency']]);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        // Marque d'ordre des octets : les tableurs lisent les accents en UTF-8.
        return "\u{FEFF}" . $csv;
    }

    /**
     * Coûts de la période agrégés par devise, entité, fournisseur, compte, service et jeu
     * d'étiquettes, dans les entités de la session (et parmi $entities si donné). Les étiquettes
     * virtuelles (issue #168) parmi $names remplacent celles du fournisseur, montants inchangés.
     * $byNamespace : le coût des nœuds d'un cluster Kubernetes est réparti entre ses namespaces (issue
     * #131), total inchangé.
     *
     * @param list<string> $names Étiquettes lues par l'appelant.
     * @param list<int>|null $entities
     * @return iterable<array<string, mixed>>
     */
    private static function lines(
        string $from,
        string $to,
        array $names,
        ?array $entities = null,
        bool $byNamespace = false
    ): iterable {
        global $DB;

        $where = [
            ['usage_month' => ['>=', $from]],
            ['usage_month' => ['<=', $to]],
        ];
        $session = self::sessionWhere();
        if ($session !== []) {
            $where[] = $session;
        }
        if ($entities !== null) {
            $where[] = ['entities_id' => $entities === [] ? [-1] : $entities];
        }

        $virtual = VirtualTagResolver::forPeriod($names, $from, $to);
        $columns = $virtual->columns(['currency', 'entities_id', 'provider', 'account', 'service', 'tags']);
        $clusters = $byNamespace ? OpenCostSplit::forPeriod($from, $to) : null;
        if ($clusters !== null && $clusters->isActive()) {
            $columns = array_values(array_unique([...$columns, 'usage_month']));
        }

        $lines = $virtual->apply($DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => $where,
            'GROUPBY' => $columns,
        ]));

        return $clusters === null ? $lines : $clusters->apply($lines);
    }

    /** L'axe est-il l'étiquette « namespace » (issue #131) ? */
    private static function readsNamespace(string $dimension, string $tagKey): bool
    {
        return $dimension === AllocationMath::DIMENSION_TAG
            && AllocationMath::groupKey($tagKey) === OpenCostMath::TAG;
    }

    /**
     * Étiquette lue pour l'axe : celle du centre de coût (configuration) ou celle de la règle.
     */
    private static function tagKey(string $dimension, string $tagKey): string
    {
        return match ($dimension) {
            AllocationMath::DIMENSION_COST_CENTER => self::costCenterTag(),
            AllocationMath::DIMENSION_TAG         => trim($tagKey),
            default                               => '',
        };
    }

    /**
     * Étiquette qui porte le centre de coût (configuration), aussi lue par l'export comptable.
     */
    public static function costCenterTag(): string
    {
        return TagPolicy::parseList(Config::load()['cost_center_tag'])[0] ?? 'cost-center';
    }

    /**
     * Libellé d'un destinataire : nom complet de l'entité, sinon la valeur telle qu'importée.
     */
    private static function label(string $dimension, string $value): string
    {
        if ($dimension === AllocationMath::DIMENSION_ENTITY && ctype_digit($value)) {
            return Dropdown::getDropdownName('glpi_entities', (int) $value);
        }

        return $dimension === AllocationMath::DIMENSION_TAG ? OpenCostMath::label($value) : $value;
    }

    /**
     * Clé manuelle sur l'axe entité : destinataires écrits par identifiant, nom ou nom complet,
     * rapportés à l'identifiant de l'entité (seulement les entités de la session).
     *
     * @param array<string, array{label: string, percent: float}> $keys
     * @return array<string, array{label: string, percent: float}>
     */
    private static function entityKeys(array $keys): array
    {
        global $DB;

        $names = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'completename'],
            'FROM'   => 'glpi_entities',
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria('glpi_entities', '', '', false),
        ]);
        foreach ($iterator as $row) {
            $names[(string) (int) $row['id']] = (string) (int) $row['id'];
            $names[AllocationMath::groupKey((string) $row['name'])] ??= (string) (int) $row['id'];
            $names[AllocationMath::groupKey((string) $row['completename'])] = (string) (int) $row['id'];
        }
        $out = [];
        foreach ($keys as $key => $entry) {
            $id = $names[$key] ?? (string) $key;
            $out[$id] = [
                'label'   => $entry['label'],
                'percent' => round(($out[$id]['percent'] ?? 0.0) + $entry['percent'], 4),
            ];
        }

        return $out;
    }

    /**
     * @return array<mixed>
     */
    private static function sessionWhere(): array
    {
        return (new DbUtils())->getEntitiesRestrictCriteria(CostTables::LINES, '', '', false);
    }
}
