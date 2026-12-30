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
use CommonDBTM;
use Contract;
use GlpiPlugin\Finops\Install\CostTables;
use Session;
use Software;
use SoftwareLicense;

/**
 * Coût complet d'applications de GLPI (issue #16) : coûts importés de leurs éléments et part de leurs
 * conteneurs, contrats et licences qui portent sur elles ou sur leurs éléments. Partage : ServiceCostMath.
 *
 * - Chaque élément, contrat ou licence illisible pour la session est seulement compté dans « hidden » : le
 *   total est alors partiel. Le nombre de parts, lui, ne dépend pas des droits.
 * - Un contrat ou une licence compte selon la décision prise dans FinOps (NativeCost) : ni facture déjà
 *   importée, ni licence couverte par son contrat.
 * - Une application liée à une autre garde son propre coût, qui n'est pas ajouté ici.
 * - Un nombre fixe de requêtes par type d'élément, quel que soit le nombre d'applications.
 *
 * Sums : monnaie => mois => nature => montant.
 *
 * @phpstan-type Sums array<string, array<string, array<string, float>>>
 * @phpstan-type Row array{itemtype: string, id: int, name: string, url: string, type: string, icon: string,
 *     part: float, status: string, costs: array<string, float>}
 * @phpstan-type Service array{rows: list<Row>, sums: Sums, unknown: int, hidden: int, hidden_resources: int}
 */
final class ServiceCost
{
    public const IMPORTED = 'imported';
    public const CONTAINERS = 'containers';
    public const CONTRACTS = 'contracts';
    public const LICENSES = 'licenses';
    public const NATURES = [self::IMPORTED, self::CONTAINERS, self::CONTRACTS, self::LICENSES];

    /** Coût compté dans le total. */
    public const COUNTED = 'counted';
    /** Élément facturé, sans coût sur la période. */
    public const NO_COST = 'no_cost';
    /** Élément facturé seulement dans une entité que la session ne voit pas. */
    public const OUTSIDE = 'outside';
    /** Élément sans coût propre, porté par un contrat ou une licence comptés. */
    public const CARRIED = 'carried';
    /** Application liée, qui a son propre coût. */
    public const APPLICATION = 'application';
    /** Aucun coût connu. */
    public const UNKNOWN = 'unknown';
    /** Contrat ou licence sans montant, ou dont un montant n'a pas de date. */
    public const UNDATED = 'undated';
    /** Contrat ou licence dont personne n'a décidé s'il faut le compter. */
    public const UNDECIDED = 'undecided';
    /** Contrats ou licences non lus : réglage désactivé. */
    public const DISABLED = 'disabled';
    public const COVERED = 'covered';
    /** États sans coût connu, signalés à côté du total. */
    public const GAPS = [self::UNKNOWN, self::UNDATED, self::UNDECIDED, self::DISABLED];

    /** @var array<int, Service> */
    private array $services = [];

    /** @var array<string, CommonDBTM> Éléments lisibles, par clé. */
    private array $items = [];

    /** @var array<string, array<int, float>> Part de chaque application dans un élément lisible. */
    private array $weights = [];

    /** @var array<string, array<string, float>> Coût entier de chaque élément sur la période, par monnaie. */
    private array $costs = [];

    /** @var array<string, string> État propre à un élément, s'il est déjà connu. */
    private array $states = [];

    private function __construct(
        private readonly string $from,
        private readonly string $to,
        private readonly string $today
    ) {
    }

