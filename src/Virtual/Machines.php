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
 * Machines d'une plateforme de virtualisation (issue #10) au format commun, et leurs lignes de coût : une
 * par machine et par jour lu. Fonctions pures : aucune base, aucun réseau.
 *
 * - ref : identifiant propre à la plateforme (« qemu/100 »), stable même si la machine est renommée ;
 * - uuid : UUID du BIOS, celui que l'agent GLPI remonte ; vide s'il n'existe pas (conteneur LXC) ;
 * - power : on, off ou unknown ;
 * - unknown_disks : disques dont la plateforme ne donne pas la taille, absents de disk_mb ;
 * - readable : faux si les allocations n'ont pas pu être lues (aucun coût ce jour-là).
 *
 * @phpstan-type Vm array{ref: string, uuid: string, name: string, type: string, power: string, host: string,
 *     cluster: string, vcpu: int, memory_mb: int, disk_mb: int, unknown_disks: int, readable: bool}
 * @phpstan-type PricedVm array{ref: string, uuid: string, name: string, type: string, power: string,
 *     host: string, cluster: string, vcpu: int, memory_mb: int, disk_mb: int, unknown_disks: int,
 *     readable: bool, resource: string, monthly: float|null}
 */
final class Machines
{
    public const TYPE_VM = 'vm';
    public const TYPE_LXC = 'lxc';

    public const MAX_VMS = 20000;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** UUID en minuscules, ou vide s'il n'est pas lisible ou s'il est nul. */
    public static function uuid(string $value): string
    {
        $value = strtolower(trim($value, " \t{}"));

        return preg_match(self::UUID, $value) === 1 && trim($value, '0-') !== '' ? $value : '';
    }

    /**
     * Ajoute à chaque machine l'identifiant de sa ressource : son UUID, sinon « plateforme/ref/nom ». Un UUID
     * porté par deux machines (copie, restauration) ne sert à aucune. Le nom fait partie de l'identifiant
     * de secours : un numéro réutilisé pour une autre machine ne reprend pas l'actif de l'ancienne.
     *
     * @param list<Vm> $vms
     * @param callable(Vm): PriceGrid $grid Prix applicables à une machine.
     * @return list<PricedVm>
     */
    public static function price(array $vms, int $platformId, callable $grid): array
    {
        $uuids = array_count_values(array_filter(array_column($vms, 'uuid')));
        $priced = [];
        foreach ($vms as $vm) {
            if (($uuids[$vm['uuid']] ?? 0) !== 1) {
                $vm['uuid'] = '';
            }
            $priced[] = $vm + [
                'resource' => $vm['uuid'] !== ''
                    ? $vm['uuid']
                    : CsvCostParser::clean($platformId . '/' . $vm['ref'] . '/' . $vm['name']),
                'monthly'  => $vm['readable'] ? $grid($vm)->monthlyCost($vm) : null,
            ];
        }

        return $priced;
    }

    /**
     * Lignes de coût du jour, au format commun de l'import. Une machine sans coût calculable (prix absent,
     * allocations non lues) n'a pas de ligne. La clé (plateforme, machine, jour) rend la lecture rejouable.
     *
     * @param list<PricedVm> $vms
     * @return list<array<string, string>>
     */
    public static function costRows(
        array $vms,
        string $provider,
        string $service,
        string $account,
        int $platformId,
        string $currency,
        string $day
    ): array {
        $rows = [];
        foreach ($vms as $vm) {
            if ($vm['monthly'] === null) {
                continue;
            }
            $tags = array_filter([
                'name'          => $vm['name'],
                'type'          => $vm['type'],
                'node'          => $vm['host'],
                'cluster'       => $vm['cluster'],
                'power'         => $vm['power'],
                'vcpu'          => (string) $vm['vcpu'],
                'memory_gb'     => (string) round($vm['memory_mb'] / 1024, 2),
                'disk_gb'       => (string) round($vm['disk_mb'] / 1024, 2),
                'unknown_disks' => $vm['unknown_disks'] > 0 ? (string) $vm['unknown_disks'] : '',
            ], static fn (string $value): bool => $value !== '');
            $rows[] = [
                'usage_date'  => $day,
                'usage_month' => substr($day, 0, 7),
                'provider'    => $provider,
                'account'     => CsvCostParser::clean($account),
                'service'     => $service . ($vm['type'] === self::TYPE_LXC ? ' container (LXC)' : ' virtual machine'),
                'resource'    => $vm['resource'],
                'cost'        => number_format(PriceGrid::dailyCost($vm['monthly'], $day), 6, '.', ''),
                'currency'    => $currency,
                'tags'        => CsvCostParser::parseTags((string) json_encode($tags)),
                'source_key'  => hash('sha256', $provider . '|' . $platformId . '|' . $vm['ref'] . '|' . $day),
            ];
        }

        return $rows;
    }

    /**
     * Jours du mois sans lecture, entre le premier jour lu de la plateforme et le dernier jour attendu.
     *
     * @param list<string> $read Jours lus (AAAA-MM-JJ).
     * @return list<string>
     */
    public static function missingDays(array $read, string $month, string $firstRead, string $today): array
    {
        $first = max($month . '-01', $firstRead);
        $last = min((new \DateTimeImmutable($month . '-01'))->format('Y-m-t'), $today);
        $missing = [];
        for ($day = $first; $day <= $last; $day = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')) {
            if (!in_array($day, $read, true)) {
                $missing[] = $day;
            }
        }

        return $missing;
    }
}
