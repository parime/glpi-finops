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
 * Machines virtuelles d'un vCenter Server (7.0 ou plus) par l'API vSphere Automation, en lecture seule : des
 * GET, plus l'ouverture et la fermeture de la session.
 *
 * Documentation officielle (https://developer.broadcom.com/xapis/vsphere-automation-api/latest/) :
 * - POST et DELETE /api/session : jeton rendu en chaîne JSON, puis en-tête vmware-api-session-id ;
 * - GET /api/vcenter/cluster (1000 au plus), /api/vcenter/host (2500 au plus, filtre « clusters ») ;
 * - GET /api/vcenter/vm (4000 au plus, filtre « hosts ») : lu hôte par hôte, ce qui donne aussi l'hôte ;
 * - GET /api/vcenter/vm/{vm} (droit System.Read) : cpu.count, memory, disks[].capacity, identity.bios_uuid.
 *
 * La mémoire est écrite memory.size_mib dans la documentation en ligne et memory.size_MiB dans le SDK publié
 * par Broadcom : les deux sont acceptées. L'API ne documente aucun champ qui distingue un modèle : c'est dit
 * à l'écran, et la commande PowerCLI proposée les écarte (VirtualMachineConfigInfo.template).
 *
 * @phpstan-import-type Vm from Machines
 */
final class VsphereReader implements VirtReader
{
    public function __construct(
        private readonly VirtTransport $transport,
        private readonly string $baseUrl,
        #[\SensitiveParameter]
        private readonly string $user,
        #[\SensitiveParameter]
        private readonly string $password,
    ) {
        if ($baseUrl === '' || $user === '' || $password === '') {
            throw new VirtException(VirtException::R_CONFIG);
        }
    }

    public function count(): int
    {
        return $this->session(fn (array $headers): int => count($this->guests($headers)));
    }

    public function machines(): array
    {
        return $this->session(fn (array $headers): array => array_map(
            fn (array $guest): array => $this->machine($guest, $headers),
            $this->guests($headers)
        ));
    }

    /**
     * Ouvre une session, lit, puis ferme toujours la session.
     *
     * @template T
     * @param callable(array<string, string>): T $read
     * @return T
     */
    private function session(callable $read): mixed
    {
        $path = '/api/session';
        [$status, $body] = $this->transport->request('POST', $this->baseUrl . $path, [
            'Accept'        => 'application/json',
            'Authorization' => 'Basic ' . base64_encode($this->user . ':' . $this->password),
        ]);
        if ($status !== 200 && $status !== 201) {
            throw VirtException::fromStatus($status, $path);
        }
        $token = json_decode($body, true);
        if (!is_string($token) || preg_match('/^[\x21-\x7E]{1,4096}$/D', $token) !== 1) {
            throw new VirtException(VirtException::R_RESPONSE, $path);
        }
        $headers = ['Accept' => 'application/json', 'vmware-api-session-id' => $token];
        try {
            return $read($headers);
        } finally {
            try {
                $this->transport->request('DELETE', $this->baseUrl . $path, $headers);
            } catch (VirtException) {
                // Session non fermée : vCenter la ferme lui-même après un temps d'inactivité.
            }
        }
    }

    /**
     * Machines visibles, avec le nom de leur hôte et de leur cluster.
     *
     * @param array<string, string> $headers
     * @return list<array{id: string, row: array<mixed>, host: string, cluster: string}>
     */
    private function guests(array $headers): array
    {
        $clusters = [];
        foreach ($this->rows('/api/vcenter/cluster', 'cluster', $headers) as $id => $cluster) {
            $path = '/api/vcenter/host?clusters=' . rawurlencode((string) $id);
            foreach (array_keys($this->rows($path, 'host', $headers)) as $host) {
                $clusters[$host] = self::text($cluster['name'] ?? '');
            }
        }
        $guests = [];
        foreach ($this->rows('/api/vcenter/host', 'host', $headers) as $id => $host) {
            $path = '/api/vcenter/vm?hosts=' . rawurlencode((string) $id);
            foreach ($this->rows($path, 'vm', $headers) as $vm => $row) {
                // Machine déplacée pendant la lecture : vue une seule fois.
                $guests[$vm] ??= [
                    'id' => (string) $vm, 'row' => $row, 'host' => self::text($host['name'] ?? ''),
                    'cluster' => $clusters[$id] ?? '',
                ];
                if (count($guests) > Machines::MAX_VMS) {
                    throw new VirtException(VirtException::R_TOO_MUCH);
                }
            }
        }
        if ($guests === []) {
            throw new VirtException(VirtException::R_EMPTY);
        }

        return array_values($guests);
    }

    /**
     * @param array{id: string, row: array<mixed>, host: string, cluster: string} $guest
     * @param array<string, string> $headers
     * @return Vm
     */
    private function machine(array $guest, array $headers): array
    {
        $detail = null;
        try {
            $detail = $this->get('/api/vcenter/vm/' . rawurlencode($guest['id']), $headers);
        } catch (VirtException $e) {
            if (!in_array($e->reason, VirtException::ONE_MACHINE, true)) {
                throw $e;
            }
        }
        $vcpu = self::integer(self::path($detail, 'cpu', 'count'));
        $memory = self::integer(self::path($detail, 'memory', 'size_mib') ?? self::path($detail, 'memory', 'size_MiB'));
        [$disk, $unknown] = self::disks($detail['disks'] ?? []);

        return [
            'ref'           => $guest['id'],
            'uuid'          => Machines::uuid(self::text(self::path($detail, 'identity', 'bios_uuid'))),
            'name'          => self::text($guest['row']['name'] ?? '') ?: $guest['id'],
            'type'          => Machines::TYPE_VM,
            'power'         => match ($detail['power_state'] ?? $guest['row']['power_state'] ?? '') {
                'POWERED_ON'               => 'on',
                'POWERED_OFF', 'SUSPENDED' => 'off',
                default                    => 'unknown',
            },
            'host'          => $guest['host'],
            'cluster'       => $guest['cluster'],
            'vcpu'          => $vcpu,
            'memory_mb'     => $memory,
            'disk_mb'       => $disk,
            'unknown_disks' => $unknown,
            'readable'      => $detail !== null && $vcpu > 0 && $memory > 0,
        ];
    }

    /**
     * Capacité des disques en Mo, et nombre de disques dont vCenter ne donne pas la capacité (disque
     * inaccessible, d'après la documentation du champ capacity).
     *
     * @return array{0: int, 1: int}
     */
    private static function disks(mixed $disks): array
    {
        $bytes = 0.0;
        $unknown = 0;
        foreach (is_array($disks) ? $disks : [] as $disk) {
            $capacity = is_array($disk) ? self::integer($disk['capacity'] ?? 0) : 0;
            $bytes += $capacity;
            $unknown += $capacity === 0 ? 1 : 0;
        }

        return [(int) round($bytes / 1048576), $unknown];
    }

    /**
     * @param array<mixed>|null $detail
     */
    private static function path(?array $detail, string $group, string $field): mixed
    {
        return is_array($detail[$group] ?? null) ? ($detail[$group][$field] ?? null) : null;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) && $value > 0 && $value < 1.0e18 ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? CsvCostParser::clean((string) $value) : '';
    }

    /**
     * Liste d'objets, rangée par identifiant.
     *
     * @param array<string, string> $headers
     * @return array<int|string, array<mixed>>
     */
    private function rows(string $path, string $key, array $headers): array
    {
        $rows = [];
        foreach ($this->get($path, $headers) as $row) {
            $id = is_array($row) ? self::text($row[$key] ?? '') : '';
            if ($id !== '' && strlen($id) <= 128) {
                $rows[$id] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, string> $headers
     * @return array<mixed>
     */
    private function get(string $path, array $headers): array
    {
        [$status, $body] = $this->transport->request('GET', $this->baseUrl . $path, $headers);
        if ($status !== 200) {
            throw VirtException::fromStatus($status, $path);
        }
        $answer = json_decode($body, true);
        if (!is_array($answer)) {
            throw new VirtException(VirtException::R_RESPONSE, $path);
        }

        return $answer;
    }
}
