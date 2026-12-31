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

/**
 * Partage du coût d'un hôte entre ses services conteneurisés (issue #13), sans base ni session.
 *
 * Règle : le coût du processeur et celui de la mémoire de l'hôte sont divisés par sa taille ; un service paie ce
 * qu'il réserve, multiplié par ses instances en cours sur cet hôte. Ce que personne ne réserve reste à part :
 * parts des services + reste = coût de l'hôte, jamais plus. Si les réservations dépassent la taille de l'hôte,
 * son coût est partagé en proportion et le reste est nul.
 *
 * Processeur en microcœurs, mémoire en octets, comme dans l'Inventaire Docker.
 *
 * @phpstan-type Reserved array{cpu: int|null, memory: int|null}
 * @phpstan-type Load array{tasks: int, cpu: int|null, memory: int|null, cpu_gap: int, memory_gap: int}
 * @phpstan-type Split array{services: array<int, array{cost: float, oversized: float}>, rest: float, over: bool}
 */
final class ContainerCostMath
{
    public const CORE = 1000000;
    public const GIB = 1073741824;
    private const NATURES = ['cpu', 'memory'];

    /**
     * Réservation d'une instance, sinon sa limite, comme l'Inventaire Docker : Docker ne réserve pas de
     * processeur hors Swarm. Null si la source ne les a jamais lues.
     *
     * @return Reserved|null
     */
    public static function reserved(?string $json): ?array
    {
        $data = json_decode((string) $json, true);
        if (!is_array($data)) {
            return null;
        }
        $first = static function (string ...$keys) use ($data): ?int {
            foreach ($keys as $key) {
                if (is_int($data[$key] ?? null) && $data[$key] > 0) {
                    return $data[$key];
                }
            }

            return null;
        };

        return ['cpu' => $first('cpu_request', 'cpu_limit'), 'memory' => $first('mem_request', 'mem_limit')];
    }

    /**
     * Réservé au-delà du maximum mesuré, par instance. Un processeur mesuré dans moins de la moitié des relevés
     * n'est pas valorisé : trop peu pour conclure.
     *
     * @param Reserved $reserved
     * @param array{samples: int, cpu_samples: int, cpu: int, memory: int}|null $usage Maximums mesurés.
     * @return array{cpu_gap: int, memory_gap: int}
     */
    public static function gaps(array $reserved, ?array $usage): array
    {
        $gap = static fn (?int $value, int $peak, bool $measured): int
            => $measured && $value !== null ? max(0, $value - $peak) : 0;
        $samples = $usage['samples'] ?? 0;
        $cpuSamples = $usage['cpu_samples'] ?? 0;

        return [
            'cpu_gap'    => $gap($reserved['cpu'], $usage['cpu'] ?? 0, $cpuSamples > 0 && 2 * $cpuSamples >= $samples),
            'memory_gap' => $gap($reserved['memory'], $usage['memory'] ?? 0, $samples > 0),
        ];
    }

    /**
     * @param array{cpu: float, memory: float, ...} $costs Coût de l'hôte, par nature.
     * @param array{cpu: int, memory: int} $size Taille de l'hôte.
     * @param array<int, Load> $loads Par service.
     * @return Split
     */
    public static function split(array $costs, array $size, array $loads): array
    {
        $services = array_fill_keys(array_keys($loads), ['cost' => 0.0, 'oversized' => 0.0]);
        $rest = 0.0;
        $over = false;
        foreach (self::NATURES as $nature) {
            $reserved = 0;
            foreach ($loads as $load) {
                $reserved += $load['tasks'] * (int) $load[$nature];
            }
            $over = $over || $reserved > $size[$nature];
            $base = max($reserved, $size[$nature]);
            foreach ($base > 0 ? $loads : [] as $id => $load) {
                $services[$id]['cost'] += $costs[$nature] * $load['tasks'] * (int) $load[$nature] / $base;
                $services[$id]['oversized'] += $costs[$nature] * $load['tasks'] * $load[$nature . '_gap'] / $base;
            }
            $rest += $base > 0 ? $costs[$nature] * ($base - $reserved) / $base : $costs[$nature];
        }

        return ['services' => $services, 'rest' => $rest, 'over' => $over];
    }

    /**
     * Environnement de production, d'après le nom que lui donne l'Inventaire Docker.
     */
    public static function isProduction(string $environment): bool
    {
        return in_array(mb_strtolower(trim($environment)), ['production', 'prod', 'prd'], true);
    }

    /**
     * Réserve plus de processeur ou de mémoire que la production ; faux si une valeur manque.
     *
     * @param Reserved $environment Total de l'environnement.
     * @param Reserved $production
     */
    public static function isLarger(array $environment, array $production): bool
    {
        foreach (self::NATURES as $nature) {
            if (
                $environment[$nature] !== null && $production[$nature] !== null
                && $environment[$nature] > $production[$nature]
            ) {
                return true;
            }
        }

        return false;
    }
}
