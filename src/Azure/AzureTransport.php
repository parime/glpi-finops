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

namespace GlpiPlugin\Finops\Azure;

/**
 * Envoi d'une requête HTTPS à Microsoft Entra ID, à Azure Cost Management ou au stockage du
 * rapport. Remplacé dans les tests par un faux Azure (tests/Fake/FakeAzureCostManagement.php).
 */
interface AzureTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string} Code HTTP, en-têtes de la réponse
     *     (noms en minuscules) et corps, tronqué au-delà de $maxBytes octets.
     * @throws AzureException Réseau injoignable ou adresse refusée par GLPI.
     */
    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array;
}
