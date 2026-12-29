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
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\UnitCostTables;
use SavedSearch;
use Session;

/**
 * Métrique métier et son coût unitaire (issue #167) : une quantité par mois (utilisateurs, postes,
 * tickets résolus, clients, transactions...) et les coûts importés qu'elle divise (même portées et
 * mêmes filtres que les budgets, une seule devise). Gérée dans Gestion > FinOps > Coûts > Coût
 * unitaire ; droit UPDATE du plugin pour créer, modifier et saisir les valeurs, PURGE pour supprimer.
 */
class BusinessMetric extends RecordBase
{
    use PluginManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;
    public const PAGE = 'unitcost';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_USERS = 'users';
    public const SOURCE_COMPUTERS = 'computers';
    public const SOURCE_TICKETS = 'tickets';
    public const SOURCE_SEARCH = 'savedsearch';
    public const SOURCES = [
        self::SOURCE_MANUAL, self::SOURCE_USERS, self::SOURCE_COMPUTERS, self::SOURCE_TICKETS, self::SOURCE_SEARCH,
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('Business metric', 'Business metrics', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-divide';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(self::PAGE, [], (bool) $full);
    }

    /**
     * @return array<string, string>
     */
    public static function sources(): array
    {
        return [
            self::SOURCE_MANUAL    => __('Typed in or imported from a CSV file', 'finops'),
            self::SOURCE_USERS     => __('GLPI: active users', 'finops'),
            self::SOURCE_COMPUTERS => __('GLPI: computers', 'finops'),
            self::SOURCE_TICKETS   => __('GLPI: tickets solved in the month', 'finops'),
            self::SOURCE_SEARCH    => __('GLPI: results of a saved search', 'finops'),
        ];
    }

    /**
     * Pourquoi un coût unitaire n'est pas calculable.
     *
     * @return array<string, string>
     */
    public static function reasons(string $currency): array
    {
        return [
            UnitCostMath::NO_VALUE   => __('No value of the metric for this month', 'finops'),
            UnitCostMath::ZERO_VALUE => __('The metric is zero for this month', 'finops'),
            UnitCostMath::NO_COST    => sprintf(__('No cost in %s imported for this month', 'finops'), $currency),
            UnitCostMath::RESTRICTED => __('Your session does not see all the entities of this metric', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function levels(): array
    {
        return [
            UnitCostMath::LEVEL_THRESHOLD => __('Unit cost above the threshold', 'finops'),
            UnitCostMath::LEVEL_INCREASE  => __('Unit cost increase', 'finops'),
        ];
    }

    /**
     * Entités dont les coûts et les comptages entrent dans la métrique.
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    public static function perimeter(array $row): array
    {
        $entity = (int) $row['entities_id'];
        $entities = (int) $row['is_recursive'] === 1 ? getSonsOf('glpi_entities', $entity) : [$entity];

        return array_values(array_map('intval', $entities));
    }

    /**
     * La session voit-elle toutes les entités de la métrique ? Sinon, ni coûts, ni valeurs, ni ratio :
     * une valeur porte sur tout le périmètre et ne se découpe pas.
     *
     * @param array<string, mixed> $row
     */
    public static function covered(array $row): bool
    {
        $active = array_map('intval', array_values($_SESSION['glpiactiveentities'] ?? []));

        return array_diff(self::perimeter($row), $active) === [];
    }

    public function prepareInputForAdd($input)
    {
        return $this->validate($input, true);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input, false);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $all = $input + ($creation ? [] : $this->fields);
        $clean = isset($input['id']) ? ['id' => (int) $input['id']] : [];
        $clean['entities_id'] = (int) ($all['entities_id'] ?? 0);
        $clean['is_recursive'] = empty($all['is_recursive']) ? 0 : 1;
        $clean['name'] = CsvCostParser::clean((string) ($all['name'] ?? ''));
        if ($clean['name'] === '') {
            return $this->refuse(__('Give the metric a name.', 'finops'));
        }
        $clean['unit'] = CsvCostParser::clean((string) ($all['unit'] ?? ''), 64);
        if ($clean['unit'] === '') {
            return $this->refuse(__('Give the unit the cost is divided by (for example user or ticket).', 'finops'));
        }
        $source = (string) ($all['source'] ?? '');
        $clean['source'] = in_array($source, self::SOURCES, true) ? $source : self::SOURCE_MANUAL;
        $clean['savedsearches_id'] = 0;
        if ($clean['source'] === self::SOURCE_SEARCH) {
            $id = (int) ($all['savedsearches_id'] ?? 0);
            $known = !$creation && $id === (int) $this->fields['savedsearches_id'];
            if ($id <= 0 || (!$known && UnitCostValues::searchableItemtype($id) === null)) {
                    $message = __('Choose a saved search you can read, on items that belong to entities.', 'finops');

                return $this->refuse($message);
            }
            $clean['savedsearches_id'] = $id;
        }
        $scope = (string) ($all['scope_type'] ?? '');
        $clean['scope_type'] = in_array($scope, CostBudget::SCOPES, true) ? $scope : CostBudget::SCOPE_ENTITY;
        $value = CsvCostParser::clean((string) ($all['scope_value'] ?? ''));
        if ($clean['scope_type'] === CostBudget::SCOPE_ENTITY) {
            $value = '';
        } elseif ($value === '') {
            return $this->refuse(
                __('Give the provider, account, cost center or tag whose costs are divided.', 'finops')
            );
        } elseif ($clean['scope_type'] === CostBudget::SCOPE_TAG && !str_contains(trim($value, '='), '=')) {
            return $this->refuse(__('A tag scope is written key=value.', 'finops'));
        }
        $clean['scope_value'] = $value;
        $currency = strtoupper(trim((string) ($all['currency'] ?? '')));
        $clean['currency'] = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : Config::defaultCurrency();
        $threshold = trim((string) ($all['threshold'] ?? ''));
        $number = $threshold === '' ? 0.0 : UnitCostMath::number($threshold);
        if ($number === null) {
            return $this->refuse(__('The threshold is a positive number, or empty.', 'finops'));
        }
        $clean['threshold'] = $number;
        $clean['increase_threshold'] = max(0, min(10000, (int) ($all['increase_threshold']
            ?? Config::load()['unitcost_increase'])));
        $clean['is_active'] = empty($all['is_active'] ?? 1) ? 0 : 1;
        $clean['comment'] = mb_substr(trim((string) ($all['comment'] ?? '')), 0, 2000);

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    /**
     * Des valeurs comptées dans GLPI ne valent que pour leur source et leur périmètre : elles sont
     * effacées quand l'un d'eux change (les valeurs saisies ou importées d'une métrique manuelle
     * restent).
     *
     * @param bool $history
     */
    public function post_updateItem($history = true) // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    {
        global $DB;

        $changed = array_intersect($this->updates, ['source', 'savedsearches_id', 'entities_id', 'is_recursive']);
        $sourceChanged = in_array('source', $this->updates, true);
        if ($changed !== [] && ($sourceChanged || $this->fields['source'] !== self::SOURCE_MANUAL)) {
            $DB->delete(UnitCostTables::VALUES, ['plugin_finops_businessmetrics_id' => $this->getID()]);
        }
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $DB->delete(UnitCostTables::VALUES, ['plugin_finops_businessmetrics_id' => $this->getID()]);
        $DB->delete(UnitCostTables::ALERTS, ['plugin_finops_businessmetrics_id' => $this->getID()]);
    }

    /**
     * Métriques des entités de la session (récursives des entités parentes comprises), présentées
     * avec leurs coûts unitaires.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(?string $today = null): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(self::getTable(), '', '', true),
            'ORDER' => ['is_active DESC', 'name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row, $today);
        }

        return $rows;
    }

    /**
     * Une métrique pour les gabarits : réglages, mois (coût, valeur, coût unitaire ou raison,
     * évolution), dernier mois terminé et mois en cours.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $restricted = !self::covered($row);
        $months = UnitCostMonitor::series($row, $today, $restricted);
        $search = '';
        if ((int) $row['savedsearches_id'] > 0) {
            $item = new SavedSearch();
            if ($item->can((int) $row['savedsearches_id'], READ)) {
                $search = $item->getName();
            }
        }
        $scope = CostBudget::scopes()[(string) $row['scope_type']] ?? (string) $row['scope_type'];
        $currency = (string) $row['currency'];

        return [
            'id'                 => (int) $row['id'],
            'name'               => (string) $row['name'],
            'unit'               => (string) $row['unit'],
            'entities_id'        => (int) $row['entities_id'],
            'entity'             => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'is_recursive'       => (int) $row['is_recursive'] === 1,
            'source'             => (string) $row['source'],
            'source_label'       => self::sources()[(string) $row['source']] ?? (string) $row['source'],
            'savedsearches_id'   => (int) $row['savedsearches_id'],
            'savedsearch'        => $search,
            'scope_type'         => (string) $row['scope_type'],
            'scope_value'        => (string) $row['scope_value'],
            'scope_label'        => $scope,
            'currency'           => $currency,
            'threshold'          => (float) $row['threshold'],
            'increase_threshold' => (int) $row['increase_threshold'],
            'is_active'          => (int) $row['is_active'] === 1,
            'comment'            => (string) ($row['comment'] ?? ''),
            'last_check'         => (string) ($row['last_check'] ?? ''),
            'url'                => Menu::url(self::PAGE, ['id' => (int) $row['id']]),
            'restricted'         => $restricted,
            'reasons'            => self::reasons($currency),
            'months'             => $months,
            'latest'             => $months[count($months) - 2],
            'current'            => $months[count($months) - 1],
        ];
    }

    /**
     * Tâche automatique « unitcostalerts » (Configuration > Actions automatiques).
     *
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === UnitCostMonitor::CRON_NAME
            ? ['description' => __(
                'Counts the business metrics taken from GLPI and sends the unit cost alerts',
                'finops'
            )]
            : [];
    }

    public static function cronUnitcostalerts(\CronTask $task): int
    {
        $result = UnitCostMonitor::check();
        $task->addVolume($result['alerts']);
        if ($result['checked'] === 0) {
            return 0;
        }
        $task->log(sprintf(
            __('%1$d metrics checked, %2$d new alerts', 'finops'),
            $result['checked'],
            $result['alerts']
        ));

        return 1;
    }
}
