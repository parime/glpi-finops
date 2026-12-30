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
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use Session;

/**
 * Export comptable (issue #22), Gestion > FinOps > Répartition : coûts d'un mois par entité et
 * centre de coût, au format CSV réglé dans la configuration (AccountingCsv), pour la comptabilité.
 * L'export ne contient que les entités de la session (entités actives, droits du plugin) ; chaque
 * export et chaque réouverture de mois est journalisé (qui, quand, quel mois, quelle entité). Un
 * export peut clore le mois (ClosedMonth). Exporter : droit UPDATE du plugin ; rouvrir : PURGE.
 * Aucun montant n'est écrit ailleurs que dans le fichier téléchargé.
 */
class AccountingExport extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const ACTION_EXPORT = 'export';
    public const ACTION_REOPEN = 'reopen';
    /** Relevé du temps passé par client (issue #166) : export comptable, clôture, réouverture. */
    public const ACTION_SUPPORT_EXPORT = 'support_export';
    public const ACTION_SUPPORT_CLOSE = 'support_close';
    public const ACTION_SUPPORT_REOPEN = 'support_reopen';

    public static function getTypeName($nb = 0)
    {
        return _n('Accounting export', 'Accounting exports', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-file-spreadsheet';
    }

    /**
     * Les liens de GLPI vers cet objet ouvrent la page Répartition, qui affiche le journal des
     * exports, et non le formulaire générique de GLPI (issue #37).
     *
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_ALLOCATION, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** Rouvrir un mois clos : droit PURGE du plugin. */
    public static function canReopen(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, PURGE);
    }

    /**
     * Exporte un mois : journal, clôture éventuelle dans les entités de la session, puis fichier.
     * L'appelant a vérifié le droit UPDATE et le mois (AAAA-MM). Le mois est clos avant la lecture
     * des coûts : le fichier contient exactement ce qui est figé.
     *
     * @return array{filename: string, content: string, rows: int, charset: string}
     */
    public static function export(string $month, bool $close): array
    {
        global $DB;

        $settings = Config::csvSettings();
        $now = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
        $userId = (int) Session::getLoginUserID();
        $journal = new self();
        $id = (int) $journal->add([
            'entities_id'  => (int) Session::getActiveEntity(),
            'is_recursive' => empty($_SESSION['glpiactive_entity_recursive']) ? 0 : 1,
            'users_id'     => $userId,
            'action'       => self::ACTION_EXPORT,
            'usage_month'  => $month,
            'is_closing'   => $close ? 1 : 0,
            'format'       => implode('|', $settings),
        ]);
        if ($close && $id > 0) {
            ClosedMonth::close(self::sessionEntities(), $month, $id, $userId, $now);
        }
        $rows = self::rows($month);
        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['currency']] = round(($totals[$row['currency']] ?? 0.0) + $row['amount'], 6);
        }
        ksort($totals);
        if ($id > 0) {
            $DB->update(AccountingExportTables::EXPORTS, [
                'rows_count' => count($rows),
                'totals'     => (string) json_encode($totals),
            ], ['id' => $id]);
        }

        return [
            'filename' => sprintf('finops-accounting-%s.csv', $month),
            'content'  => self::csv($month, $rows, $settings),
            'rows'     => count($rows),
            'charset'  => AccountingCsv::ENCODINGS[$settings['encoding']],
        ];
    }

    /**
     * Action sur le relevé du temps passé d'un client (issue #166), dans le même journal. Sans
     * montant : le journal se lit avec le seul droit du plugin, le relevé demande ceux des tâches.
     */
    public static function record(
        string $action,
        int $entity,
        bool $recursive,
        string $month,
        int $rows,
        string $format = ''
    ): void {
        (new self())->add([
            'entities_id'  => $entity,
            'is_recursive' => $recursive ? 1 : 0,
            'users_id'     => (int) Session::getLoginUserID(),
            'action'       => $action,
            'usage_month'  => $month,
            'rows_count'   => $rows,
            'format'       => $format,
        ]);
    }

    /**
     * Libellé de chaque action du journal.
     *
     * @return array<string, string>
     */
    public static function actions(): array
    {
        return [
            self::ACTION_EXPORT         => __('Export', 'finops'),
            self::ACTION_REOPEN         => __('Month reopened', 'finops'),
            self::ACTION_SUPPORT_EXPORT => __('Export of the time spent', 'finops'),
            self::ACTION_SUPPORT_CLOSE  => __('Time spent statement closed', 'finops'),
            self::ACTION_SUPPORT_REOPEN => __('Time spent statement reopened', 'finops'),
        ];
    }

    /**
     * Rouvre un mois dans les entités de la session et le journalise. L'appelant a vérifié le droit
     * PURGE et le mois.
     *
     * @return int Nombre d'entités rouvertes.
     */
    public static function reopen(string $month): int
    {
        $count = ClosedMonth::reopen(self::sessionEntities(), $month);
        if ($count > 0) {
            (new self())->add([
                'entities_id'  => (int) Session::getActiveEntity(),
                'is_recursive' => empty($_SESSION['glpiactive_entity_recursive']) ? 0 : 1,
                'users_id'     => (int) Session::getLoginUserID(),
                'action'       => self::ACTION_REOPEN,
                'usage_month'  => $month,
                'rows_count'   => $count,
            ]);
        }

        return $count;
    }

    /**
     * Coûts du mois par entité, centre de coût et devise, dans les entités de la session seulement,
     * triés par entité, centre de coût et devise. Centre de coût : valeur de l'étiquette réglée
     * (Configuration, « Étiquette du centre de coût »), vide quand la ligne ne la porte pas ; les
     * valeurs qui ne diffèrent que par la casse ou les espaces sont regroupées.
     *
     * @return list<array{entity_id: int, entity: string, cost_center: string, currency: string,
     *     amount: float, lines: int}>
     */
    public static function rows(string $month): array
    {
        global $DB;

        $where = [['usage_month' => $month]];
        $session = (new DbUtils())->getEntitiesRestrictCriteria(CostTables::LINES, '', '', false);
        if ($session !== []) {
            $where[] = $session;
        }
        $tagKey = Allocation::costCenterTag();
        // Étiquettes virtuelles (issue #168) : appliquées à la lecture, montants inchangés.
        $virtual = VirtualTagResolver::forPeriod([$tagKey], $month, $month);
        $columns = $virtual->columns(['entities_id', 'currency', 'tags']);
        $iterator = $virtual->apply($DB->request([
            'SELECT'  => [...$columns, 'SUM' => 'cost AS total', 'COUNT' => 'id AS nb'],
            'FROM'    => CostTables::LINES,
            'WHERE'   => $where,
            'GROUPBY' => $columns,
        ]));
        $names = [];
        $groups = [];
        foreach ($iterator as $line) {
            $entity = (int) $line['entities_id'];
            $names[$entity] ??= (string) Dropdown::getDropdownName('glpi_entities', $entity);
            $costCenter = AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_COST_CENTER, $tagKey);
            $currency = (string) $line['currency'];
            $key = $entity . "\x1F" . AllocationMath::groupKey($costCenter) . "\x1F" . $currency;
            $groups[$key] ??= [
                'entity_id'   => $entity,
                'entity'      => $names[$entity],
                'cost_center' => $costCenter,
                'currency'    => $currency,
                'amount'      => 0.0,
                'lines'       => 0,
            ];
            $groups[$key]['amount'] += (float) $line['total'];
            $groups[$key]['lines'] += (int) $line['nb'];
        }
        $rows = array_values($groups);
        foreach ($rows as &$row) {
            $row['amount'] = round($row['amount'], 6);
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => [
            mb_strtolower($a['entity']), $a['entity_id'], AllocationMath::groupKey($a['cost_center']), $a['currency'],
        ] <=> [
            mb_strtolower($b['entity']), $b['entity_id'], AllocationMath::groupKey($b['cost_center']), $b['currency'],
        ]);

        return $rows;
    }

    /**
     * Fichier CSV de l'export : une ligne d'en-tête, puis une ligne par entité, centre de coût et
     * devise (mois, entité, identifiant de l'entité, centre de coût, montant, devise, lignes).
     *
     * @param list<array{entity_id: int, entity: string, cost_center: string, currency: string,
     *     amount: float, lines: int}> $rows
     * @param array<string, string> $settings
     */
    public static function csv(string $month, array $rows, array $settings): string
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                $month, $row['entity'], $row['entity_id'], $row['cost_center'],
                (float) $row['amount'], $row['currency'], $row['lines'],
            ];
        }

        return AccountingCsv::build([
            __('Month', 'finops'), __('Entity', 'finops'), __('Entity ID', 'finops'),
            __('Cost center', 'finops'), __('Amount', 'finops'), __('Currency', 'finops'),
            __('Number of cost lines', 'finops'),
        ], $out, $settings);
    }

    /**
     * Derniers exports et réouvertures des entités de la session, pour le journal.
     *
     * @return list<array{id: int, date: string, user: string, action: string, action_label: string,
     *     month: string, entity: string, recursive: bool, closing: bool, rows: int, totals: string,
     *     format: string}>
     */
    public static function journal(int $limit = 20): array
    {
        global $DB;

        $table = AccountingExportTables::EXPORTS;
        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
            'ORDER' => 'id DESC',
            'LIMIT' => $limit,
        ]);
        $rows = [];
        $actions = self::actions();
        foreach ($iterator as $row) {
            $action = isset($actions[(string) $row['action']]) ? (string) $row['action'] : self::ACTION_EXPORT;
            $totals = json_decode((string) $row['totals'], true);
            $parts = [];
            foreach (is_array($totals) ? $totals : [] as $currency => $amount) {
                $parts[] = number_format((float) $amount, 2, '.', ' ') . ' ' . $currency;
            }
            $rows[] = [
                'id'           => (int) $row['id'],
                'date'         => (string) $row['date_creation'],
                'user'         => getUserName((int) $row['users_id']),
                'action'       => $action,
                'action_label' => $actions[$action],
                'month'        => (string) $row['usage_month'],
                'entity'       => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'recursive'    => (int) $row['is_recursive'] === 1,
                'closing'      => (int) $row['is_closing'] === 1,
                'rows'         => (int) $row['rows_count'],
                'totals'       => implode(', ', $parts),
                'format'       => self::formatLabel((string) $row['format']),
            ];
        }

        return $rows;
    }

    /**
     * Libellés des réglages de format, pour la configuration et le journal.
     *
     * @return array{separator: array<string, string>, decimal: array<string, string>,
     *     encoding: array<string, string>}
     */
    public static function formatOptions(): array
    {
        return [
            'separator' => [
                'semicolon' => __('Semicolon (;)', 'finops'),
                'comma'     => __('Comma (,)', 'finops'),
                'tab'       => __('Tab', 'finops'),
                'pipe'      => __('Vertical bar (|)', 'finops'),
            ],
            'decimal'   => [
                'comma' => __('Comma (1234,56)', 'finops'),
                'point' => __('Point (1234.56)', 'finops'),
            ],
            'encoding'  => [
                'utf-8-bom'    => __('UTF-8 with byte order mark (Excel)', 'finops'),
                'utf-8'        => 'UTF-8',
                'windows-1252' => 'Windows-1252',
                'iso-8859-15'  => 'ISO-8859-15',
            ],
        ];
    }

    /**
     * Format enregistré au journal (« séparateur|décimale|encodage ») en clair.
     */
    public static function formatLabel(string $format): string
    {
        [$separator, $decimal, $encoding] = array_pad(explode('|', $format), 3, '');
        $options = self::formatOptions();
        $labels = array_filter([
            $options['separator'][$separator] ?? '',
            $options['decimal'][$decimal] ?? '',
            $options['encoding'][$encoding] ?? '',
        ]);

        return implode(', ', $labels);
    }

    /**
     * Entités actives de la session (celles dont l'export lit les coûts).
     *
     * @return list<int>
     */
    private static function sessionEntities(): array
    {
        $entities = $_SESSION['glpiactiveentities'] ?? [];

        return array_values(array_unique(array_map('intval', is_array($entities) ? $entities : [])));
    }
}
