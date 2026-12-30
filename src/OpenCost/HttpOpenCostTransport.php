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

namespace GlpiPlugin\Finops\OpenCost;

use GlpiPlugin\Finops\Sangfor\GuzzleScpTransport;
use GlpiPlugin\Finops\Sangfor\ScpException;

/**
 * Transport réel : le même que celui de Sangfor SCP (proxy de GLPI, liste d'adresses autorisées,
 * aucune redirection suivie, certificat vérifié sauf choix explicite de l'administrateur).
 */
final class HttpOpenCostTransport implements OpenCostTransport
{
    private GuzzleScpTransport $http;

    public function __construct(bool $allowSelfSigned = false)
    {
        $this->http = new GuzzleScpTransport($allowSelfSigned);
    }

    public function get(string $url, array $headers): array
    {
        try {
            return $this->http->request('GET', $url, $headers);
        } catch (ScpException $e) {
            throw new OpenCostException(match ($e->reason) {
                ScpException::R_TLS             => OpenCostException::R_TLS,
                ScpException::R_URL_NOT_ALLOWED => OpenCostException::R_URL_NOT_ALLOWED,
                default                         => OpenCostException::R_NETWORK,
            });
        }
    }
}
