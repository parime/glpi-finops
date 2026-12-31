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

namespace GlpiPlugin\Finops\Carbon;

use GlpiPlugin\Finops\Import\FocusFormat;

/**
 * Noms de fournisseurs, de comptes et de régions ramenés à une même forme, pour lire l'empreinte à côté du coût
 * (issue #21). Un même fournisseur porte plusieurs noms selon le fichier de coûts : « aws », « Amazon Web
 * Services » dans un export FOCUS...
 */
final class Providers
{
    public const AWS = 'aws';
    public const AZURE = 'azure';
    public const GCP = 'gcp';

    private const ALIASES = [
        'amazon web services'       => self::AWS,
        'amazon web services inc'   => self::AWS,
        'amazon'                    => self::AWS,
        'microsoft'                 => self::AZURE,
        'microsoft azure'           => self::AZURE,
        'google'                    => self::GCP,
        'google cloud'              => self::GCP,
        'google cloud platform'     => self::GCP,
        'ovh'                       => 'ovhcloud',
        'ovh cloud'                 => 'ovhcloud',
    ];

    /**
     * Matériel de l'organisation, et part de clusters : jamais estimés par un facteur valable pour « tous les
     * fournisseurs ». Le plugin Carbon de GLPI calcule l'empreinte des ordinateurs et du réseau.
     */
    public const ON_PREMISES = ['proxmox', 'hyperv', 'vmware', 'sangfor', 'opencost'];

    public static function name(string $provider): string
    {
        $provider = FocusFormat::provider($provider);

        return self::ALIASES[$provider] ?? $provider;
    }

    /** Compte comparable : casse ignorée ; un abonnement Azure sans « /subscriptions/ ». */
    public static function account(string $account): string
    {
        $account = strtolower(trim($account));

        return str_starts_with($account, '/subscriptions/') ? substr($account, 15) : $account;
    }

    /** Région affichée : « West Europe » et « westeurope » sont la même région d'Azure. */
    public static function region(string $provider, string $region): string
    {
        return $provider === self::AZURE ? strtolower(str_replace(' ', '', $region)) : $region;
    }
}
