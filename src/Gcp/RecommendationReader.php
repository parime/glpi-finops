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

namespace GlpiPlugin\Finops\Gcp;

use GlpiPlugin\Finops\RecommendationMath;

/**
 * Lit les recommandations de Google Cloud sur les machines virtuelles (issue #263), par projet et par zone,
 * et les ramène aux lignes communes de ProviderRecommendation::sync(). Deux recommandeurs :
 * - machine inactive, à arrêter :
 *   https://docs.cloud.google.com/compute/docs/instances/viewing-and-applying-idle-vm-recommendations
 * - machine surdimensionnée, à réduire :
 *   https://docs.cloud.google.com/compute/docs/instances/apply-machine-type-recommendations-for-instances
 *
 * Champs lus, d'après
 * https://docs.cloud.google.com/recommender/docs/reference/rest/v1/projects.locations.recommenders.recommendations :
 * name, description, recommenderSubtype (STOP_VM, CHANGE_MACHINE_TYPE), priority, lastRefreshTime,
 * stateInfo.state, primaryImpact.category et costProjection (cost, duration),
 * content.operationGroups[].operations[] (action, path, resource, resourceType, value).
 *
 * Économie : cost est négatif pour une économie (Money : units et nanos de même signe), pour la durée
 * indiquée ; elle est ramenée à 30 jours, la durée des exemples de Google. costInLocalCurrency n'est pas lu :
 * son signe n'est pas documenté.
 *
 * Tout est lu avant d'écrire : la moindre erreur lève GcpException.
 */
final class RecommendationReader
{
    public const RECOMMENDERS = [RecommenderClient::IDLE_VM, RecommenderClient::MACHINE_TYPE];
    public const CATEGORY = 'COST';
    public const INSTANCE = 'compute.googleapis.com/Instance';
    /** Trente jours, en secondes. */
    private const MONTH = 2592000;
    /** Nom complet : https://docs.cloud.google.com/asset-inventory/docs/asset-names */
    private const VM = '#^//compute\.googleapis\.com/projects/([^/]+)/zones/([^/]+)/instances/([^/]+)$#D';

    public function __construct(private readonly RecommenderClient $client)
    {
    }

    /**
     * @param list<array{project: string, zone: string}> $places
     * @return array{rows: list<array<string, mixed>>, rejected: int}
     */
    public function read(array $places): array
    {
        $rows = [];
        $rejected = 0;
        foreach ($places as ['project' => $project, 'zone' => $zone]) {
            foreach (self::RECOMMENDERS as $recommender) {
                foreach ($this->all($project, $zone, $recommender) as $value) {
                    if (self::otherCategory($value)) {
                        continue;
                    }
                    $row = self::row($value);
                    if ($row === null) {
                        $rejected++;
                        continue;
                    }
                    $rows[$row['external_id']] = $row;
                }
            }
        }

        return ['rows' => array_values($rows), 'rejected' => $rejected];
    }

    /**
     * Toutes les pages d'un recommandeur dans une zone.
     *
     * @return list<mixed>
     */
    private function all(string $project, string $zone, string $recommender): array
    {
        $values = [];
        $seen = [];
        $token = '';
        do {
            $seen[$token] = true;
            $answer = $this->client->page($project, $zone, $recommender, $token);
            $page = $answer['recommendations'] ?? [];
            $token = $answer['nextPageToken'] ?? '';
            if (
                !is_array($page) || !array_is_list($page) || !is_string($token)
                || ($token !== '' && isset($seen[$token]))
            ) {
                throw new GcpException(GcpException::R_RESPONSE, 'recommendations', $project . ', ' . $zone);
            }
            array_push($values, ...$page);
        } while ($token !== '');

        return $values;
    }

    /** Recommandation qui vise autre chose que le coût (performances : agrandir la machine). */
    private static function otherCategory(mixed $value): bool
    {
        $category = is_array($value) && is_array($value['primaryImpact'] ?? null)
            ? $value['primaryImpact']['category'] ?? null
            : null;

        return is_string($category) && $category !== self::CATEGORY;
    }

