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

use GlpiPlugin\Finops\Sangfor\GuzzleScpTransport;
use GlpiPlugin\Finops\Sangfor\ScpException;

/**
 * Transport réel : le même que celui de Sangfor SCP (proxy de GLPI, liste d'adresses autorisées,
 * aucune redirection suivie, certificat vérifié sauf choix explicite de l'administrateur).
 */
final class HttpVirtTransport implements VirtTransport
{
    private GuzzleScpTransport $http;

    public function __construct(bool $allowSelfSigned = false)
    {
        $this->http = new GuzzleScpTransport($allowSelfSigned);
    }

    public function request(string $method, string $url, array $headers): array
    {
        try {
            return $this->http->request($method, $url, $headers);
        } catch (ScpException $e) {
            throw new VirtException(match ($e->reason) {
                ScpException::R_TLS             => VirtException::R_TLS,
                ScpException::R_URL_NOT_ALLOWED => VirtException::R_URL_NOT_ALLOWED,
                default                         => VirtException::R_NETWORK,
            });
        }
    }
}
