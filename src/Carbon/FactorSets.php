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

namespace GlpiPlugin\Finops\Carbon;

use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\Install\CarbonTables;
use GlpiPlugin\Finops\Menu;
use Session;

/**
 * Jeux de facteurs d'émission par montant dépensé (issue #21), datés et versionnés : celui fourni avec le plugin
 * et ceux de l'administrateur. Un jeu ne se modifie pas : une nouvelle version est un nouveau jeu. Aucun n'est
 * choisi au départ, donc rien n'est estimé.
 *
 * Jeu fourni : facteur 518210 (« Data Processing, Hosting, and Related Services ») des « Supply Chain Greenhouse
 * Gas Emission Factors v1.3 by NAICS-6 » de l'agence américaine de l'environnement (EPA), du 5 juillet 2024 :
 * 0,093 kg CO2e par dollar de 2022, prix d'achat, marges comprises (la marge de cette activité est nulle).
 * https://doi.org/10.23719/1531143. Domaine public (17 U.S.C. § 105), redistribution libre :
 * https://pasteur.epa.gov/license/sciencehub-license.html
 *
 * Écartés : la version 1.4, publiée hors de l'EPA, en CC BY 4.0, avec une autre base (dollar de 2024) ; les
 * coefficients de Cloud Carbon Footprint, qui demandent une consommation (vCPU-heures, Go) que les lignes de coût
 * de FinOps ne gardent pas.
 *
 * @phpstan-import-type Factor from FactorCsv
 * @phpstan-type Set array{id: string, name: string, version: string, published_on: string, source: string,
 *     license: string, builtin: bool}
 */
final class FactorSets
{
    public const BUILTIN = 'epa-1.3';
    public const BUILTIN_SOURCE = 'https://doi.org/10.23719/1531143';
    public const BUILTIN_KG = 0.093;
    /** Hébergement et services de cloud seulement : ni logiciel en ligne, ni matériel sur site. */
    public const BUILTIN_PROVIDERS = [
        Providers::AWS, Providers::AZURE, Providers::GCP, 'ovhcloud', 'scaleway',
    ];

    public const SAVED = 'saved';
    public const DUPLICATE = 'duplicate';
    public const IN_USE = 'in_use';
    public const INVALID = 'invalid';

    /**
     * Réglage de l'empreinte carbone. L'onglet est nommé : sans lui, l'assistant de configuration peut s'ouvrir.
     */
    public static function configUrl(): string
    {
        return Menu::url('config', ['tab' => ConfigPage::TAB_GENERAL]) . '#finops-carbon';
    }

    public static function isEnabled(): bool
    {
        return Config::load()['carbon_enabled'] === '1';
    }

    /** Jeu choisi, vide si rien n'est estimé. */
    public static function current(): string
    {
        return Config::load()['carbon_factor_set'];
    }

    /**
     * @return array<string, Set> Par identifiant : celui du plugin, puis ceux de l'administrateur.
     */
    public static function all(): array
    {
        global $DB;

        $sets = [self::BUILTIN => [
            'id'           => self::BUILTIN,
            'name'         => 'US EPA Supply Chain GHG Emission Factors, NAICS 518210',
            'version'      => 'v1.3.0',
            'published_on' => '2024-07-05',
            'source'       => self::BUILTIN_SOURCE,
            'license'      => 'Public domain (17 U.S.C. § 105)',
            'builtin'      => true,
        ]];
        foreach ($DB->request(['FROM' => CarbonTables::SETS, 'ORDER' => ['name ASC', 'id DESC']]) as $row) {
            $sets['set-' . $row['id']] = [
                'id'           => 'set-' . $row['id'],
                'name'         => (string) $row['name'],
                'version'      => (string) $row['version'],
                'published_on' => (string) $row['published_on'],
                'source'       => (string) $row['source'],
                'license'      => (string) $row['license'],
                'builtin'      => false,
            ];
        }

        return $sets;
    }