    /**
     * Ligne commune d'une recommandation de coût sur une machine ; null si elle est incomplète.
     *
     * @return array<string, mixed>|null
     */
    public static function row(mixed $value): ?array
    {
        $name = is_array($value) ? RecommendationMath::text($value['name'] ?? null, 1024) : '';
        if (!is_array($value) || $name === '' || !is_array($value['primaryImpact'] ?? null)) {
            return null;
        }
        $operations = self::operations($value);
        $vm = '';
        $target = '';
        foreach ($operations as $operation) {
            if ($vm === '' && ($operation['resourceType'] ?? '') === self::INSTANCE) {
                $vm = RecommendationMath::text($operation['resource'] ?? null);
            }
            if (($operation['path'] ?? '') === '/machineType' && ($operation['action'] ?? '') === 'replace') {
                // « zones/<zone>/machineTypes/<type> » : seul le type aide le lecteur.
                $parts = explode('/', RecommendationMath::text($operation['value'] ?? null));
                $target = (string) end($parts);
            }
        }
        if (preg_match(self::VM, $vm, $m) !== 1) {
            return null;
        }
        [$savings, $currency] = self::savings($value['primaryImpact']['costProjection'] ?? null);
        $state = is_array($value['stateInfo'] ?? null) ? $value['stateInfo']['state'] ?? null : null;

        return [
            'external_id'     => $name,
            'provider'        => BillingLines::PROVIDER,
            'account'         => mb_substr($m[1], 0, 64),
            'region'          => mb_substr($m[2], 0, 64),
            'resource'        => $vm,
            'resources'       => [$vm],
            'resource_type'   => self::INSTANCE,
            'action'          => RecommendationMath::text($value['recommenderSubtype'] ?? null, 128),
            'summary'         => RecommendationMath::text($value['description'] ?? null, 1000),
            'target'          => $target,
            'effort'          => RecommendationMath::text($value['priority'] ?? null, 32),
            'monthly_savings' => $savings,
            'currency'        => $currency,
            'provider_status' => RecommendationMath::text($state, 32),
            'refreshed'       => RecommendationMath::timestamp($value['lastRefreshTime'] ?? null),
        ];
    }

    /**
     * Opérations de tous les groupes, à la suite.
     *
     * @param array<mixed> $value
     * @return list<array<mixed>>
     */
    private static function operations(array $value): array
    {
        $groups = is_array($value['content'] ?? null) ? $value['content']['operationGroups'] ?? null : null;
        $operations = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $list = is_array($group) ? $group['operations'] ?? null : null;
            foreach (is_array($list) ? $list : [] as $operation) {
                if (is_array($operation)) {
                    $operations[] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * Économie sur 30 jours et sa devise ; vides si le coût est absent, illisible ou en hausse.
     *
     * @return array{0: string, 1: string}
     */
    public static function savings(mixed $projection): array
    {
        $cost = is_array($projection) ? $projection['cost'] ?? null : null;
        $duration = is_array($projection) ? $projection['duration'] ?? null : null;
        if (
            !is_array($cost) || !is_string($duration)
            || preg_match('/^(\d{1,10})(?:\.\d+)?s$/D', $duration, $m) !== 1
        ) {
            return ['', ''];
        }
        // Int64 écrit en texte ; un champ nul est omis par l'API.
        $units = $cost['units'] ?? '0';
        $nanos = $cost['nanos'] ?? 0;
        $currency = RecommendationMath::currency($cost['currencyCode'] ?? null);
        if (
            !is_scalar($units) || preg_match('/^-?\d{1,15}$/D', (string) $units) !== 1 || !is_int($nanos)
            || (int) $m[1] === 0 || $currency === ''
        ) {
            return ['', ''];
        }
        $saving = RecommendationMath::amount(-((int) $units + $nanos / 1e9) * self::MONTH / (int) $m[1]);

        return $saving === '' ? ['', ''] : [$saving, $currency];
    }
}
