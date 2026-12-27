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

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture Azure Cost Management en échec. Le motif (constantes R_*) donne le message traduit
 * affiché ; le détail technique ne contient jamais le secret, le jeton, le lien de téléchargement
 * ni le texte renvoyé par Microsoft (seulement le code d'erreur et le code HTTP).
 *
 * Codes d'erreur d'après la documentation officielle de Microsoft :
 * - jeton (Microsoft Entra ID, champ « error » de la réponse) :
 *   https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow#error-response
 *   et https://learn.microsoft.com/en-us/entra/identity-platform/reference-error-codes ;
 * - Cost Management (champ « error.code ») :
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/costs/cost-management-error-codes ;
 * - 429 et 503 de l'API Cost Details :
 *   https://learn.microsoft.com/en-us/rest/api/cost-management/generate-cost-details-report/create-operation
 */
final class AzureException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    /** Microsoft Entra ID refuse le principal de service (locataire, application ou secret). */
    public const R_AUTH = 'auth';
    /** Jeton accepté, mais le principal de service n'a pas le droit de lire les coûts. */
    public const R_DENIED = 'denied';
    /** Abonnement inconnu ou type d'abonnement non pris en charge par l'API Cost Details. */
    public const R_SCOPE = 'scope';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    /** Rapport en échec côté Azure (statut « Failed »). */
    public const R_FAILED = 'failed';
    /** Rapport plus gros que la taille permise. */
    public const R_TOO_LARGE = 'too_large';
    /** GLPI 11 : adresse refusée par GLPI_SERVERSIDE_URL_ALLOWLIST (Compat\Http). */
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_KEYS = 'keys';
    /** Plus d'appels que le nombre permis pour une lecture (la lecture s'arrête proprement). */
    public const R_TOO_MUCH = 'too_much';

    /** Codes d'erreur d'Entra ID (champ « error ») => motif. */
    public const TOKEN_ERRORS = [
        'invalid_client'          => self::R_AUTH,
        'unauthorized_client'     => self::R_AUTH,
        'invalid_request'         => self::R_AUTH,
        'invalid_grant'           => self::R_AUTH,
        'invalid_resource'        => self::R_AUTH,
        'invalid_scope'           => self::R_RESPONSE,
        'temporarily_unavailable' => self::R_SERVER,
    ];

    /** Codes d'erreur de Cost Management et d'Azure Resource Manager (champ « error.code ») => motif. */
    public const API_ERRORS = [
        'InvalidAuthenticationToken'       => self::R_AUTH,
        'InvalidAuthenticationTokenTenant' => self::R_AUTH,
        'ExpiredAuthenticationToken'       => self::R_AUTH,
        'AuthenticationFailed'             => self::R_AUTH,
        'AuthorizationFailed'              => self::R_DENIED,
        'RBACAccessDenied'                 => self::R_DENIED,
        'BillingAccessDenied'              => self::R_DENIED,
        'AccountCostDisabled'              => self::R_DENIED,
        'DepartmentCostDisabled'           => self::R_DENIED,
        'IndirectCostDisabled'             => self::R_DENIED,
        'Unauthorized'                     => self::R_DENIED,
        'SubscriptionNotFound'             => self::R_SCOPE,
        'NotFound'                         => self::R_SCOPE,
        'SubscriptionTypeNotSupported'     => self::R_SCOPE,
        'DisallowedOperation'              => self::R_SCOPE,
        'MissingSubscription'              => self::R_SCOPE,
        'TooManyRequests'                  => self::R_RATE,
        'ResourceRequestsThrottled'        => self::R_RATE,
        'ServiceUnavailable'               => self::R_SERVER,
        'GatewayTimeout'                   => self::R_SERVER,
        'ServerTimeout'                    => self::R_SERVER,
        'InvalidGatewayHost'               => self::R_SERVER,
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Motif d'une réponse d'erreur de l'API, d'après son code puis son code HTTP. */
    public static function fromApi(int $status, string $code): self
    {
        $reason = self::API_ERRORS[$code] ?? self::fromStatus($status);

        return new self($reason, 'HTTP ' . $status . ($code === '' ? '' : ' ' . $code));
    }

    /** Motif d'une réponse d'erreur d'Entra ID, d'après son code puis son code HTTP. */
    public static function fromToken(int $status, string $code): self
    {
        $reason = self::TOKEN_ERRORS[$code] ?? self::fromStatus($status);

        return new self($reason, 'token HTTP ' . $status . ($code === '' ? '' : ' ' . $code));
    }

    private static function fromStatus(int $status): string
    {
        return match (true) {
            $status === 401              => self::R_AUTH,
            $status === 403              => self::R_DENIED,
            $status === 404              => self::R_SCOPE,
            $status === 429              => self::R_RATE,
            $status >= 500               => self::R_SERVER,
            default                      => self::R_RESPONSE,
        };
    }

    /** Code d'erreur réduit aux caractères d'un nom (jamais de texte libre venu de Microsoft). */
    public static function code(mixed $value): string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_.]{1,100}$/', $value) === 1 ? $value : '';
    }

    /** Message traduit, sans donnée venue de Microsoft. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK     => __('Azure cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_AUTH        => __(
                'Microsoft Entra ID refused the service principal: check the tenant ID, the application '
                . '(client) ID and the client secret, and that the secret has not expired.',
                'finops'
            ),
            self::R_DENIED      => __(
                'The service principal may not read the costs of this subscription: give it the Cost '
                . 'Management Reader role on the subscription.',
                'finops'
            ),
            self::R_SCOPE       => __(
                'Azure does not know this subscription, or the Cost Details API does not cover it (only '
                . 'Enterprise Agreement and Microsoft Customer Agreement subscriptions): check the '
                . 'subscription ID, or import the export file.',
                'finops'
            ),
            self::R_RATE        => __('Azure limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_SERVER      => __('Azure Cost Management is unavailable: try again later.', 'finops'),
            self::R_FAILED      => __('Azure could not prepare the cost report: try again later.', 'finops'),
            self::R_TOO_LARGE   => __(
                'The Azure cost report is too large to be read here: use a scheduled export and import its '
                . 'file instead.',
                'finops'
            ),
            self::R_TOO_MUCH    => __(
                'More calls than allowed for one read: allow more calls, or read again later.',
                'finops'
            ),
            self::R_KEYS        => __('The identifiers of this Azure subscription are incomplete.', 'finops'),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default             => __('Azure sent an unexpected answer.', 'finops'),
        };
    }
}