    /**
     * @return list<Factor> Vide pour un jeu inconnu.
     */
    public static function factors(string $set): array
    {
        global $DB;

        if ($set === self::BUILTIN) {
            return array_map(static fn (string $provider): array => [
                'provider' => $provider, 'service' => '', 'region' => '', 'currency' => 'USD', 'kg' => self::BUILTIN_KG,
            ], self::BUILTIN_PROVIDERS);
        }
        $factors = [];
        $iterator = $DB->request([
            'FROM'  => CarbonTables::FACTORS,
            'WHERE' => ['plugin_finops_carbonfactorsets_id' => self::number($set)],
            'ORDER' => 'id ASC',
        ]);
        foreach ($iterator as $row) {
            $factors[] = [
                'provider' => (string) $row['provider'],
                'service'  => (string) $row['service'],
                'region'   => (string) $row['region'],
                'currency' => (string) $row['currency'],
                'kg'       => (float) $row['kg_per_unit'],
            ];
        }

        return $factors;
    }

    /**
     * Enregistre un jeu. L'appelant a vérifié le droit de configuration.
     *
     * @param array{name: string, version: string, published_on: string, source: string, license: string} $set
     * @param list<Factor> $factors
     * @return self::SAVED|self::DUPLICATE|self::INVALID
     */
    public static function save(array $set, array $factors): string
    {
        global $DB;

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $set['published_on']);
        if (
            $factors === [] || in_array('', $set, true) || $date === false
            || $date->format('Y-m-d') !== $set['published_on']
        ) {
            return self::INVALID;
        }
        $same = ['name' => $set['name'], 'version' => $set['version']];
        if (countElementsInTable(CarbonTables::SETS, $same) > 0) {
            return self::DUPLICATE;
        }
        $DB->beginTransaction();
        try {
            $DB->insert(CarbonTables::SETS, $set + [
                'users_id'      => (int) Session::getLoginUserID(),
                'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            ]);
            $id = (int) $DB->insertId();
            foreach ($factors as $factor) {
                $kilos = number_format($factor['kg'], 10, '.', '');
                unset($factor['kg']);
                $DB->insert(CarbonTables::FACTORS, $factor + [
                    'plugin_finops_carbonfactorsets_id' => $id, 'kg_per_unit' => $kilos,
                ]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return self::SAVED;
    }

    /**
     * Supprime un jeu de l'administrateur, sauf s'il est choisi ou gardé par un mois clos.
     *
     * @return self::SAVED|self::IN_USE|self::INVALID
     */
    public static function delete(string $set): string
    {
        global $DB;

        $id = self::number($set);
        if ($id === 0 || !isset(self::all()[$set])) {
            return self::INVALID;
        }
        if (self::current() === $set || countElementsInTable(CarbonTables::FROZEN, ['factor_set' => $set]) > 0) {
            return self::IN_USE;
        }
        $DB->delete(CarbonTables::FACTORS, ['plugin_finops_carbonfactorsets_id' => $id]);
        $DB->delete(CarbonTables::SETS, ['id' => $id]);

        return self::SAVED;
    }

    private static function number(string $set): int
    {
        return preg_match('/^set-([1-9]\d{0,9})$/D', $set, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * Mois clos : le jeu du moment est gardé, pour que les estimations du mois ne changent plus.
     *
     * @param list<int> $entities
     */
    public static function freeze(array $entities, string $month, string $now): void
    {
        global $DB;

        self::release($entities, $month);
        foreach (self::isEnabled() ? $entities : [] as $entity) {
            $DB->insert(CarbonTables::FROZEN, [
                'entities_id' => $entity, 'usage_month' => $month, 'factor_set' => self::current(),
                'date_creation' => $now,
            ]);
        }
    }

    /**
     * @param list<int> $entities
     */
    public static function release(array $entities, string $month): void
    {
        global $DB;

        if ($entities !== []) {
            $DB->delete(CarbonTables::FROZEN, ['entities_id' => $entities, 'usage_month' => $month]);
        }
    }

    /**
     * @param list<string> $months
     * @return array<string, string> « entité|mois » => jeu gardé à la clôture.
     */
    public static function frozen(array $months): array
    {
        global $DB;

        $frozen = [];
        $iterator = $months === [] ? [] : $DB->request([
            'FROM'  => CarbonTables::FROZEN,
            'WHERE' => ['usage_month' => $months] + getEntitiesRestrictCriteria(CarbonTables::FROZEN),
        ]);
        foreach ($iterator as $row) {
            $frozen[$row['entities_id'] . '|' . $row['usage_month']] = (string) $row['factor_set'];
        }

        return $frozen;
    }
}
