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

use GlpiPlugin\Finops\Install\M365Tables;
use GlpiPlugin\Finops\Install\RecommendationTables;

/**
 * Économies sur les licences Microsoft 365 (issue #172), suivies comme les autres recommandations
 * d'économies (issue #132) : à étudier, retenue, écartée avec un motif, réalisée, ticket proposé sur
 * clic. Deux constats par produit, car ils n'appellent pas la même décision :
 * - licences payées et attribuées à personne : en réduire le nombre au renouvellement ;
 * - licences de comptes désactivés : vérifier les comptes, puis libérer leurs licences.
 *
 * La ligne enregistrée ne porte que des codes et des nombres (action : le constat ; target : le nombre
 * de licences) ; les phrases sont écrites à l'affichage, dans la langue du lecteur (texts()).
 */
final class M365Savings
{
    /** Source et fournisseur des recommandations enregistrées. */
    public const SOURCE = 'm365_licenses';
    public const PROVIDER = 'microsoft365';

    public const UNASSIGNED = 'unassigned';
    public const DISABLED = 'disabled';
    /** Constat => nombre et coût mensuel dans M365License::present(). */
    private const KINDS = [
        self::UNASSIGNED => ['unassigned', 'unassigned_cost'],
        self::DISABLED   => ['reclaimable', 'disabled_cost'],
    ];

    public static function externalId(string $skuId, string $kind): string
    {
        return $skuId . ':' . $kind;
    }

    /**
     * Met à jour les recommandations d'un locataire d'après ses licences enregistrées. Un constat sans
     * prix n'est pas créé (abonnements gratuits), mais un constat déjà suivi est gardé, sans montant.
     * Un nombre non vérifié laisse le constat tel quel : il ne passe pas pour réglé.
     */
    public static function sync(M365Tenant $tenant): void
    {
        global $DB;

        $source = ['source' => self::SOURCE, 'source_id' => (int) $tenant->getID()];
        $known = array_flip(array_column(iterator_to_array($DB->request([
            'SELECT' => 'external_id', 'FROM' => RecommendationTables::RECOMMENDATIONS, 'WHERE' => $source,
        ]), false), 'external_id'));
        $rows = [];
        $unverified = [];
        $iterator = $DB->request([
            'FROM'  => M365Tables::LICENSES,
            'WHERE' => ['plugin_finops_m365tenants_id' => $source['source_id'], 'is_active' => 1],
        ]);
        foreach ($iterator as $fields) {
            $license = M365License::present($fields);
            foreach (self::KINDS as $kind => [$units, $cost]) {
                $id = self::externalId($license['sku_id'], $kind);
                if ($license[$units] === null) {
                    $unverified[] = $id;
                } elseif ($license[$units] > 0 && ($license[$cost] > 0 || isset($known[$id]))) {
                    $rows[] = self::row($tenant, $license, $kind, (int) $license[$units], $license[$cost]);
                }
            }
        }
        ProviderRecommendation::sync(
            self::SOURCE,
            $source['source_id'],
            (int) $tenant->fields['entities_id'],
            $rows,
            $unverified
        );
    }

    /**
     * @param array<string, mixed> $license
     * @return array<string, mixed>
     */
    private static function row(M365Tenant $tenant, array $license, string $kind, int $units, ?float $cost): array
    {
        return [
            'external_id'     => self::externalId((string) $license['sku_id'], $kind),
            'provider'        => self::PROVIDER,
            'account'         => mb_substr((string) $tenant->fields['name'], 0, 64),
            'region'          => '',
            'resource'        => (string) $license['name'],
            'resources'       => [],
            'resource_type'   => '',
            'action'          => $kind,
            'summary'         => '',
            'target'          => (string) $units,
            'effort'          => '',
            'monthly_savings' => RecommendationMath::amount($cost),
            'currency'        => $cost === null ? '' : (string) $license['currency'],
            'provider_status' => '',
            'refreshed'       => (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s')),
        ];
    }

    /**
     * Constat et action proposée, traduits.
     *
     * @return array{summary: string, target: string}
     */
    public static function texts(string $kind, int $units): array
    {
        return $kind === self::DISABLED ? [
            'summary' => sprintf(_n(
                '%d license assigned to a disabled account',
                '%d licenses assigned to disabled accounts',
                $units,
                'finops'
            ), $units),
            'target'  => __(
                'Check these accounts, remove their licenses in Microsoft 365, then buy fewer at the next renewal',
                'finops'
            ),
        ] : [
            'summary' => sprintf(_n(
                '%d license paid for and assigned to nobody',
                '%d licenses paid for and assigned to nobody',
                $units,
                'finops'
            ), $units),
            'target'  => __('Assign them, or buy fewer at the next renewal', 'finops'),
        ];
    }

    /**
     * Recommandations des entités de la session, par locataire, produit et constat.
     *
     * @return array<int, array<string, array<string, mixed>>>
     */
    public static function byLicense(): array
    {
        $map = [];
        foreach (ProviderRecommendation::listing('', self::PROVIDER) as $row) {
            $map[(int) $row['source_id']][(string) $row['external_id']] = $row;
        }

        return $map;
    }
}
