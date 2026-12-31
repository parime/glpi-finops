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

use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Client en lecture seule de l'API Recommender (issue #263) : une seule méthode appelée,
 * recommendations.list. Documentation officielle suivie :
 * - https://docs.cloud.google.com/recommender/docs/reference/rest/v1/projects.locations.recommenders.recommendations
 *   (méthode « list ») ;
 * - https://docs.cloud.google.com/recommender/docs/using-api#list_recommendations
 * - quota : 100 lectures par jour et par organisation sans contrat de support
 *   (https://docs.cloud.google.com/recommender/quotas), d'où le plafond d'appels.
 *
 * Portée du jeton : la méthode n'en accepte qu'une, cloud-platform. Elle n'est demandée que pour ces appels ;
 * ce que le jeton permet reste borné par les rôles du compte de service, en lecture seule. L'en-tête
 * facultatif x-goog-user-project n'est pas envoyé, il exigerait un droit de plus : le projet du compte de
 * service sert de projet de quota (https://docs.cloud.google.com/docs/quotas/quota-project).
 */
final class RecommenderClient extends GoogleClient
{
    protected const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    public const API = 'https://recommender.googleapis.com/v1/projects/';
    public const IDLE_VM = 'google.compute.instance.IdleResourceRecommender';
    public const MACHINE_TYPE = 'google.compute.instance.MachineTypeRecommender';

    private int $calls = 0;

    public function __construct(
        AzureTransport $transport,
        ServiceAccountKey $key,
        int $now,
        private readonly int $maxCalls,
    ) {
        parent::__construct($transport, $key, $now);
    }

    /** Appels à Recommender déjà faits (le jeton ne compte pas dans son quota). */
    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * Une page de recommandations d'un projet et d'une zone.
     *
     * @return array<string, mixed>
     */
    public function page(string $project, string $zone, string $recommender, string $pageToken = ''): array
    {
        $place = $project . ', ' . $zone;
        if ($this->calls >= $this->maxCalls) {
            throw new GcpException(GcpException::R_RECO_TOO_MANY);
        }
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        $this->calls++;
        [$status, $answer] = $this->send(
            'GET',
            self::API . rawurlencode($project) . '/locations/' . rawurlencode($zone) . '/recommenders/'
                . $recommender . '/recommendations'
                . ($pageToken === '' ? '' : '?pageToken=' . rawurlencode($pageToken)),
            $headers,
            ''
        );
        if ($status !== 200) {
            throw GcpException::fromRecommender($status, $answer ?? [], $place);
        }
        // Sans recommandation, l'objet JSON est vide : seul un corps illisible est une erreur.
        return $answer ?? throw new GcpException(GcpException::R_RESPONSE, 'HTTP 200', $place);
    }
}
