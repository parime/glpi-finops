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

namespace GlpiPlugin\Finops\Graph;

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\EntraClient;
use GlpiPlugin\Finops\RecommendationMath;

/**
 * Nombres de licences lus dans Microsoft Graph (issue #172), ramenés à un objet par produit :
 * - subscribedSku : https://learn.microsoft.com/en-us/graph/api/resources/subscribedsku ;
 * - prepaidUnits (enabled, warning, suspended, lockedOut) :
 *   https://learn.microsoft.com/en-us/graph/api/resources/licenseunitsdetail ;
 * - assignedLicenses d'un compte, licences héritées d'un groupe comprises :
 *   https://learn.microsoft.com/en-us/graph/api/resources/user.
 *
 * Un nombre absent ou invalide vaut null (« Non vérifié » à l'écran), jamais zéro. Aucun identifiant
 * de personne ne sort de cette classe.
 *
 * @phpstan-type Sku array{sku_id: string, sku_part_number: string, applies_to: string,
 *     capability_status: string, enabled: ?int, warning: ?int, suspended: ?int, locked_out: ?int,
 *     consumed: ?int}
 */
final class LicenseReader
{
    private const UNITS = [
        'enabled' => 'enabled', 'warning' => 'warning', 'suspended' => 'suspended', 'locked_out' => 'lockedOut',
    ];

    public function __construct(private readonly GraphClient $client)
    {
    }

    /**
     * Produits du locataire, par identifiant skuId. Un même produit présent plusieurs fois (plusieurs
     * comptes de facturation, champ accountId) est additionné.
     *
     * @return array{skus: array<string, Sku>, rejected: int}
     */
    public function skus(): array
    {
        $skus = [];
        $rejected = 0;
        foreach ($this->client->subscribedSkus() as $item) {
            $sku = self::sku($item);
            if ($sku === null) {
                $rejected++;
                continue;
            }
            $known = $skus[$sku['sku_id']] ?? null;
            if ($known !== null) {
                foreach (['enabled', 'warning', 'suspended', 'locked_out', 'consumed'] as $field) {
                    $sku[$field] = $sku[$field] === null || $known[$field] === null
                        ? null
                        : $sku[$field] + $known[$field];
                }
                if ($known['capability_status'] === 'Enabled') {
                    $sku['capability_status'] = 'Enabled';
                }
            }
            $skus[$sku['sku_id']] = $sku;
        }

        return ['skus' => $skus, 'rejected' => $rejected];
    }

    /**
     * Nombre de comptes désactivés qui portent chaque produit. Une réponse incomplète lève une
     * exception : le nombre reste non vérifié plutôt que trop faible.
     *
     * @return array<string, int>
     */
    public function disabledCounts(): array
    {
        $counts = [];
        foreach ($this->client->disabledUsers() as $user) {
            $licenses = is_array($user) ? ($user['assignedLicenses'] ?? null) : null;
            if (!is_array($licenses) || !is_bool($user['accountEnabled'] ?? null)) {
                throw new AzureException(AzureException::R_RESPONSE, 'user');
            }
            if ($user['accountEnabled']) {
                continue;
            }
            $ids = [];
            foreach ($licenses as $license) {
                $id = self::guid(is_array($license) ? ($license['skuId'] ?? null) : null);
                if ($id === '') {
                    throw new AzureException(AzureException::R_RESPONSE, 'assignedLicenses');
                }
                $ids[$id] = true;
            }
            foreach (array_keys($ids) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** Vérifie que les comptes désactivés peuvent être lus : une page d'un seul compte. */
    public function checkDisabledUsers(): void
    {
        foreach ($this->client->disabledUsers(1) as $ignored) {
            return;
        }
    }

    /**
     * @return Sku|null
     */
    private static function sku(mixed $item): ?array
    {
        $id = self::guid(is_array($item) ? ($item['skuId'] ?? null) : null);
        if ($id === '') {
            return null;
        }
        $units = is_array($item['prepaidUnits'] ?? null) ? $item['prepaidUnits'] : [];
        $sku = [
            'sku_id'            => $id,
            'sku_part_number'   => self::name($item['skuPartNumber'] ?? null, 255),
            'applies_to'        => self::name($item['appliesTo'] ?? null, 32),
            'capability_status' => self::name($item['capabilityStatus'] ?? null, 32),
        ];
        foreach (self::UNITS as $field => $property) {
            $sku[$field] = self::units($units[$property] ?? null);
        }

        return $sku + ['consumed' => self::units($item['consumedUnits'] ?? null)];
    }

    /** Nombre d'unités : entier de zéro à 2^31 - 1 (Int32), sinon null. */
    private static function units(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 2147483647 ? $value : null;
    }

    private static function guid(mixed $value): string
    {
        return is_string($value) && preg_match(EntraClient::GUID_PATTERN, $value) === 1 ? strtolower($value) : '';
    }

    private static function name(mixed $value, int $max): string
    {
        return RecommendationMath::text($value, $max);
    }
}