    /**
     * Coût de chaque application, de mois à mois compris. L'appelant a vérifié que la session peut lire
     * ces applications et les coûts.
     *
     * @param array<int, Appliance> $appliances Par identifiant.
     * @return array<int, Service>
     */
    public static function of(array $appliances, string $from, string $to, string $today): array
    {
        if ($appliances === []) {
            return [];
        }
        $cost = new self($from, $to, $today);
        foreach ($appliances as $id => $appliance) {
            $key = Appliance::class . ':' . $id;
            $cost->services[$id] = [
                'rows' => [], 'sums' => [], 'unknown' => 0, 'hidden' => 0, 'hidden_resources' => 0,
            ];
            $cost->items[$key] = $appliance;
            $cost->weights[$key] = [$id => 1.0];
        }
        $nested = $cost->readElements(array_keys($appliances));
        $elements = array_keys($cost->weights);
        $licenses = $cost->readLicenses($elements);
        $contracts = $cost->readContracts();
        $cost->readImported($elements);
        $carried = $cost->readNative(Contract::class, $contracts, []);
        $carried = $cost->readNative(SoftwareLicense::class, $licenses, $carried);
        $cost->addRows($carried, $nested);

        return $cost->services;
    }

    /**
     * Éléments des applications, et part de chacune dans chaque élément.
     *
     * @param list<int> $ids
     * @return array<int, list<string>> Applications liées à chaque application.
     */
    private function readElements(array $ids): array
    {
        global $DB;

        $links = [];
        $iterator = $DB->request([
            'SELECT' => ['appliances_id', 'itemtype', 'items_id'],
            'FROM'   => 'glpi_appliances_items',
            'WHERE'  => ['appliances_id' => $ids],
        ]);
        foreach ($iterator as $row) {
            $links[$row['itemtype'] . ':' . $row['items_id']][] = (int) $row['appliances_id'];
        }
        $nested = [];
        $applications = [];
        foreach (self::load(array_keys($links)) as $key => $item) {
            if (!$item->can((int) $item->getID(), READ)) {
                // Le coût d'une application liée n'est de toute façon pas ajouté : rien ne manque au total.
                $this->hide($item instanceof Appliance ? [] : array_fill_keys($links[$key], 1.0));
                continue;
            }
            $this->items[$key] = $item;
            if ($item instanceof Appliance) {
                foreach ($links[$key] as $id) {
                    $nested[$id][] = $key;
                }
                continue;
            }
            // L'application affichée compte, même mise à la corbeille.
            $applications[$key] = $links[$key];
        }
        foreach (self::byType(array_keys($applications)) as $itemtype => $itemIds) {
            $iterator = $DB->request([
                'SELECT'     => ['glpi_appliances_items.appliances_id', 'glpi_appliances_items.items_id'],
                'FROM'       => 'glpi_appliances_items',
                'INNER JOIN' => ['glpi_appliances' => ['ON' => [
                    'glpi_appliances_items' => 'appliances_id', 'glpi_appliances' => 'id',
                ]]],
                'WHERE'      => [
                    'glpi_appliances_items.itemtype' => $itemtype,
                    'glpi_appliances_items.items_id' => $itemIds,
                    'glpi_appliances.is_deleted'     => 0,
                ],
            ]);
            foreach ($iterator as $row) {
                $applications[$itemtype . ':' . $row['items_id']][] = (int) $row['appliances_id'];
            }
        }
        $this->weights += ServiceCostMath::equal($applications);

        return $nested;
    }

    /**
     * Licences affectées aux éléments ou, sans aucune affectation, licences d'un logiciel lié.
     *
     * @param list<string> $elements
     * @return array<int, list<string>> Éléments qui portent chaque licence.
     */
    private function readLicenses(array $elements): array
    {
        global $DB;

        $byType = self::byType($elements);
        $ids = self::linkedTo('glpi_items_softwarelicenses', 'softwarelicenses_id', $byType, ['is_deleted' => 0]);
        $software = [];
        if (isset($byType[Software::class])) {
            $iterator = $DB->request([
                'SELECT' => ['id', 'softwares_id'],
                'FROM'   => SoftwareLicense::getTable(),
                'WHERE'  => ['softwares_id' => $byType[Software::class], 'is_deleted' => 0, 'is_template' => 0],
            ]);
            foreach ($iterator as $row) {
                $software[(int) $row['id']] = Software::class . ':' . $row['softwares_id'];
            }
        }
        $ids = array_values(array_unique([...$ids, ...array_keys($software)]));
        $bearers = self::bearers(
            'glpi_items_softwarelicenses',
            'glpi_softwarelicenses_users',
            'softwarelicenses_id',
            $ids,
            ['is_deleted' => 0]
        );
        foreach ($software as $id => $key) {
            $bearers[$id] ??= [$key];
        }

        return $this->keepReadable(SoftwareLicense::class, $bearers);
    }

