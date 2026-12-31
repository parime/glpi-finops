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

/**
 * Projets et zones où lire les recommandations (issue #263), saisis dans les réglages : listes séparées par
 * des virgules, des espaces ou des retours à la ligne. Fonctions pures.
 */
final class RecommendationPlaces
{
    /** Couples projet et zone par lecture : deux appels chacun, pour un quota gratuit de 100 par jour. */
    public const MAX = 20;
    /**
     * « europe-west1-b », et zones d'IA « us-west4-ai2b »
     * (https://docs.cloud.google.com/compute/docs/regions-zones).
     */
    public const ZONE = '/^[a-z]+-[a-z]+\d+-(?:ai\d+)?[a-z]$/D';

    /**
     * Liste écrite « a, b », sans doublon ; null si un élément n'a pas la forme attendue.
     */
    public static function clean(string $list, string $pattern): ?string
    {
        $items = self::split(strtolower($list));
        foreach ($items as $item) {
            if (preg_match($pattern, $item) !== 1) {
                return null;
            }
        }

        return implode(', ', $items);
    }

    public static function projectPattern(): string
    {
        return '/^' . BillingTable::PROJECT . '$/D';
    }

    /**
     * @return list<string>
     */
    public static function split(string $list): array
    {
        return array_values(array_unique(preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * Couples à lire. Zones saisies : dans chaque projet saisi, sinon dans celui du compte de service. Sans
     * zone saisie : celles des machines vues dans les coûts, limitées aux projets saisis s'il y en a.
     *
     * @param list<array{project: string, zone: string}> $seen
     * @return list<array{project: string, zone: string}>
     */
    public static function build(string $projects, string $zones, string $ownProject, array $seen): array
    {
        $projectList = self::split($projects);
        $places = [];
        foreach (self::split($zones) as $zone) {
            foreach ($projectList ?: [$ownProject] as $project) {
                $places[] = ['project' => $project, 'zone' => $zone];
            }
        }
        if ($zones === '') {
            $places = array_values(array_filter(
                $seen,
                static fn (array $place): bool => $projectList === []
                    || in_array($place['project'], $projectList, true)
            ));
        }
        if ($places === []) {
            throw new GcpException(GcpException::R_RECO_NO_ZONE);
        }
        if (count($places) > self::MAX) {
            throw new GcpException(GcpException::R_RECO_TOO_MANY);
        }

        return $places;
    }
}
