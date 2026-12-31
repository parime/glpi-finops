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

use GlpiPlugin\Finops\Virtual\Machines;

/**
 * Reconnaît une machine virtuelle parmi les ressources facturées (issue #261), par le format d'identifiant
 * que documente chaque fournisseur, et en tire son nom et son UUID. Fonctions pures. Un format inconnu
 * n'est jamais deviné.
 *
 * - AWS EC2 : « i- » suivi de 8 ou 17 chiffres hexadécimaux, seul ou en fin d'ARN
 *   (https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/resource-ids.html) ; les machines d'OUTSCALE
 *   ont la forme courte (https://docs.outscale.com/api.html, VmId).
 * - Azure : .../providers/Microsoft.Compute/virtualMachines/<nom>
 *   (https://learn.microsoft.com/en-us/azure/azure-resource-manager/management/resource-name-rules).
 * - Google Cloud : //compute.googleapis.com/projects/<p>/zones/<z>/instances/<id> ; l'export de
 *   facturation écrit aussi « instance »
 *   (https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-tables/detailed-usage).
 * - OVHcloud, Sangfor, Proxmox VE, Hyper-V et vSphere : libellé de service écrit par le plugin à la lecture.
 */
final class MachineIdentity
{
    private const PATTERNS = [
        '#(?:^|/)i-(?:[0-9a-f]{8}|[0-9a-f]{17})$#i',
        '#/providers/Microsoft\.Compute/virtualMachines/[^/]+$#i',
        '#^//compute\.googleapis\.com/.+/instances?/[^/]+$#i',
    ];

    /** Étiquettes qui portent le nom de la machine, dans l'ordre (« vm » : Sangfor SCP). */
    private const NAME_TAGS = ['name', 'hostname', 'vm', 'gcp:resource_name'];

    public const MAX_NAME = 255;

    public static function isMachine(string $provider, string $service, string $resource): bool
    {
        if ($resource === '') {
            return false;
        }
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $resource) === 1) {
                return true;
            }
        }

        return str_ends_with($service, ' virtual machine')
            || ($provider === 'ovhcloud' && preg_match('/^Public Cloud instance(?: |$)/', $service) === 1);
    }

    /**
     * Nom donné chez le fournisseur, sinon dernier segment de l'identifiant.
     *
     * @param array<string, string> $tags
     */
    public static function name(string $resource, array $tags): string
    {
        foreach (self::NAME_TAGS as $tag) {
            $value = TagPolicy::value($tags, $tag);
            if ($value !== '') {
                return mb_substr($value, 0, self::MAX_NAME);
            }
        }
        $keys = AssetMatcher::keys($resource);

        return mb_substr((string) end($keys), 0, self::MAX_NAME);
    }

    /** UUID de la machine si l'identifiant de la ressource en est un, vide sinon. */
    public static function uuid(string $resource): string
    {
        return Machines::uuid($resource);
    }
}
