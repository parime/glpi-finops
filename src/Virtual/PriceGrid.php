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
 * Grille de prix par mois d'une machine virtuelle sur site (vCPU, Go de mémoire, Go de disque), commune à
 * Sangfor SCP, Proxmox VE, Hyper-V et VMware vSphere : coût = allocation x prix unitaire. Un prix nul est un
 * prix ; un prix absent (null) ne vaut jamais zéro : le coût qui en dépend n'est pas calculé.
 * Fonctions pures : aucune base, aucun réseau.
 */
final class PriceGrid
{
    /** Colonnes d'une table de prix. */
    public const FIELDS = ['price_vcpu', 'price_ram_gb', 'price_disk_gb'];
    public const MAX_PRICE = 1000000;
    private const MAX_COST = 1.0e12;

    public function __construct(
        public readonly ?float $vcpu,
        public readonly ?float $ramGb,
        public readonly ?float $diskGb,
    ) {
    }

    /**
     * @param array<string, mixed> $row Ligne qui porte les colonnes FIELDS.
     */
    public static function fromRow(array $row): self
    {
        $prices = array_map(
            static fn (string $field): ?float => isset($row[$field]) ? (float) $row[$field] : null,
            self::FIELDS
        );

        return new self(...$prices);
    }

    /**
     * Prix saisi : null si le champ est vide, false s'il n'est pas un nombre positif ou nul, sinon le
     * nombre au format de la base.
     */
    public static function parse(string $raw): string|false|null
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $price = CsvCostParser::parseAmount($raw);

        return $price === null || (float) $price < 0 || (float) $price > self::MAX_PRICE
            ? false
            : number_format((float) $price, 6, '.', '');
    }

    /** Prix de cette grille, complétés champ par champ par une grille plus générale. */
    public function orElse(self $general): self
    {
        return new self(
            $this->vcpu ?? $general->vcpu,
            $this->ramGb ?? $general->ramGb,
            $this->diskGb ?? $general->diskGb
        );
    }

    /**
     * Coût mensuel d'une VM : vCPU et mémoire comptés seulement si elle n'est pas éteinte au moment de la
     * lecture, disque toujours (il reste réservé). Null si un prix nécessaire manque.
     *
     * @param array{power: string, vcpu: int, memory_mb: int, disk_mb: int, ...} $vm
     */
    public function monthlyCost(array $vm): ?float
    {
        $parts = $this->monthlyParts($vm);

        return $parts === null ? null : round(min(array_sum($parts), self::MAX_COST), 6);
    }

    /**
     * Détail du même coût, par nature. Null si un prix nécessaire manque.
     *
     * @param array{power: string, vcpu: int, memory_mb: int, disk_mb: int, ...} $vm
     * @return array{cpu: float, memory: float, disk: float}|null
     */
    public function monthlyParts(array $vm): ?array
    {
        $isOn = $vm['power'] !== 'off';
        $quantities = [
            'cpu'    => [$isOn ? $vm['vcpu'] : 0, $this->vcpu],
            'memory' => [$isOn ? $vm['memory_mb'] / 1024 : 0, $this->ramGb],
            'disk'   => [$vm['disk_mb'] / 1024, $this->diskGb],
        ];
        $parts = ['cpu' => 0.0, 'memory' => 0.0, 'disk' => 0.0];
        foreach ($quantities as $nature => [$quantity, $price]) {
            if ($quantity > 0 && $price === null) {
                return null;
            }
            $parts[$nature] = $quantity * (float) $price;
        }

        return $parts;
    }

    /**
     * Part d'un jour (AAAA-MM-JJ) dans le coût mensuel : les jours d'un mois lu en entier redonnent le
     * prix du mois.
     */
    public static function dailyCost(float $monthly, string $day): float
    {
        return round($monthly / (int) (new \DateTimeImmutable($day))->format('t'), 6);
    }
}