    /**
     * Contrats liés aux applications, à leurs éléments ou à leurs licences.
     *
     * @return array<int, list<string>> Éléments qui portent chaque contrat.
     */
    private function readContracts(): array
    {
        $ids = self::linkedTo('glpi_contracts_items', 'contracts_id', self::byType(array_keys($this->weights)));
        $bearers = self::bearers('glpi_contracts_items', 'glpi_contracts_users', 'contracts_id', $ids);

        return $this->keepReadable(Contract::class, $bearers);
    }

    /**
     * Garde les contrats ou les licences lisibles, avec leurs parts ; les autres rendent le total partiel.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param array<int, list<string>> $bearers
     * @return array<int, list<string>>
     */
    private function keepReadable(string $itemtype, array $bearers): array
    {
        $weights = ServiceCostMath::spread($bearers, $this->weights);
        $kept = [];
        foreach (ItemLoader::load($itemtype, array_keys($weights)) as $id => $item) {
            if (!$item->can($id, READ)) {
                $this->hide($weights[$id]);
                continue;
            }
            $this->items[$itemtype . ':' . $id] = $item;
            $this->weights[$itemtype . ':' . $id] = $weights[$id];
            $kept[$id] = $bearers[$id];
        }

        return $kept;
    }

    /**
     * Coûts importés des ressources rattachées, conteneurs compris.
     *
     * @param list<string> $elements
     */
    private function readImported(array $elements): void
    {
        global $DB;

        $byType = array_intersect_key(self::byType($elements), array_flip(CostApi::itemtypes()));
        $sums = [];
        foreach ($byType as $itemtype => $ids) {
            $iterator = $DB->request([
                'SELECT'  => ['entities_id', 'items_id', 'COUNT' => 'id AS resources'],
                'FROM'    => CostTables::RESOURCES,
                'WHERE'   => ['itemtype' => $itemtype, 'items_id' => $ids],
                'GROUPBY' => ['entities_id', 'items_id'],
            ]);
            foreach ($iterator as $row) {
                $key = $itemtype . ':' . $row['items_id'];
                if (Session::haveAccessToEntity((int) $row['entities_id'])) {
                    $this->states[$key] = self::NO_COST;
                } else {
                    $this->states[$key] ??= self::OUTSIDE;
                    $this->hide($this->weights[$key], 'hidden_resources', (int) $row['resources']);
                }
            }
            foreach (CostApi::forItems($itemtype, $ids, $this->from, $this->to) as $row) {
                $nature = $row['provider'] === OpenCostMath::PROVIDER ? self::CONTAINERS : self::IMPORTED;
                $sums[$itemtype . ':' . $row['items_id']][$row['currency']][$row['month']][$nature] =
                    ($sums[$itemtype . ':' . $row['items_id']][$row['currency']][$row['month']][$nature] ?? 0.0)
                    + $row['cost'];
            }
        }
        if ($this->states !== []) {
            $split = ServiceContainers::forPeriod($this->from, $this->to);
            foreach ([[$split['shares'], self::CONTAINERS, 1], [$split['moved'], self::IMPORTED, -1]] as $change) {
                [$amounts, $nature, $sign] = $change;
                foreach (array_intersect_key($amounts, $this->states) as $key => $byCurrency) {
                    foreach ($byCurrency as $currency => $byMonth) {
                        foreach ($byMonth as $month => $amount) {
                            $sums[$key][$currency][$month][$nature] =
                                ($sums[$key][$currency][$month][$nature] ?? 0.0) + $sign * $amount;
                        }
                    }
                }
            }
        }
        foreach ($sums as $key => $byCurrency) {
            foreach ($byCurrency as $currency => $byMonth) {
                foreach ($byMonth as $month => $byNature) {
                    foreach ($byNature as $nature => $amount) {
                        $this->add($key, (string) $currency, (string) $month, $nature, $amount);
                    }
                }
            }
        }
    }

