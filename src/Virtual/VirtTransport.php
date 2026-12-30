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

namespace GlpiPlugin\Finops\Virtual;

/**
 * Envoi d'une requête à une plateforme de virtualisation (Proxmox VE, VMware vSphere). Remplacé dans les
 * tests par une fausse plateforme.
 */
interface VirtTransport
{
    /**
     * @param 'GET'|'POST'|'DELETE' $method POST et DELETE ne servent qu'à ouvrir et fermer une session.
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} Code HTTP et corps de la réponse.
     * @throws VirtException Réseau injoignable, certificat ou adresse refusés.
     */
    public function request(string $method, string $url, array $headers): array;
}
