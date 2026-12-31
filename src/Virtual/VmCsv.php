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

use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Inventaire de machines virtuelles déposé en CSV (issue #10), produit par la commande PowerShell donnée à
 * l'écran d'import : une ligne par machine, un seul jour par fichier. Rien n'est écrit ici.
 *
 * - collected_on : jour où la commande a été lancée ; le coût est celui de ce jour ;
 * - vm_id : identifiant stable de la machine sur sa plateforme ; uuid : UUID du BIOS ;
 * - unread_disks : disques dont la commande n'a pas pu lire la taille, absents de disk_mb.
 *
 * Une ligne sans allocation lisible reste dans l'inventaire, signalée et sans coût.
 *
 * @phpstan-import-type Vm from Machines
 */
final class VmCsv
{
    public const COLUMNS = [
        'collected_on', 'host', 'cluster', 'vm_id', 'uuid', 'name', 'state', 'vcpu', 'memory_mb', 'disk_mb',
        'unread_disks',
    ];

    /**
     * États écrits par les commandes (Hyper-V : Get-VM ; vSphere : VirtualMachinePowerState). Enregistrée ou
     * suspendue : la mémoire est rendue à l'hôte, seul le disque reste alloué. En pause : mémoire gardée.
     */
    private const POWER = [
        'running' => 'on', 'paused' => 'on', 'poweredon' => 'on',
        'off' => 'off', 'saved' => 'off', 'poweredoff' => 'off', 'suspended' => 'off',
    ];

    /**
     * @param string $today Dernier jour accepté.
     * @return array{vms: list<Vm>, day: string, hosts: list<string>, rejected: int, error: string}
     *     error : motif de refus du fichier entier, traduit ; '' s'il est lu.
     */
    public static function parseFile(string $path, int $maxBytes, string $today): array
    {
        [$content, $error] = (new CsvCostParser('EUR', $maxBytes))->readFile($path);

        return $error === null ? self::parse($content, $today) : self::refused(CostImporter::errorLabel($error));
    }

    /**
     * @return array{vms: list<Vm>, day: string, hosts: list<string>, rejected: int, error: string}
     */
    public static function parse(string $content, string $today): array
    {
        [$content, $error] = CsvCostParser::checkText($content);
        if ($error !== null) {
            return self::refused(CostImporter::errorLabel($error));
        }
        $delimiter = CsvCostParser::guessDelimiter((string) strtok($content, "\r\n"));
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return self::refused(CostImporter::errorLabel(CsvCostParser::E_UNREADABLE));
        }
        fwrite($stream, $content);
        rewind($stream);
        $header = array_map(
            static fn (?string $name): string => strtolower(trim((string) $name)),
            fgetcsv($stream, null, $delimiter, '"', '') ?: []
        );
        $missing = array_values(array_diff(self::COLUMNS, $header));
        if ($missing !== []) {
            fclose($stream);

            return self::refused(CostImporter::errorLabel(CsvCostParser::E_COLUMNS, $missing));
        }
        $positions = array_flip($header);
        $vms = [];
        $days = [];
        $rejected = 0;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            $row = [];
            foreach (self::COLUMNS as $column) {
                $row[$column] = CsvCostParser::clean((string) ($cells[$positions[$column]] ?? ''));
            }
            $day = CsvCostParser::parseDate($row['collected_on']);
            // Une même machine n'apparaît qu'une fois : première ligne gardée.
            if ($day === null || $row['host'] === '' || $row['vm_id'] === '' || isset($vms[$row['vm_id']])) {
                $rejected++;
                continue;
            }
            $days[$day] = true;
            $vms[$row['vm_id']] = self::vm($row);
            if (count($vms) > Machines::MAX_VMS) {
                fclose($stream);

                return self::refused((new VirtException(VirtException::R_TOO_MUCH))->label());
            }
        }
        fclose($stream);
        if ($vms === []) {
            return self::refused(__('No virtual machine in this file.', 'finops'));
        }
        if (count($days) > 1) {
            return self::refused(__('The file mixes several days: import one file per day.', 'finops'));
        }
        $day = (string) array_key_first($days);
        if ($day > $today) {
            return self::refused(__('The day of the file is in the future: check the clock of the host.', 'finops'));
        }
        $vms = array_values($vms);

        return [
            'vms' => $vms, 'day' => $day, 'hosts' => array_values(array_unique(array_column($vms, 'host'))),
            'rejected' => $rejected, 'error' => '',
        ];
    }

    /**
     * @param array<string, string> $row
     * @return Vm
     */
    private static function vm(array $row): array
    {
        $number = static fn (string $column): int => ctype_digit($row[$column]) && strlen($row[$column]) <= 12
            ? (int) $row[$column]
            : -1;
        $values = array_map($number, ['vcpu', 'memory_mb', 'disk_mb', 'unread_disks']);

        return [
            'ref'           => mb_substr($row['vm_id'], 0, 128),
            'uuid'          => Machines::uuid($row['uuid']),
            'name'          => $row['name'] !== '' ? $row['name'] : $row['vm_id'],
            'type'          => Machines::TYPE_VM,
            'power'         => self::POWER[strtolower($row['state'])] ?? 'unknown',
            'host'          => $row['host'],
            'cluster'       => $row['cluster'],
            'vcpu'          => max(0, $values[0]),
            'memory_mb'     => max(0, $values[1]),
            'disk_mb'       => max(0, $values[2]),
            'unknown_disks' => max(0, $values[3]),
            'readable'      => $values[0] > 0 && $values[1] > 0 && $values[2] >= 0 && $values[3] >= 0,
        ];
    }

    /**
     * @return array{vms: list<Vm>, day: string, hosts: list<string>, rejected: int, error: string}
     */
    private static function refused(string $error): array
    {
        return ['vms' => [], 'day' => '', 'hosts' => [], 'rejected' => 0, 'error' => $error];
    }
}
