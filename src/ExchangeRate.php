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

use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use Session;

/**
 * Taux de change mensuels vers la devise de référence (issue #25), saisis ou importés dans Gestion >
 * FinOps > Import. Aucun appel à un service extérieur. Sans devise de référence, rien n'est converti.
 *
 * Les taux sont communs à toutes les entités : les écrire demande le droit d'import sur l'entité racine.
 * Dès qu'une entité a clos un mois (ClosedMonth), ses taux ne se modifient ni ne se suppriment plus tant
 * que le mois n'est pas rouvert. Un taux encore absent peut être ajouté : aucun montant converti ne change.
 *
 * @phpstan-import-type Converted from ConversionMath
 */
final class ExchangeRate
{
    /** Taux affichés au plus dans la page d'import. */
    public const MAX_ROWS = 120;

    public const SAVED = 'saved';
    public const LOCKED = 'locked';
    public const INVALID = 'invalid';

    /** Devise de référence, vide si la conversion est désactivée. */
    public static function reference(): string
    {
        return Config::load()['reference_currency'];
    }

    public static function canManage(int $right = CREATE): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, $right) && Session::haveAccessToEntity(0);
    }

    /**
     * Total converti de montants par devise et par mois ; null si la conversion est désactivée ou inutile.
     *
     * @param array<string, array<string, float>> $amounts Devise => mois => montant non arrondi.
     * @return Converted|null
     */
    public static function convert(array $amounts): ?array
    {
        return self::convertAll([$amounts])[0];
    }

    /**
     * Même chose pour plusieurs séries, avec une seule lecture des taux.
     *
     * @template K of array-key
     * @param array<K, array<string, array<string, float>>> $series
     * @return array<K, Converted|null>
     */
    public static function convertAll(array $series, bool $always = false): array
    {
        $reference = self::reference();
        $months = [];
        foreach ($reference === '' ? [] : $series as $amounts) {
            foreach ($amounts as $byMonth) {
                $months += array_fill_keys(array_keys($byMonth), true);
            }
        }
        $rates = self::rates(array_map('strval', array_keys($months)), $reference);

        return array_map(
            static fn (array $amounts): ?array => ConversionMath::convert(
                $amounts,
                $rates,
                $reference,
                $always
            ),
            $series
        );
    }

    /**
     * Total converti de tables « une par devise, une ligne par mois » (coûts importés, contrats et licences,
     * coût d'une application).
     *
     * @param list<array{currency: string, rows: list<array{month: string, total: float}>}> $tables
     * @return Converted|null
     */
    public static function convertTables(array $tables): ?array
    {
        $amounts = [];
        foreach ($tables as $table) {
            $amounts[$table['currency']] = array_column($table['rows'], 'total', 'month');
        }

        return self::convert($amounts);
    }

    /**
     * @param list<string> $months
     * @return array<string, array<string, float>> Mois => devise => taux.
     */
    private static function rates(array $months, string $reference): array
    {
        global $DB;

        $rates = [];
        $iterator = $months === [] ? [] : $DB->request([
            'SELECT' => ['usage_month', 'currency', 'rate'],
            'FROM'   => ExchangeRateTables::RATES,
            'WHERE'  => ['usage_month' => $months, 'reference_currency' => $reference],
        ]);
        foreach ($iterator as $row) {
            $rates[(string) $row['usage_month']][(string) $row['currency']] = (float) $row['rate'];
        }

        return $rates;
    }

    /**
     * Enregistre un taux. L'appelant a vérifié canManage().
     *
     * @return self::SAVED|self::LOCKED|self::INVALID
     */
    public static function save(string $month, string $currency, string $rate): string
    {
        $reference = self::reference();
        $currency = RecommendationMath::currency($currency);
        $value = ConversionMath::rate($rate);
        if (
            $reference === '' || $currency === '' || $currency === $reference || $value === null
            || !UnitCostMath::isMonth($month)
        ) {
            return self::INVALID;
        }

        return self::saveAll([['month' => $month, 'currency' => $currency, 'rate' => $value]]) === []
            ? self::SAVED
            : self::LOCKED;
    }

    /**
     * Enregistre des taux déjà validés, tous ou aucun : si un taux d'un mois clos devait changer, rien
     * n'est écrit.
     *
     * @param list<array{month: string, currency: string, rate: string}> $rates
     * @return list<string> Mois clos qui empêchent l'enregistrement.
     */
    public static function saveAll(array $rates): array
    {
        global $DB;

        $reference = self::reference();
        $months = array_values(array_unique(array_column($rates, 'month')));
        $closed = self::closed($months);
        $known = [];
        $iterator = $months === [] ? [] : $DB->request([
            'FROM'  => ExchangeRateTables::RATES,
            'WHERE' => ['usage_month' => $months, 'reference_currency' => $reference],
        ]);
        foreach ($iterator as $row) {
            $known[$row['usage_month'] . $row['currency']] = $row;
        }
        $blocked = [];
        $changes = [];
        foreach ($rates as $rate) {
            $current = $known[$rate['month'] . $rate['currency']] ?? null;
            if ($current !== null && (string) $current['rate'] === $rate['rate']) {
                continue;
            }
            if ($current !== null && isset($closed[$rate['month']])) {
                $blocked[$rate['month']] = true;
            }
            $changes[] = [$rate, $current];
        }
        if ($blocked !== []) {
            return array_map('strval', array_keys($blocked));
        }
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $DB->beginTransaction();
        try {
            foreach ($changes as [$rate, $current]) {
                $values = [
                    'rate' => $rate['rate'], 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => $now,
                ];
                if ($current !== null) {
                    $DB->update(ExchangeRateTables::RATES, $values, ['id' => (int) $current['id']]);
                    continue;
                }
                $DB->insert(ExchangeRateTables::RATES, $values + [
                    'usage_month'        => $rate['month'],
                    'currency'           => $rate['currency'],
                    'reference_currency' => $reference,
                    'date_creation'      => $now,
                ]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return [];
    }

    /**
     * Supprime un taux, sauf d'un mois clos. L'appelant a vérifié canManage(PURGE).
     *
     * @return self::SAVED|self::LOCKED|self::INVALID
     */
    public static function delete(int $id): string
    {
        global $DB;

        $row = $DB->request(['FROM' => ExchangeRateTables::RATES, 'WHERE' => ['id' => $id]])->current();
        if (!is_array($row)) {
            return self::INVALID;
        }
        if (self::closed([(string) $row['usage_month']]) !== []) {
            return self::LOCKED;
        }
        $DB->delete(ExchangeRateTables::RATES, ['id' => $id]);

        return self::SAVED;
    }

    /**
     * Taux vers la devise de référence, du mois le plus récent au plus ancien.
     *
     * @return list<array{id: int, month: string, currency: string, rate: string, user: string, date: string,
     *     closed: bool}>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = iterator_to_array($DB->request([
            'FROM'  => ExchangeRateTables::RATES,
            'WHERE' => ['reference_currency' => self::reference()],
            'ORDER' => ['usage_month DESC', 'currency ASC'],
            'LIMIT' => self::MAX_ROWS,
        ]), false);
        $closed = self::closed(array_values(array_unique(array_map('strval', array_column($rows, 'usage_month')))));

        return array_map(static fn (array $row): array => [
            'id'       => (int) $row['id'],
            'month'    => (string) $row['usage_month'],
            'currency' => (string) $row['currency'],
            'rate'     => ConversionMath::display((string) $row['rate']),
            'user'     => getUserName((int) $row['users_id']),
            'date'     => (string) $row['date_mod'],
            'closed'   => isset($closed[$row['usage_month']]),
        ], $rows);
    }

    /**
     * Taux qui manquent pour convertir les coûts importés des entités de la session, sur les 12 derniers
     * mois jusqu'à $today.
     *
     * @return array<string, list<string>> Devise => mois.
     */
    public static function missing(string $today): array
    {
        global $DB;

        $table = CostTables::LINES;
        $reference = self::reference();
        $months = UnitCostMath::months($today, CostReport::MONTHS);
        $rates = self::rates($months, $reference);
        $missing = [];
        $iterator = $reference === '' ? [] : $DB->request([
            'SELECT'   => ['usage_month', 'currency'],
            'DISTINCT' => true,
            'FROM'     => $table,
            'WHERE'    => ['usage_month' => $months, 'NOT' => ['currency' => $reference]]
                + getEntitiesRestrictCriteria($table),
            'ORDER'    => ['currency ASC', 'usage_month DESC'],
        ]);
        foreach ($iterator as $row) {
            if (!isset($rates[(string) $row['usage_month']][(string) $row['currency']])) {
                $missing[(string) $row['currency']][] = (string) $row['usage_month'];
            }
        }

        return $missing;
    }

    /**
     * Mois clos dans au moins une entité, quelles que soient celles de la session.
     *
     * @param list<string> $months
     * @return array<string, true>
     */
    private static function closed(array $months): array
    {
        global $DB;

        $closed = [];
        $iterator = $months === [] ? [] : $DB->request([
            'SELECT'   => 'usage_month',
            'DISTINCT' => true,
            'FROM'     => AccountingExportTables::CLOSED_MONTHS,
            'WHERE'    => ['usage_month' => $months],
        ]);
        foreach ($iterator as $row) {
            $closed[(string) $row['usage_month']] = true;
        }

        return $closed;
    }
}
