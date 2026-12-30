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

use Appliance;
use CommonGLPI;
use Contract;
use Glpi\Application\View\TemplateRenderer;
use SoftwareLicense;

/**
 * Coût des applications de GLPI (issue #16) : onglet « Coût » d'une application, et total de chacune dans
 * Gestion > FinOps > Coûts > Coût des applications. Lecture seule, sans réglage : calcul dans ServiceCost,
 * sur des mois terminés. Les processus de GRC Manager sont seulement affichés à côté.
 *
 * @phpstan-import-type Service from ServiceCost
 * @phpstan-import-type Converted from ConversionMath
 */
class ApplianceCost extends CommonGLPI
{
    /** Applications affichées au plus par table. */
    public const MAX_ROWS = 500;

    public static function getTypeName($nb = 0)
    {
        return __('Application costs', 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-versions';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Appliance || $item->isNewItem() || !Menu::canView()) {
            return '';
        }

        return self::createTabEntry(__('Cost', 'finops'), 0, static::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droit du plugin et
        // droit de lire l'application vérifiés ici.
        if (
            !$item instanceof Appliance || $item->isNewItem() || !Menu::canView()
            || !$item->can((int) $item->getID(), READ)
        ) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@finops/appliance_cost_tab.html.twig', self::tab(
            $item,
            date('Y-m-d')
        ));

