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

namespace GlpiPlugin\Finops\Ai;

/**
 * Envoi d'une requête GET à l'API de coûts d'un fournisseur d'IA. Remplacé dans les tests par des
 * réponses simulées.
 */
interface AiTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} Code HTTP et corps de la réponse.
     * @throws AiException Réseau injoignable ou adresse refusée par GLPI.
     */
    public function get(string $url, array $headers): array;
}
