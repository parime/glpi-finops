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

namespace GuzzleHttp;

/**
 * Doublure du client Guzzle livré avec GLPI (et non avec le plugin), pour construire les transports
 * dans les tests unitaires sans GLPI. Aucun réseau : une requête qui arrive jusqu'ici fait échouer
 * le test, avec une exception que les transports n'interceptent pas.
 */
final class Client
{
    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $uri, array $options = []): never
    {
        throw new \LogicException(sprintf('Appel réseau dans un test unitaire : %s %s', $method, $uri));
    }
}
