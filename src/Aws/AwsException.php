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

namespace GlpiPlugin\Finops\Aws;

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture AWS Cost Explorer en échec. Le motif (constantes R_*) donne le message traduit affiché ;
 * le détail technique ne contient jamais les clés ni le texte renvoyé par AWS (seulement le type
 * d'erreur et le code HTTP).
 *
 * Types d'erreur d'après la documentation officielle d'AWS :
 * - erreurs communes : https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/CommonErrors.html
 * - erreurs de GetCostAndUsage :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_GetCostAndUsage.html#API_GetCostAndUsage_Errors
 * - le type se lit dans le champ « __type » du corps (protocole awsJson1_1), réduit au nom de
 *   l'erreur : https://smithy.io/2.0/aws/protocols/aws-json-1_1-protocol.html
 * Le motif suit d'abord le type, puis seulement le code HTTP : une clé inconnue revient en réalité
 * avec le code 400 (et non 403 comme dans la liste des erreurs communes), type
 * UnrecognizedClientException.
 */
final class AwsException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    /** Clé d'accès inconnue, signature refusée ou expirée. */
    public const R_AUTH = 'auth';
    /** Clé reconnue, mais sans le droit ce:GetCostAndUsage. */
    public const R_DENIED = 'denied';
    /** Cost Explorer sans données pour ce compte (pas encore activé). */
    public const R_UNAVAILABLE = 'unavailable';
    public const R_RATE = 'rate';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    /** GLPI 11 : adresse refusée par GLPI_SERVERSIDE_URL_ALLOWLIST (Compat\Http). */
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    /** Plus de pages que le nombre d'appels permis pour une lecture. */
    public const R_TOO_MUCH = 'too_much';
    public const R_KEYS = 'keys';
    /**
     * Cost Optimization Hub (issue #132) : clé reconnue, mais sans le droit
     * cost-optimization-hub:ListRecommendations, ou service pas encore activé (opt-in).
     */
    public const R_COH_DENIED = 'coh_denied';

    /** Types d'erreur AWS => motif ; les autres sont lus d'après le code HTTP. */
    public const TYPES = [
        'UnrecognizedClientException'  => self::R_AUTH,
        'IncompleteSignature'          => self::R_AUTH,
        'ExpiredTokenException'        => self::R_AUTH,
        'NotAuthorized'                => self::R_AUTH,
        'AccessDeniedException'        => self::R_DENIED,
        'OptInRequired'                => self::R_UNAVAILABLE,
        'DataUnavailableException'     => self::R_UNAVAILABLE,
        'LimitExceededException'       => self::R_RATE,
        'ThrottlingException'          => self::R_RATE,
        'ServiceUnavailable'           => self::R_SERVER,
        'InternalFailure'              => self::R_SERVER,
    ];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /**
     * Motif d'une réponse en erreur, d'après son type AWS puis son code HTTP.
     */
    public static function fromResponse(int $status, string $type): self
    {
        $reason = self::TYPES[$type] ?? match (true) {
            $status === 401, $status === 403 => self::R_AUTH,
            $status === 429                  => self::R_RATE,
            $status >= 500                   => self::R_SERVER,
            default                          => self::R_RESPONSE,
        };

        return new self($reason, 'HTTP ' . $status . ($type === '' ? '' : ' ' . $type));
    }

    /**
     * Nom de l'erreur d'un champ « __type » : texte avant le premier « : », puis après le premier
     * « # » (règle du protocole awsJson1_1). Seuls les caractères d'un nom sont gardés.
     */
    public static function errorType(string $value): string
    {
        $value = explode(':', $value, 2)[0];
        $hash = strpos($value, '#');
        if ($hash !== false) {
            $value = substr($value, $hash + 1);
        }

        return preg_match('/^[A-Za-z0-9_.]{1,100}$/', $value) === 1 ? $value : '';
    }

    /** Message traduit, sans donnée venue d'AWS. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK     => __('AWS cannot be reached (network, proxy or firewall).', 'finops'),
            self::R_AUTH        => __(
                'AWS refused the access key: check the access key ID and the secret access key, and that '
                . 'the key is active.',
                'finops'
            ),
            self::R_DENIED      => __(
                'AWS recognised the access key, but its IAM user may not read the costs: allow the '
                . 'ce:GetCostAndUsage action.',
                'finops'
            ),
            self::R_UNAVAILABLE => __(
                'Cost Explorer has no data for this AWS account yet: check that Cost Explorer is enabled in '
                . 'the AWS Billing and Cost Management console.',
                'finops'
            ),
            self::R_RATE        => __('AWS limits the number of calls: try again in a few minutes.', 'finops'),
            self::R_SERVER      => __('AWS Cost Explorer is unavailable: try again later.', 'finops'),
            self::R_TOO_MUCH    => __(
                'More pages than the number of calls allowed for one read: reduce the number of months or '
                . 'allow more calls.',
                'finops'
            ),
            self::R_KEYS        => __('The access key of this AWS account is incomplete.', 'finops'),
            self::R_COH_DENIED  => __(
                'AWS refused to give the savings recommendations: enable Cost Optimization Hub in the AWS '
                . 'Billing and Cost Management console, and allow the cost-optimization-hub:ListRecommendations '
                . 'action to the IAM user of the key.',
                'finops'
            ),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default             => __('AWS sent an unexpected answer.', 'finops'),
        };
    }
}
