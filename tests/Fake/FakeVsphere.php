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
 * Faux vCenter, bâti sur la documentation officielle de l'API vSphere Automation
 * (https://developer.broadcom.com/xapis/vsphere-automation-api/latest/) : session ouverte avec un compte,
 * jeton exigé ensuite, clusters, hôtes, machines filtrées par hôte et détail d'une machine.
 */
final class FakeVsphere implements VirtTransport
{
    public const HOST = 'vcenter.example.test';
    public const BASE = 'https://vcenter.example.test:443';
    public const USER = 'glpi@vsphere.example';
    public const UUID_WEB = '421f0c3e-7d42-4b7e-9c55-0d6f3a2b1c10';

    private const TOKEN = 'jeton-de-session-fictif';

    /** @var list<array{0: string, 1: string}> */
    public array $calls = [];

    /** @var array<string, int> Chemin => code HTTP imposé. */
    public array $failures = [];

    public int $sessions = 0;

    /** @var array<string, array{name: string, cluster: string, vms: list<string>}> */
    public array $hosts = [
        'host-10' => ['name' => 'esx-1.example.test', 'cluster' => 'domain-c8', 'vms' => ['vm-101', 'vm-102']],
        'host-11' => ['name' => 'esx-2.example.test', 'cluster' => '', 'vms' => ['vm-103']],
    ];

    /** @var array<string, array<string, mixed>> Réponses de GET /api/vcenter/vm/{vm}. */
    public array $vms = [
        'vm-101' => [
            'name' => 'web-vsphere-01', 'power_state' => 'POWERED_ON',
            'identity' => ['bios_uuid' => self::UUID_WEB, 'instance_uuid' => '501f0c3e-0000-4000-8000-000000000001'],
            'cpu' => ['count' => 4], 'memory' => ['size_mib' => 8192],
            'disks' => ['2000' => ['capacity' => 42949672960], '2001' => ['capacity' => 21474836480]],
        ],
        // Écriture du SDK publié (size_MiB) et un disque inaccessible, sans capacité.
        'vm-102' => [
            'name' => 'base-vsphere-01', 'power_state' => 'SUSPENDED',
            'identity' => ['bios_uuid' => '421f0c3e-7d42-4b7e-9c55-0d6f3a2b1c11'],
            'cpu' => ['count' => 2], 'memory' => ['size_MiB' => 4096],
            'disks' => ['2000' => ['capacity' => 10737418240], '2001' => ['label' => 'Hard disk 2']],
        ],
        'vm-103' => [
            'name' => 'eteinte-vsphere-01', 'power_state' => 'POWERED_OFF',
            'cpu' => ['count' => 1], 'memory' => ['size_mib' => 1024], 'disks' => [],
        ],
    ];

    /** Mot de passe fictif, composé à l'exécution. */
    public static function password(): string
    {
        return 'mot-' . 'fictif-vcenter';
    }

    public function request(string $method, string $url, array $headers): array
    {
        $this->calls[] = [$method, $url];
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (!str_starts_with($url, self::BASE . '/api/')) {
            return [404, ''];
        }
        if (isset($this->failures[$path])) {
            return [$this->failures[$path], '{"error_type":"ERROR","messages":[{"default_message":"panne fictive"}]}'];
        }
        if ($path === '/api/session') {
            return $this->session($method, $headers);
        }
        if ($this->sessions !== 1 || ($headers['vmware-api-session-id'] ?? '') !== self::TOKEN) {
            return [401, '{"error_type":"UNAUTHENTICATED","messages":[]}'];
        }
        if ($method !== 'GET') {
            return [405, ''];
        }

        return match (true) {
            $path === '/api/vcenter/cluster' => self::json([
                ['cluster' => 'domain-c8', 'name' => 'CL-A', 'drs_enabled' => true, 'ha_enabled' => true],
            ]),
            $path === '/api/vcenter/host' => self::json($this->hostRows((string) ($query['clusters'] ?? ''))),
            $path === '/api/vcenter/vm' => self::json($this->vmRows((string) ($query['hosts'] ?? ''))),
            isset($this->vms[basename($path)]) => self::json($this->vms[basename($path)]),
            default => [404, '{"error_type":"NOT_FOUND","messages":[]}'],
        };
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private function session(string $method, array $headers): array
    {
        if ($method === 'DELETE') {
            $this->sessions--;

            return [204, ''];
        }
        if (($headers['Authorization'] ?? '') !== 'Basic ' . base64_encode(self::USER . ':' . self::password())) {
            return [401, '{"error_type":"UNAUTHENTICATED","messages":[]}'];
        }
        $this->sessions++;

        return [201, (string) json_encode(self::TOKEN)];
    }

    /**
     * @return list<array<string, string>>
     */
    private function hostRows(string $cluster): array
    {
        $rows = [];
        foreach ($this->hosts as $id => $host) {
            if ($cluster === '' || $host['cluster'] === $cluster) {
                $rows[] = ['host' => $id, 'name' => $host['name'], 'connection_state' => 'CONNECTED'];
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function vmRows(string $host): array
    {
        $rows = [];
        foreach ($this->hosts[$host]['vms'] ?? [] as $id) {
            $rows[] = [
                'vm' => $id, 'name' => $this->vms[$id]['name'], 'power_state' => $this->vms[$id]['power_state'],
            ];
        }

        return $rows;
    }

    /**
     * @param array<mixed> $data
     * @return array{0: int, 1: string}
     */
    private static function json(array $data): array
    {
        return [200, (string) json_encode($data)];
    }
}