        return true;
    }

    /**
     * Contenu de l'onglet, pour une application que la session peut lire.
     *
     * @return array<string, mixed>
     */
    public static function tab(Appliance $appliance, string $today, GrcBridge $grc = new GrcBridge()): array
    {
        $id = (int) $appliance->getID();
        $period = DependencyMath::bounds($today, DependencyMath::DEFAULT_PERIOD);
        $service = ServiceCost::of([$id => $appliance], $period['from'], $period['to'], $today)[$id];
        $rows = $service['rows'];
        // Les plus coûteux d'abord ; l'ordre entre deux monnaies n'a pas de sens, seul l'affichage en dépend.
        usort($rows, static fn (array $a, array $b): int => [max([0.0, ...array_values($b['costs'])]), $a['name']]
            <=> [max([0.0, ...array_values($a['costs'])]), $b['name']]);

        $tables = ServiceCostMath::tables(
            $service['sums'],
            ServiceCostMath::months($period['from'], $period['to']),
            self::natures([$service])
        );

        return $period + [
            'tables'    => $tables,
            // Total dans la devise de référence (issue #25).
            'converted' => ExchangeRate::convertTables($tables),
            'rates_url' => ExchangeRate::canManage() ? Menu::url(Menu::TAB_IMPORT) . '#finops-rates' : '',
            'rows'      => $rows,
            'service'   => array_diff_key($service, ['rows' => true, 'sums' => true]),
            'natures'   => self::natureLabels(),
            'statuses'  => self::statuses(),
            'disabled'  => array_values(array_diff(array_keys(NativeCost::TYPES), NativeCost::enabledTypes())),
            'grc'       => $grc->canReadProcesses(),
            'processes' => $grc->processesOf(Appliance::class, [$id])[$id] ?? [],
            'page_url'  => Menu::url(Menu::TAB_SERVICES),
            'native_url' => Menu::url(Menu::TAB_NATIVE),
        ];
    }

    /**
     * Applications que la session peut lire, une table par monnaie, la plus coûteuse d'abord ; à part,
     * celles dont aucun coût n'est connu.
     *
     * @return array<string, mixed>
     */
    public static function page(
        string $today,
        int $months,
        string $search = '',
        GrcBridge $grc = new GrcBridge()
    ): array {
        global $DB;

        $period = DependencyMath::bounds($today, $months);
        $table = Appliance::getTable();
        $where = getEntitiesRestrictCriteria($table, '', '', true);
        if ($search !== '') {
            $where[] = [$table . '.name' => ['LIKE', '%' . $search . '%']];
        }
        $found = $DB->request(['SELECT' => $table . '.id', 'FROM' => $table, 'WHERE' => $where]);
        $ids = array_map('intval', array_column(iterator_to_array($found, false), 'id'));
        /** @var array<int, Appliance> $appliances */
        $appliances = Appliance::canView() ? ItemLoader::readable(Appliance::class, $ids) : [];
        $services = ServiceCost::of($appliances, $period['from'], $period['to'], $today);
        $entities = SupportNames::tree('glpi_entities', array_values(array_unique(array_map(
            static fn (Appliance $appliance): int => (int) $appliance->fields['entities_id'],
            $appliances
        ))));
        $byCurrency = [];
        $unknown = [];
        $known = [];
        foreach ($services as $id => $service) {
            $link = LinkedItem::present($appliances[$id]);
            $row = array_diff_key($service, ['rows' => true, 'sums' => true]) + [
                'id'     => $id,
                'name'   => $link['name'],
                'url'    => $link['url'] . '&forcetab=' . rawurlencode(self::class . '$1'),
                'entity' => $entities[(int) $appliances[$id]->fields['entities_id']] ?? '',
            ];
            foreach ($service['sums'] as $currency => $byMonth) {
                $values = [];
                foreach ($byMonth as $byNature) {
                    foreach ($byNature as $nature => $amount) {
                        $values[$nature] = ($values[$nature] ?? 0.0) + $amount;
                    }
                }
                $byCurrency[$currency][] = $row + ['values' => $values, 'total' => array_sum($values)];
            }
            if ($service['sums'] === []) {
                $unknown[] = $row;
            } else {
                $known[$id] = $row;
            }
        }
        ksort($byCurrency);
        $tables = [];
        foreach ($byCurrency as $currency => $rows) {
            usort($rows, static fn (array $a, array $b): int => [$b['total'], $a['name']]
                <=> [$a['total'], $b['name']]);
            $tables[] = [
                'currency' => (string) $currency,
                'rows'     => array_slice($rows, 0, self::MAX_ROWS),
                'count'    => count($rows),
                'total'    => array_sum(array_column($rows, 'total')),
            ];
        }
        usort($unknown, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $period + [
            'months'        => $months,
            'search'        => $search,
            'tables'        => $tables,
            'converted'     => self::converted($services, $known),
            'rates_url'     => ExchangeRate::canManage() ? Menu::url(Menu::TAB_IMPORT) . '#finops-rates' : '',
            'unknown'       => array_slice($unknown, 0, self::MAX_ROWS),
            'unknown_count' => count($unknown),
            'max_rows'      => self::MAX_ROWS,
            'count'         => count($services),
            'natures'       => array_intersect_key(self::natureLabels(), array_flip(self::natures($services))),
            'disabled'      => array_values(array_diff(array_keys(NativeCost::TYPES), NativeCost::enabledTypes())),
            'can_view'      => (bool) Appliance::canView(),
            'grc'           => $grc->canReadProcesses(),
            'processes'     => $grc->processesOf(Appliance::class, array_keys($services)),
            'appliance_url' => Appliance::getSearchURL(),
            'native_url'    => Menu::url(Menu::TAB_NATIVE),
        ];
    }

    /**
     * Applications dans la devise de référence (issue #25), la plus coûteuse d'abord, toutes monnaies
     * réunies ; null sans devise de référence ou sans montant dans une autre devise.
     *
     * @param array<int, Service> $services
     * @param array<int, array<string, mixed>> $rows Applications dont un coût est connu.
     * @return array{total: Converted, rows: list<array<string, mixed>>, count: int}|null
     */
    private static function converted(array $services, array $rows): ?array
    {
        $all = [];
        $series = [];
        foreach (array_intersect_key($services, $rows) as $id => $service) {
            foreach ($service['sums'] as $currency => $byMonth) {
                foreach ($byMonth as $month => $byNature) {
                    $series[$id][$currency][$month] = array_sum($byNature);
                    $all[$currency][$month] = ($all[$currency][$month] ?? 0.0) + array_sum($byNature);
                }
            }
        }
        $total = ExchangeRate::convert($all);
        if ($total === null) {
            return null;
        }
        $converted = [];
        foreach (ExchangeRate::convertAll($series, true) as $id => $result) {
            if ($result !== null) {
                $converted[] = $rows[$id] + [
                    'total'     => $result['total'],
                    'missing'   => $result['missing'],
                    'originals' => array_map('array_sum', $series[$id]),
                ];
            }
        }
        usort($converted, static fn (array $a, array $b): int => [$b['total'] ?? -INF, $a['name']]
            <=> [$a['total'] ?? -INF, $b['name']]);

        return [
            'total' => $total, 'rows' => array_slice($converted, 0, self::MAX_ROWS), 'count' => count($converted),
        ];
    }

    /**
     * Natures affichées : les coûts importés toujours, les autres si elles ont un montant.
     *
     * @param array<int, Service> $services
     * @return list<string>
     */
    private static function natures(array $services): array
    {
        $used = [ServiceCost::IMPORTED => true];
        foreach ($services as $service) {
            foreach ($service['sums'] as $byMonth) {
                foreach ($byMonth as $byNature) {
                    $used += array_fill_keys(array_keys($byNature), true);
                }
            }
        }

        return array_values(array_filter(
            ServiceCost::NATURES,
            static fn (string $nature): bool => isset($used[$nature])
        ));
    }

    /**
     * @return array<string, string>
     */
    private static function natureLabels(): array
    {
        return [
            ServiceCost::IMPORTED   => __('Imported costs', 'finops'),
            ServiceCost::CONTAINERS => __('Containers', 'finops'),
            ServiceCost::CONTRACTS  => Contract::getTypeName(2),
            ServiceCost::LICENSES   => SoftwareLicense::getTypeName(2),
        ];
    }

    /**
     * Libellé, couleur et icône de chaque état.
     *
     * @return array<string, array{label: string, color: string, icon: string}>
     */
    private static function statuses(): array
    {
        $decisions = NativeCostReport::decisions();
        $disabled = __('Not read: turned off in the settings', 'finops');
        $row = static fn (string $label, string $color, string $icon): array
            => ['label' => $label, 'color' => $color, 'icon' => $icon];

        return [
            ServiceCost::COUNTED     => $row(__('Counted in the totals', 'finops'), 'success', 'ti-check'),
            ServiceCost::NO_COST     => $row(__('No cost in this period', 'finops'), 'secondary', 'ti-calendar-off'),
            ServiceCost::OUTSIDE     => $row(__('Cost in an entity you cannot see', 'finops'), 'warning', 'ti-lock'),
            ServiceCost::CARRIED     => $row(__('Paid by a contract or a license', 'finops'), 'info', 'ti-link'),
            ServiceCost::APPLICATION => $row(__('Has its own cost, not added', 'finops'), 'info', 'ti-versions'),
            ServiceCost::UNKNOWN     => $row(__('No known cost', 'finops'), 'warning', 'ti-help'),
            ServiceCost::UNDATED     => $row(__('Amount or date missing in GLPI', 'finops'), 'warning', 'ti-alarm'),
            ServiceCost::UNDECIDED   => $row($decisions[NativeCost::UNDECIDED], 'warning', 'ti-help'),
            ServiceCost::DISABLED    => $row($disabled, 'warning', 'ti-settings'),
            ServiceCost::COVERED     => $row(__('Covered by its contract', 'finops'), 'info', 'ti-link'),
            NativeCost::IMPORTED     => $row($decisions[NativeCost::IMPORTED], 'secondary', 'ti-ban'),
            NativeCost::M365         => $row($decisions[NativeCost::M365], 'secondary', 'ti-ban'),
            NativeCost::IGNORED      => $row($decisions[NativeCost::IGNORED], 'secondary', 'ti-ban'),
        ];
    }
}
