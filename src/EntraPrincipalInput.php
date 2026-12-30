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

namespace GlpiPlugin\Finops;

use GLPIKey;
use GlpiPlugin\Finops\Azure\EntraClient;

/**
 * Saisie d'une application de Microsoft Entra ID (locataire, application, secret client), commune aux
 * abonnements Azure et aux locataires Microsoft 365. Le secret est chiffré par GLPI ; un champ laissé
 * vide à la modification garde la valeur enregistrée. La classe qui l'utilise définit refuse().
 */
trait EntraPrincipalInput
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, array{0: string, 1: string}> $extra Autres identifiants : champ => [motif, message].
     * @return array<string, string>|false
     */
    private function validatePrincipal(array $input, bool $creation, array $extra = []): array|false
    {
        $identifiers = [
            'tenant_id' => [
                EntraClient::TENANT_PATTERN,
                __('The tenant ID is a GUID or a domain name, for example contoso.onmicrosoft.com.', 'finops'),
            ],
            'client_id' => [
                EntraClient::GUID_PATTERN,
                __(
                    'The application (client) ID is a GUID, for example 00000000-0000-0000-0000-000000000000.',
                    'finops'
                ),
            ],
        ] + $extra;
        $clean = [];
        foreach ($identifiers as $field => [$pattern, $message]) {
            if (!$creation && !isset($input[$field])) {
                continue;
            }
            $value = strtolower(trim((string) ($input[$field] ?? '')));
            if (preg_match($pattern, $value) !== 1) {
                return $this->refuse($message);
            }
            $clean[$field] = $value;
        }
        $secret = trim((string) ($input['client_secret'] ?? ''));
        if ($secret === '') {
            return $creation ? $this->refuse(__('The client secret is required.', 'finops')) : $clean;
        }
        if (preg_match(EntraClient::SECRET_PATTERN, $secret) !== 1) {
            return $this->refuse(__('A client secret has at least 8 characters, without spaces.', 'finops'));
        }

        return $clean + ['client_secret' => (new GLPIKey())->encrypt($secret)];
    }
}
