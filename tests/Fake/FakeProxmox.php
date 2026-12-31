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

namespace GlpiPlugin\Finops\Tests\Fake;

use GlpiPlugin\Finops\Virtual\VirtTransport;

/**
 * Faux Proxmox VE, bâti sur la documentation officielle (https://pve.proxmox.com/pve-docs/api-viewer/) :
 * GET /cluster/resources, /nodes et /nodes/{node}/{qemu|lxc}/{vmid}/config, réponses sous « data », jeton
 * exigé. Machines fictives : une VM en marche, une arrêtée, un conteneur LXC, un modèle.
 */
final class FakeProxmox implements VirtTransport
{
    public const HOST = 'pve.example.test';
    public const BASE = 'https://pve.example.test:8006';
    public const TOKEN = 'glpi@pve!finops';
    public const UUID_WEB = '5a1f0c3e-7d42-4b7e-9c55-0d6f3a2b1c10';
    public const UUID_OLD = '9b2e4d6f-1a35-4c8d-8e77-3f5a6b7c8d20';

    /** @var list<array{0: string, 1: string}> */
    public array $calls = [];

    /** @var array<string, int> Chemin (sans /api2/json) => code HTTP imposé. */
    public array $failures = [];

    /** @var array<string, string> Nœud => état. */
    public array $nodes = ['pve-a' => 'online', 'pve-b' => 'online'];

    /** @var list<array<string, mixed>> */
    public array $guests = [
        ['id' => 'qemu/100', 'type' => 'qemu', 'vmid' => 100, 'name' => 'web-fictif-01', 'node' => 'pve-a',
            'status' => 'running', 'template' => 0, 'maxcpu' => 4, 'maxmem' => 8589934592, 'maxdisk' => 34359738368],
        ['id' => 'qemu/101', 'type' => 'qemu', 'vmid' => 101, 'name' => 'ancien-fictif-01', 'node' => 'pve-b',
            'status' => 'stopped', 'template' => 0, 'maxcpu' => 2, 'maxmem' => 4294967296, 'maxdisk' => 21474836480],
        ['id' => 'lxc/200', 'type' => 'lxc', 'vmid' => 200, 'name' => 'dns-fictif-01', 'node' => 'pve-b',
            'status' => 'running', 'template' => 0, 'maxcpu' => 1, 'maxmem' => 536870912, 'maxdisk' => 8589934592],
        ['id' => 'qemu/900', 'type' => 'qemu', 'vmid' => 900, 'name' => 'modele-fictif', 'node' => 'pve-a',
            'status' => 'stopped', 'template' => 1, 'maxcpu' => 2, 'maxmem' => 2147483648, 'maxdisk' => 10737418240],
    ];

    /** @var array<string, array<string, mixed>> */
    public array $configs = [
        'qemu/100' => [
            'name'    => 'web-fictif-01',
            'memory'  => '8192',
            'smbios1' => 'uuid=' . self::UUID_WEB,
            'scsi0'   => 'local-lvm:vm-100-disk-0,iothread=1,size=32G',
            'scsi1'   => 'local-lvm:vm-100-disk-1,size=68G',
            'ide2'    => 'local:iso/debian.iso,media=cdrom,size=600M',
            'unused0' => 'local-lvm:vm-100-disk-9',
            'efidisk0' => 'local-lvm:vm-100-disk-2,efitype=4m,size=4M',
        ],
        'qemu/101' => [
            'smbios1' => 'uuid=' . self::UUID_OLD,
            'virtio0' => 'local-lvm:vm-101-disk-0,size=20G',
        ],
        'lxc/200' => [
            'rootfs' => 'local-lvm:vm-200-disk-0,size=8G',
            'mp0'    => 'local-lvm:vm-200-disk-1,mp=/srv,size=2G',
            'mp1'    => '/srv/partage,mp=/mnt/partage',
        ],
    ];

    /** Secret fictif, composé à l'exécution. */
    public static function secret(): string
    {
        return 'cle-' . 'fictive-pve';
    }

    public function request(string $method, string $url, array $headers): array
    {
        $this->calls[] = [$method, $url];
        $prefix = self::BASE . '/api2/json';
        if (!str_starts_with($url, $prefix)) {
            return [404, ''];
        }
        if ($method !== 'GET') {
            return [501, '{"data":null}'];
        }
        if (($headers['Authorization'] ?? '') !== 'PVEAPIToken=' . self::TOKEN . '=' . self::secret()) {
            return [401, '{"data":null}'];
        }
        $path = (string) parse_url(substr($url, strlen($prefix)), PHP_URL_PATH);
        if (isset($this->failures[$path])) {
            return [$this->failures[$path], '{"data":null,"message":"<b>panne fictive</b>"}'];
        }
        if ($path === '/cluster/resources' && str_ends_with($url, '?type=vm')) {
            return self::data($this->guests);
        }
        if ($path === '/nodes') {
            return self::data(array_map(
                static fn (string $node, string $status): array => ['node' => $node, 'status' => $status],
                array_keys($this->nodes),
                $this->nodes
            ));
        }
        if (preg_match('#^/nodes/([^/]+)/((?:qemu|lxc)/\d+)/config$#', $path, $m) === 1) {
            foreach ($this->guests as $guest) {
                if ($guest['id'] === $m[2] && $guest['node'] === $m[1] && isset($this->configs[$m[2]])) {
                    return self::data($this->configs[$m[2]]);
                }
            }

            return [500, '{"data":null}'];
        }

        return [501, '{"data":null}'];
    }

    /**
     * @param array<mixed> $data
     * @return array{0: int, 1: string}
     */
    private static function data(array $data): array
    {
        return [200, (string) json_encode(['data' => $data])];
    }
}
