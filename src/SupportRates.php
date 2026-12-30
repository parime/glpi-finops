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

use GlpiPlugin\Finops\Install\SupportTables;
use User;

/**
 * Réglages du relevé du temps passé (issue #166), onglet Support de la configuration du plugin :
 * tarif horaire par défaut, tarif propre à un technicien, catégories de tâches non facturables. Le
 * droit de configuration est vérifié par front/config.php.
 */
final class SupportRates
{
    /**
     * Tarifs des techniciens.
     *
     * @return array<int, array{rate: float, currency: string}> Par identifiant d'utilisateur.
     */
    public static function byTechnician(): array
    {
        global $DB;

        $rates = [];
        foreach ($DB->request(['FROM' => SupportTables::RATES]) as $row) {
            $rates[(int) $row['users_id']] = [
                'rate' => (float) $row['hourly_rate'], 'currency' => (string) $row['currency'],
            ];
        }

        return $rates;
    }

    /**
     * @return list<array{users_id: int, technician: string, rate: float, currency: string}>
     */
    public static function listing(): array
    {
        $rates = self::byTechnician();
        $names = SupportNames::users(array_keys($rates));
        $rows = [];
        foreach ($rates as $id => $rate) {
            $rows[] = ['users_id' => $id, 'technician' => $names[$id]] + $rate;
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['technician'], $b['technician']));

        return $rows;
    }

    /**
     * Enregistre le tarif d'un technicien (remplace le précédent). Refusé sans technicien existant ou
     * avec un tarif illisible.
     */
    public static function save(int $userId, mixed $rate, string $currency): bool
    {
        global $DB;

        $rate = SupportMath::rate($rate);
        if ($rate === null || $userId <= 0 || !(new User())->getFromDB($userId)) {
            return false;
        }
        $currency = strtoupper(trim($currency));
        $values = [
            'hourly_rate' => $rate,
            'currency'    => preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : Config::defaultCurrency(),
            'date_mod'    => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];

        return (bool) $DB->updateOrInsert(SupportTables::RATES, $values, ['users_id' => $userId]);
    }

    public static function delete(int $userId): void
    {
        global $DB;

        $DB->delete(SupportTables::RATES, ['users_id' => $userId]);
    }

    /** Tarif par défaut, null s'il n'est pas réglé. */
    public static function defaultRate(): ?float
    {
        return SupportMath::rate(Config::load()['support_rate']);
    }

    /**
     * Catégories de tâches non facturables, telles que réglées.
     *
     * @return list<int>
     */
    public static function freeCategories(): array
    {
        return self::ids(explode(',', Config::load()['support_free_categories']));
    }

    /**
     * Catégories non facturables et leurs sous-catégories.
     *
     * @return array<int, true>
     */
    public static function freeCategoryTree(): array
    {
        $tree = [];
        foreach (self::freeCategories() as $id) {
            foreach (getSonsOf('glpi_taskcategories', $id) as $son) {
                $tree[(int) $son] = true;
            }
        }

        return $tree;
    }

    /**
     * Identifiants positifs, sans doublon.
     *
     * @return list<int>
     */
    public static function ids(mixed $values): array
    {
        $ids = array_map(
            static fn (mixed $value): int => is_scalar($value) ? (int) $value : 0,
            is_array($values) ? $values : []
        );

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
