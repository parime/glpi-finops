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

use GlpiPlugin\Finops\Compat\Http;

/**
 * Lecture d'une plateforme de virtualisation en échec. Le motif (constantes R_*) donne le message traduit
 * affiché ; le détail technique ne contient jamais le secret ni le texte renvoyé par la plateforme.
 */
final class VirtException extends \RuntimeException
{
    public const R_NETWORK = 'network';
    public const R_TLS = 'tls';
    public const R_AUTH = 'auth';
    public const R_FORBIDDEN = 'forbidden';
    public const R_NOT_FOUND = 'not_found';
    public const R_SERVER = 'server';
    public const R_RESPONSE = 'response';
    public const R_URL_NOT_ALLOWED = 'url_not_allowed';
    public const R_TOO_MUCH = 'too_much';
    public const R_CONFIG = 'config';
    /** Aucune machine visible : presque toujours un droit de lecture manquant. */
    public const R_EMPTY = 'empty';

    /** Motifs qui ne concernent que la machine demandée : les autres machines se lisent quand même. */
    public const ONE_MACHINE = [self::R_FORBIDDEN, self::R_NOT_FOUND, self::R_SERVER, self::R_RESPONSE];

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }

    /** Erreur d'une réponse HTTP qui n'est pas un succès. */
    public static function fromStatus(int $status, string $path): self
    {
        return new self(match (true) {
            $status === 401 => self::R_AUTH,
            $status === 403 => self::R_FORBIDDEN,
            $status === 404 => self::R_NOT_FOUND,
            $status >= 500  => self::R_SERVER,
            default         => self::R_RESPONSE,
        }, 'HTTP ' . $status . ' ' . $path);
    }

    /** Message traduit, sans donnée venue de la plateforme. */
    public function label(): string
    {
        return match ($this->reason) {
            self::R_NETWORK   => __('The platform cannot be reached (address, network, proxy or firewall).', 'finops'),
            self::R_TLS       => __(
                'The certificate of the platform is not trusted: install its authority on the GLPI server, '
                . 'or allow self-signed certificates for this platform.',
                'finops'
            ),
            self::R_AUTH      => __('The platform refused the login: check the account or the token.', 'finops'),
            self::R_FORBIDDEN => __('The account or the token has no read right on the virtual machines.', 'finops'),
            self::R_NOT_FOUND => __(
                'This address does not answer like the API of this platform: check the address, the port and '
                . 'the version.',
                'finops'
            ),
            self::R_SERVER    => __('The platform is unavailable: try again later.', 'finops'),
            self::R_TOO_MUCH  => __('Too many virtual machines to read at once.', 'finops'),
            self::R_CONFIG    => __('The address or the login of this platform is incomplete.', 'finops'),
            self::R_EMPTY     => __(
                'No virtual machine is visible: give the account or the token its read-only role on all the machines.',
                'finops'
            ),
            self::R_URL_NOT_ALLOWED => Http::urlNotAllowedMessage(),
            default           => __('The platform sent an unexpected answer.', 'finops'),
        };
    }
}
