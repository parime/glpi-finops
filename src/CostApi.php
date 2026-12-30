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
use Glpi\DBAL\QueryExpression;
use GlpiPlugin\Finops\Install\CostTables;
use InvalidArgumentException;
use Supplier;

/**
 * API de lecture des coûts importés, pour les autres plugins de GLPI (issue #14, GRC Manager en
 * premier). Seule classe du plugin dont le contrat est stable : docs/cost-api.md.
 *
 * - Lecture seule, dans la session courante : sans le droit de lecture de FinOps, toute méthode rend une
 *   liste vide (isAvailable() distingue « pas de droit » de « pas de coût »). Seules les lignes des
 *   entités de la session comptent ; un élément ou un fournisseur de GLPI doit aussi être lisible.
 * - Un montant par mois ET par monnaie, jamais converti ni arrondi : ne pas additionner deux monnaies.
 * - Coûts importés seulement : ni les contrats et licences de GLPI, ni la répartition d'un cluster
 *   Kubernetes (déjà comprise dans le coût de ses nœuds), ni les règles de refacturation.
 * - Période : deux mois AAAA-MM, bornes comprises. Format faux ou bornes inversées :
 *   InvalidArgumentException. Un mois sans coût n'a pas de ligne.
 *
 * VERSION augmente quand une méthode ou une clé est ajoutée. Une méthode ou une clé publiée n'est ni
 * retirée ni modifiée. Appel depuis un autre plugin :
 *
 *     $api = 'GlpiPlugin\Finops\CostApi';
 *     if (Plugin::isPluginActive('finops') && class_exists($api) && $api::VERSION >= 1
 *         && $api::isAvailable()) {
 *         $rows = $api::byProvider('2026-01', '2026-03');
 *     }
 *
 * @phpstan-type ProviderCost array{provider: string, month: string, currency: string, cost: float}
 * @phpstan-type AccountCost array{provider: string, account: string, month: string, currency: string,
 *     cost: float}
 * @phpstan-type ItemCost array{itemtype: string, items_id: int, provider: string, month: string,
 *     currency: string, cost: float}
 */
final class CostApi
{
    /** Version du contrat ci-dessus. 1 : byProvider, byAccount, forItems, forSupplier, itemtypes. */
    public const VERSION = 1;

    /** La session peut-elle lire des coûts ? */
    public static function isAvailable(): bool
    {
        return Menu::canView();
    }

    /**
     * Types d'éléments de GLPI qui peuvent porter un coût.
     *
     * @return list<string>
     */
    public static function itemtypes(): array
    {
        return Resource::ASSET_TYPES;
    }

    /**
     * Coût mensuel par fournisseur (nom du fournisseur tel qu'importé : « aws », « azure »...).
     *
     * @return list<ProviderCost>
     */
    public static function byProvider(string $from, string $to): array
    {
        return self::sums(['provider'], $from, $to);
    }

    /**
     * Coût mensuel par compte (compte, abonnement ou projet), pour tous les fournisseurs ou un seul.
     *
     * @return list<AccountCost>
     */
    public static function byAccount(string $from, string $to, ?string $provider = null): array
    {
        $where = $provider === null ? [] : [CostTables::LINES . '.provider' => $provider];

        return self::sums(['provider', 'account'], $from, $to, $where);
    }

    /**
     * Coût mensuel d'éléments d'un même type (voir itemtypes()) : somme des ressources qui leur sont
     * rattachées. Un élément illisible, inconnu ou sans coût n'a pas de ligne.
     *
     * @param list<int> $ids
     * @return list<ItemCost>
     */
    public static function forItems(string $itemtype, array $ids, string $from, string $to): array
    {
        self::checkPeriod($from, $to);
        if (!self::isAvailable() || !in_array($itemtype, self::itemtypes(), true)) {
            return [];
        }
        $item = new $itemtype();
        // Pour GLPI, l'identifiant 0 est un nouvel objet, que can() accepterait.
        $readable = array_values(array_filter(
            array_unique($ids),
            static fn (int $id): bool => $id > 0 && $item->can($id, READ)
        ));
        if ($readable === []) {
            return [];
        }
        $lines = CostTables::LINES;
        $resources = CostTables::RESOURCES;

        return self::sums(['provider'], $from, $to, [
            $resources . '.itemtype' => $itemtype,
            $resources . '.items_id' => $readable,
        ], [$resources => ['ON' => [
            $lines     => 'resource',
            $resources => 'resource',
            ['AND' => [
                $resources . '.provider'    => new QueryExpression('`' . $lines . '`.`provider`'),
                $resources . '.entities_id' => new QueryExpression('`' . $lines . '`.`entities_id`'),
            ]],
        ]]]);
    }

    /**
     * Coût mensuel des fournisseurs de coûts reliés à un fournisseur de GLPI (page « Dépendance aux
     * fournisseurs » de FinOps). Vide si le fournisseur de GLPI est illisible ou n'est relié à rien.
     *
     * @return list<ProviderCost>
     */
    public static function forSupplier(int $suppliersId, string $from, string $to): array
    {
        self::checkPeriod($from, $to);
        if (!self::isAvailable() || $suppliersId <= 0 || !(new Supplier())->can($suppliersId, READ)) {
            return [];
        }
        $providers = ProviderSupplier::providersOf($suppliersId);

        return $providers === []
            ? [] : self::sums(['provider'], $from, $to, [CostTables::LINES . '.provider' => $providers]);
    }

    /**
     * @param list<string> $keys Colonnes de regroupement des lignes de coût.
     * @param array<string, mixed> $where
     * @param array<string, mixed> $join Jointure vers les ressources : regroupe aussi par élément.
     * @return list<array<string, mixed>>
     */
    private static function sums(array $keys, string $from, string $to, array $where = [], array $join = []): array
    {
        global $DB;

        self::checkPeriod($from, $to);
        if (!self::isAvailable()) {
            return [];
        }
        $lines = CostTables::LINES;
        $columns = array_map(
            static fn (string $key): string => $lines . '.' . $key,
            [...$keys, 'usage_month', 'currency']
        );
        if ($join !== []) {
            array_unshift($columns, CostTables::RESOURCES . '.itemtype', CostTables::RESOURCES . '.items_id');
        }
        $rows = [];
        $iterator = $DB->request([
            'SELECT'     => [...$columns, 'SUM' => $lines . '.cost AS total'],
            'FROM'       => $lines,
            'INNER JOIN' => $join,
            // Critères en liste : aucun ne peut en remplacer un autre.
            'WHERE'      => array_values(array_filter([
                $where,
                (new DbUtils())->getEntitiesRestrictCriteria($lines, '', '', false),
                [$lines . '.usage_month' => ['>=', $from]],
                [$lines . '.usage_month' => ['<=', $to]],
            ])),
            'GROUPBY'    => $columns,
            'ORDER'      => $columns,
        ]);
        foreach ($iterator as $row) {
            $item = $join === [] ? [] : [
                'itemtype' => (string) $row['itemtype'], 'items_id' => (int) $row['items_id'],
            ];
            foreach ($keys as $key) {
                $item[$key] = (string) $row[$key];
            }
            $rows[] = $item + [
                'month'    => (string) $row['usage_month'],
                'currency' => (string) $row['currency'],
                'cost'     => (float) $row['total'],
            ];
        }

        return $rows;
    }

    private static function checkPeriod(string $from, string $to): void
    {
        foreach ([$from, $to] as $month) {
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) !== 1) {
                throw new InvalidArgumentException('Month expected as YYYY-MM.');
            }
        }
        if ($from > $to) {
            throw new InvalidArgumentException('The first month is after the last one.');
        }
    }
}
