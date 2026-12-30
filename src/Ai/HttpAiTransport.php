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

use GlpiPlugin\Finops\Compat\Http;

/**
 * Transport réel : client HTTP du cœur de GLPI (Compat\Http), avec son proxy et sa liste d'adresses
 * autorisées. Seulement des GET, sans suivre de redirection.
 */
final class HttpAiTransport implements AiTransport
{
    private const TIMEOUT = 30;

    public function get(string $url, array $headers): array
    {
        try {
            $answer = Http::get($url, $headers, self::TIMEOUT);
        } catch (\Throwable $e) {
            throw new AiException(
                $e->getMessage() === Http::ERROR_URL_NOT_ALLOWED
                    ? AiException::R_URL_NOT_ALLOWED
                    : AiException::R_NETWORK,
                $e::class
            );
        }

        return [$answer['status'], $answer['body']];
    }
}