    /**
     * Montants des contrats ou des licences, selon la décision prise dans FinOps.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param array<int, list<string>> $bearers
     * @param array<string, true> $carried Éléments déjà portés par un contrat compté.
     * @return array<string, true>
     */
    private function readNative(string $itemtype, array $bearers, array $carried): array
    {
        $enabled = in_array($itemtype, NativeCost::enabledTypes(), true);
        $native = [];
        foreach ($enabled ? NativeCost::itemsById($itemtype, array_keys($bearers), $this->today) : [] as $item) {
            $native[$item['id']] = $item;
        }
        $currency = Config::nativeCurrency();
        $months = ServiceCostMath::months($this->from, $this->to);
        foreach ($bearers as $id => $keys) {
            $key = $itemtype . ':' . $id;
            $item = $native[$id] ?? null;
            if ($item === null) {
                if ($enabled) {
                    // Montants que la session ne peut pas lire.
                    $this->hide($this->weights[$key]);
                    unset($this->items[$key]);
                } else {
                    $this->states[$key] = self::DISABLED;
                }
                continue;
            }
            $this->states[$key] = self::state($item);
            $pays = NativeCost::isCounted($item) && $item['parts'] !== [];
            if ($pays || ($item['covered'] && isset($carried[$key]))) {
                $carried += array_fill_keys($keys, true);
            }
            foreach ($pays ? $months : [] as $month) {
                $amount = NativeCostMonths::share($item, $month);
                if ($amount !== 0.0) {
                    $nature = $itemtype === Contract::class ? self::CONTRACTS : self::LICENSES;
                    $this->add($key, $currency, $month, $nature, $amount);
                }
            }
        }

        return $carried;
    }

    /**
     * @param array<string, mixed> $item Objet de NativeCost.
     */
    private static function state(array $item): string
    {
        return match (true) {
            $item['covered']                               => self::COVERED,
            $item['decision'] === NativeCost::UNDECIDED    => self::UNDECIDED,
            $item['decision'] !== NativeCost::COUNTED      => (string) $item['decision'],
            $item['undated'] != 0.0, $item['parts'] === [] => self::UNDATED,
            default                                        => self::NO_COST,
        };
    }

    /** Ajoute un montant entier d'un élément : la part de chaque application va dans ses totaux. */
    private function add(string $key, string $currency, string $month, string $nature, float $amount): void
    {
        $this->costs[$key][$currency] = ($this->costs[$key][$currency] ?? 0.0) + $amount;
        foreach ($this->weights[$key] as $id => $weight) {
            if (isset($this->services[$id])) {
                $this->services[$id]['sums'][$currency][$month][$nature] =
                    ($this->services[$id]['sums'][$currency][$month][$nature] ?? 0.0) + $amount * $weight;
            }
        }
    }

    /**
     * @param array<int, float> $weights Applications concernées.
     * @param 'hidden'|'hidden_resources' $field
     */
    private function hide(array $weights, string $field = 'hidden', int $count = 1): void
    {
        foreach (array_keys(array_intersect_key($weights, $this->services)) as $id) {
            $this->services[$id][$field] += $count;
        }
    }

    /**
     * Une ligne par élément, contrat et licence, avec la part de l'application.
     *
     * @param array<string, true> $carried
     * @param array<int, list<string>> $nested
     */
    private function addRows(array $carried, array $nested): void
    {
        foreach ($this->items as $key => $item) {
            $isApplication = $item instanceof Appliance;
            // L'application elle-même n'a de ligne que si une ressource lui est rattachée.
            if (!isset($this->weights[$key]) || ($isApplication && !isset($this->states[$key]))) {
                continue;
            }
            $state = $this->states[$key] ?? (isset($carried[$key]) ? self::CARRIED : self::UNKNOWN);
            if (isset($this->costs[$key]) && in_array($state, [self::NO_COST, self::OUTSIDE], true)) {
                $state = self::COUNTED;
            }
            foreach (array_intersect_key($this->weights[$key], $this->services) as $id => $weight) {
                $this->addRow($id, $item, $state, $weight, $this->costs[$key] ?? []);
            }
        }
        foreach ($nested as $id => $keys) {
            foreach ($keys as $key) {
                $this->addRow($id, $this->items[$key], self::APPLICATION, 0.0, []);
            }
        }
    }

