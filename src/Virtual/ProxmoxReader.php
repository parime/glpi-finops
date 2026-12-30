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

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Machines virtuelles (QEMU) et conteneurs LXC d'un cluster ou d'un nœud Proxmox VE, par son API REST en
 * lecture seule : uniquement des GET, avec un jeton d'API.
 *
 * Documentation officielle :
 * - chemins, champs et droits : https://pve.proxmox.com/pve-docs/api-viewer/
 *   (GET /cluster/resources, GET /nodes, GET /nodes/{node}/{qemu|lxc}/{vmid}/config) ;
 * - réponses JSON sous la clé « data » : https://pve.proxmox.com/wiki/Proxmox_VE_API ;
 * - jeton « PVEAPIToken=USER@REALM!TOKENID=UUID » et rôle PVEAuditor (lecture seule ; VM.Audit sur /vms suffit) :
 *   https://pve.proxmox.com/pve-docs/chapter-pveum.html ;
 * - disques et smbios1 : https://pve.proxmox.com/pve-docs/qm.conf.5.html ; rootfs et mp[n] :
 *   https://pve.proxmox.com/pve-docs/pct.conf.5.html.
 *
 * maxdisk de /cluster/resources n'est que la taille du disque racine : la somme des disques vient de la
 * configuration de chaque machine. Un disque sans taille (disque physique de l'hôte) est compté à part.
 *
 * @phpstan-import-type Vm from Machines
 */
final class ProxmoxReader implements VirtReader
{
    /** « utilisateur@domaine!jeton », format documenté de l'identifiant complet d'un jeton. */
    public const TOKEN_ID = '/^[^\s:\/!=]+@[A-Za-z][A-Za-z0-9.\-_]+![A-Za-z][A-Za-z0-9.\-_]+$/D';

    /** Volumes d'une VM ou d'un conteneur ; efidisk0 et tpmstate0 (quelques Mo) et unused[n] ne comptent pas. */
    private const DISKS = '/^(?:(?:ide|sata|scsi|virtio)\d+|rootfs|mp\d+)$/D';
    private const UNITS = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776];

    public function __construct(
        private readonly VirtTransport $transport,
        private readonly string $baseUrl,
        #[\SensitiveParameter]
        private readonly string $tokenId,
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
        if ($baseUrl === '' || $tokenId === '' || $secret === '') {
            throw new VirtException(VirtException::R_CONFIG);
        }
    }

    public function count(): int
    {
        return count($this->guests());
    }

    public function machines(): array
    {
        $online = [];
        foreach ($this->get('/nodes') as $node) {
            if (is_array($node) && ($node['status'] ?? '') === 'online') {
                $online[self::text($node['node'] ?? '')] = true;
            }
        }
        $vms = [];
        foreach ($this->guests() as $guest) {
            $vms[] = $this->machine($guest, isset($online[self::text($guest['node'] ?? '')]));
        }

        return $vms;
    }

    /**
     * VM et conteneurs que le jeton peut lire, sans les modèles (template).
     *
     * @return list<array<mixed>>
     */
    private function guests(): array
    {
        $guests = array_values(array_filter(
            $this->get('/cluster/resources?type=vm'),
            static fn (mixed $row): bool => is_array($row)
                && in_array($row['type'] ?? '', ['qemu', 'lxc'], true)
                && (int) ($row['vmid'] ?? 0) > 0
                && empty($row['template'])
        ));
        if ($guests === []) {
            throw new VirtException(VirtException::R_EMPTY);
        }
        if (count($guests) > Machines::MAX_VMS) {
            throw new VirtException(VirtException::R_TOO_MUCH);
        }

        return $guests;
    }

    /**
     * @param array<mixed> $guest
     * @param bool $online Nœud en ligne : la configuration d'une machine se lit sur son nœud.
     * @return Vm
     */
    private function machine(array $guest, bool $online): array
    {
        $ref = $guest['type'] . '/' . (int) $guest['vmid'];
        $host = self::text($guest['node'] ?? '');
        $config = null;
        if ($online) {
            try {
                $config = $this->get('/nodes/' . rawurlencode($host) . '/' . $ref . '/config?current=1');
            } catch (VirtException $e) {
                if (!in_array($e->reason, VirtException::ONE_MACHINE, true)) {
                    throw $e;
                }
            }
        }
        $vcpu = (int) round(self::number($guest['maxcpu'] ?? 0));
        $memory = (int) round(self::number($guest['maxmem'] ?? 0) / 1048576);
        [$disk, $unknown] = self::disks($config ?? []);
        $smbios = self::options(self::text($config['smbios1'] ?? ''));

        return [
            'ref'           => $ref,
            'uuid'          => Machines::uuid($smbios['uuid'] ?? ''),
            'name'          => self::text($guest['name'] ?? '') ?: $ref,
            'type'          => $guest['type'] === 'lxc' ? Machines::TYPE_LXC : Machines::TYPE_VM,
            'power'         => match ($guest['status'] ?? '') {
                'running' => 'on',
                'stopped' => 'off',
                default   => 'unknown',
            },
            'host'          => $host,
            'cluster'       => '',
            'vcpu'          => $vcpu,
            'memory_mb'     => $memory,
            'disk_mb'       => $disk,
            'unknown_disks' => $unknown,
            'readable'      => $config !== null && $vcpu > 0 && $memory > 0,
        ];
    }

    /**
     * Taille totale des volumes en Mo, et nombre de disques sans taille connue. Les lecteurs de CD et les
     * dossiers de l'hôte montés dans un conteneur ne sont pas des disques alloués.
     *
     * @param array<mixed> $config
     * @return array{0: int, 1: int}
     */
    public static function disks(array $config): array
    {
        $bytes = 0.0;
        $unknown = 0;
        foreach ($config as $key => $value) {
            if (preg_match(self::DISKS, (string) $key) !== 1 || !is_string($value)) {
                continue;
            }
            $options = self::options($value);
            $volume = $options['file'] ?? $options['volume'] ?? $options[''] ?? '';
            $mounted = preg_match('/^(?:rootfs|mp)/', (string) $key) === 1 && str_starts_with($volume, '/');
            if (($options['media'] ?? '') === 'cdrom' || $volume === 'none' || $mounted) {
                continue;
            }
            if (preg_match('/^(\d+(?:\.\d+)?)([KMGT]?)$/D', $options['size'] ?? '', $m) === 1) {
                $bytes += (float) $m[1] * self::UNITS[$m[2]];
            } else {
                $unknown++;
            }
        }

        return [(int) round($bytes / 1048576), $unknown];
    }

    /**
     * « volume,clé=valeur,... » ; la valeur sans clé est rangée sous ''.
     *
     * @return array<string, string>
     */
    private static function options(string $value): array
    {
        $options = [];
        foreach (explode(',', $value) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2) {
                $options[$pair[0]] = $pair[1];
            } else {
                $options[''] ??= $pair[0];
            }
        }

        return $options;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? CsvCostParser::clean((string) $value) : '';
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) && $value > 0 ? min((float) $value, 1.0e18) : 0.0;
    }

    /**
     * @return array<mixed> Contenu de « data ».
     */
    private function get(string $path): array
    {
        [$status, $body] = $this->transport->request('GET', $this->baseUrl . '/api2/json' . $path, [
            'Accept'        => 'application/json',
            'Authorization' => 'PVEAPIToken=' . $this->tokenId . '=' . $this->secret,
        ]);
        if ($status !== 200) {
            throw VirtException::fromStatus($status, $path);
        }
        $answer = json_decode($body, true);
        if (!is_array($answer) || !is_array($answer['data'] ?? null)) {
            throw new VirtException(VirtException::R_RESPONSE, $path);
        }

        return $answer['data'];
    }
}
