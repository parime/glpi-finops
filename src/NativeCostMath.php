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
 * Répartition dans le temps des coûts de contrats et de licences saisis dans GLPI (issue #15), sans
 * base de données. Chaque montant est compté une seule fois, réparti au jour près sur sa période ; un
 * renouvellement sans nouvelle ligne de coût n'ajoute rien.
 */
final class NativeCostMath
{
    /** Période donnée par les dates saisies. */
    public const RULE_DATES = 'dates';
    /** Date de début seule : une période de facturation, de renouvellement ou la durée du contrat. */
    public const RULE_PERIOD = 'period';
    /** Licence sans date de fin : durée d'amortissement. */
    public const RULE_AMORTIZATION = 'amortization';
    /** Aucune durée connue : tout le montant le mois de la date de début. */
    public const RULE_ONCE = 'once';

    public const STATE_OPEN = 'open';
    public const STATE_OK = 'ok';
    public const STATE_DUE = 'due';
    public const STATE_EXPIRED = 'expired';

    /** Valeurs de Contract::RENEWAL_TACIT et RENEWAL_EXPRESS du cœur. */
    public const TACIT = 1;
    public const EXPRESS = 2;

    public const MONTHS = 12;

    /**
     * Période d'une ligne de coût de contrat ; null sans aucune date. GLPI remplit une date de fin vide
     * avec la date de début : une ligne d'un seul jour est donc une ligne sans période.
     *
     * @param array<string, mixed> $contract Champs begin_date, billing, periodicity et duration (mois).
     * @return array{from: string, to: string, rule: string}|null
     */
    public static function contractPeriod(?string $begin, ?string $end, array $contract): ?array
    {
        $from = (string) $begin !== '' ? (string) $begin : (string) ($contract['begin_date'] ?? '');
        if ($from === '') {
            return null;
        }
        if ((string) $end > $from) {
            return ['from' => $from, 'to' => (string) $end, 'rule' => self::RULE_DATES];
        }
        foreach (['billing', 'periodicity', 'duration'] as $field) {
            if ((int) ($contract[$field] ?? 0) > 0) {
                return self::lasting($from, (int) $contract[$field], self::RULE_PERIOD);
            }
        }

        return ['from' => $from, 'to' => $from, 'rule' => self::RULE_ONCE];
    }

    /**
     * Période de la valeur d'une licence ; null sans date de début.
     *
     * @param int $years Durée d'amortissement.
     * @return array{from: string, to: string, rule: string}|null
     */
    public static function licensePeriod(?string $begin, ?string $expire, int $years): ?array
    {
        $from = (string) $begin;

        return match (true) {
            $from === ''              => null,
            (string) $expire > $from  => ['from' => $from, 'to' => (string) $expire, 'rule' => self::RULE_DATES],
            $years > 0                => self::lasting($from, 12 * $years, self::RULE_AMORTIZATION),
            default                   => ['from' => $from, 'to' => $from, 'rule' => self::RULE_ONCE],
        };
    }

    /**
     * @return array{from: string, to: string, rule: string}
     */
    private static function lasting(string $from, int $months, string $rule): array
    {
        return ['from' => $from, 'to' => self::lastDay($from, $months), 'rule' => $rule];
    }

    /** Dernier jour d'une période de plusieurs mois : le 31 janvier plus un mois finit fin février. */
    private static function lastDay(string $from, int $months): string
    {
        $start = new \DateTimeImmutable($from);
        $target = $start->modify('first day of this month')->modify('+' . $months . ' months');
        if ((int) $start->format('j') > (int) $target->format('t')) {
            return $target->format('Y-m-t');
        }

        return $target->modify('+' . ((int) $start->format('j') - 2) . ' days')->format('Y-m-d');
    }

    /**
     * Part d'un montant dans un mois (AAAA-MM), au prorata des jours, les deux bornes comprises.
     * Différence de deux cumuls arrondis : la somme des mois est exactement le montant.
     *
     * @param array{from: string, to: string, ...} $period
     */
    public static function share(float $cost, array $period, string $month): float
    {
        $first = new \DateTimeImmutable($month . '-01');
        $from = new \DateTimeImmutable($period['from']);
        $days = self::days($from, new \DateTimeImmutable($period['to'])) + 1;
        $until = static fn (\DateTimeImmutable $day): float
            => round($cost * max(0, min($days, self::days($from, $day))) / $days, 2);

        return round($until($first->modify('+1 month')) - $until($first), 2);
    }

    private static function days(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $from->diff($to)->format('%r%a');
    }

    /**
     * Mois affichés, le plus récent (mois en cours) d'abord.
     *
     * @return list<string>
     */
    public static function months(string $today): array
    {
        $first = new \DateTimeImmutable(substr($today, 0, 7) . '-01');

        return array_map(
            static fn (int $ago): string => $first->modify('-' . $ago . ' months')->format('Y-m'),
            range(0, self::MONTHS - 1)
        );
    }

    /**
     * Fin d'un contrat, comme GLPI la calcule : début et durée, prochaine échéance d'un contrat à tacite
     * reconduction, une période de renouvellement de plus pour une reconduction expresse. '' sans fin.
     *
     * @param array<string, mixed> $contract
     */
    public static function contractEnd(array $contract, string $today): string
    {
        $begin = (string) ($contract['begin_date'] ?? '');
        $duration = (int) ($contract['duration'] ?? 0);
        if ($begin === '' || $duration <= 0) {
            return '';
        }
        $renewal = (int) ($contract['renewal'] ?? 0);
        $months = $duration + ($renewal === self::EXPRESS ? max(0, (int) ($contract['periodicity'] ?? 0)) : 0);
        $end = self::lastDay($begin, $months);
        while ($renewal === self::TACIT && $end < $today) {
            $months += $duration;
            $end = self::lastDay($begin, $months);
        }

        return $end;
    }

    public static function state(string $end, string $today, int $days): string
    {
        $limit = (new \DateTimeImmutable($today))->modify('+' . $days . ' days')->format('Y-m-d');

        return match (true) {
            $end === ''    => self::STATE_OPEN,
            $end < $today  => self::STATE_EXPIRED,
            $end <= $limit => self::STATE_DUE,
            default        => self::STATE_OK,
        };
    }
}