    /**
     * @param array<string, float> $costs
     */
    private function addRow(int $id, CommonDBTM $item, string $state, float $weight, array $costs): void
    {
        ksort($costs);
        $this->services[$id]['unknown'] += in_array($state, self::GAPS, true) ? 1 : 0;
        $this->services[$id]['rows'][] = LinkedItem::present($item) + [
            'itemtype' => $item::class,
            'id'       => (int) $item->getID(),
            'type'     => (string) $item::getTypeName(1),
            'icon'     => (string) $item::getIcon(),
            'part'     => $weight,
            'status'   => $state,
            'costs'    => array_map(static fn (float $cost): float => $cost * $weight, $costs),
        ];
    }

    /**
     * Éléments existants, par clé, une requête par type. Droits non contrôlés.
     *
     * @param list<string> $keys
     * @return array<string, CommonDBTM>
     */
    private static function load(array $keys): array
    {
        $items = [];
        foreach (self::byType($keys) as $itemtype => $ids) {
            foreach (ItemLoader::load($itemtype, $ids) as $id => $item) {
                $items[$itemtype . ':' . $id] = $item;
            }
        }

        return $items;
    }

    /**
     * Identifiants des contrats ou des licences liés à des éléments.
     *
     * @param array<string, list<int>> $byType
     * @param array<string, int> $where
     * @return list<int>
     */
    private static function linkedTo(string $table, string $field, array $byType, array $where = []): array
    {
        global $DB;

        $or = [];
        foreach ($byType as $itemtype => $ids) {
            $or[] = ['itemtype' => $itemtype, 'items_id' => $ids];
        }
        $ids = [];
        $iterator = $or === [] ? [] : $DB->request([
            'SELECT' => $field, 'DISTINCT' => true, 'FROM' => $table, 'WHERE' => $where + ['OR' => $or],
        ]);
        foreach ($iterator as $row) {
            $ids[] = (int) $row[$field];
        }

        return $ids;
    }

    /**
     * Tout ce qui porte chaque contrat ou licence : éléments existants, et personnes. Indépendant des droits,
     * sinon les parts changeraient avec la session.
     *
     * @param list<int> $ids
     * @param array<string, int> $where
     * @return array<int, list<string>>
     */
    private static function bearers(string $table, string $users, string $field, array $ids, array $where = []): array
    {
        global $DB;

        if ($ids === []) {
            return [];
        }
        $links = [];
        foreach ($DB->request(['FROM' => $table, 'WHERE' => $where + [$field => $ids]]) as $row) {
            $links[(string) $row['itemtype']][(int) $row['items_id']][] = (int) $row[$field];
        }
        $bearers = [];
        foreach ($links as $itemtype => $byItem) {
            foreach (ItemLoader::existing($itemtype, array_keys($byItem)) as $itemId) {
                foreach ($byItem[$itemId] as $id) {
                    $bearers[$id][] = $itemtype . ':' . $itemId;
                }
            }
        }
        foreach ($DB->request(['FROM' => $users, 'WHERE' => [$field => $ids]]) as $row) {
            $bearers[(int) $row[$field]][] = 'User:' . $row['users_id'];
        }

        return $bearers;
    }

    /**
     * @param list<string> $keys
     * @return array<string, list<int>>
     */
    private static function byType(array $keys): array
    {
        $byType = [];
        foreach ($keys as $key) {
            [$itemtype, $id] = explode(':', $key, 2);
            $byType[$itemtype][] = (int) $id;
        }

        return $byType;
    }
}
