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

use DateTimeImmutable;
use Dropdown;
use Glpi\DBAL\QueryFunction;
use GlpiPlugin\Finops\Install\CommitmentTables;

/**
 * Engagements des entités de la session (issue #20) : utilisation et couverture d'un mois, échéances.
 * Un indicateur que l'export ne permet pas de calculer est null, avec sa raison à l'écran, jamais 0 %.
 */
final class CommitmentReport
{
    public const MAX_ROWS = 200;
    /** Une échéance passée reste affichée ce nombre de jours. */
    public const PAST_DAYS = 60;
    /** Échéance proche. */
    public const SOON_DAYS = 90;

    /**
     * Mois qui ont des données, le plus récent d'abord.
     *
     * @return list<string>
     */
    public static function months(): array
    {
        global $DB;

        $table = CommitmentTables::USAGES;
        $iterator = $DB->request([
            'SELECT' => 'usage_month', 'DISTINCT' => true, 'FROM' => $table,
            'WHERE'  => getEntitiesRestrictCriteria($table), 'ORDER' => 'usage_month DESC', 'LIMIT' => 36,
        ]);

        return array_map('strval', array_column(iterator_to_array($iterator, false), 'usage_month'));
    }

    /**
     * Utilisation de chaque engagement, le montant inutilisé le plus fort d'abord.
     *
     * @return list<array{entity: string, provider: string, commitment: string, name: string, type: string,
     *     currency: string, end: string, used: float|null, unused: float|null, rate: float|null}>
     */
    public static function utilization(string $month): array
    {
        $rows = self::sums(
            ['entities_id', 'provider', 'commitment', 'currency'],
            ['usage_month' => $month, 'is_commitment' => 1],
            ['used', 'unused', 'cost_gaps'],
            ['name', 'type', 'end_date']
        );
        $out = [];
        foreach ($rows as $row) {
            $used = (float) $row['used'];
            $unused = (float) $row['unused'];
            $known = (int) $row['cost_gaps'] === 0;
            $out[] = self::present($row) + [
                'currency' => (string) $row['currency'],
                'used'     => $known ? $used : null,
                'unused'   => $known ? $unused : null,
                'rate'     => $known ? self::rate($used, $used + $unused) : null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$b['unused'] ?? -1.0, $a['name']]
            <=> [$a['unused'] ?? -1.0, $b['name']]);

        return $out;
    }

    /**
     * Part de la consommation de chaque service passée par un engagement, au prix public à la demande.
     * Les lignes sans prix public sont comptées à part (gaps) et ne sont pas dans la part.
     *
     * @return list<array{provider: string, service: string, currency: string, total: float, covered: float,
     *     rate: float|null, gaps: int}>
     */
    public static function coverage(string $month): array
    {
        $rows = self::sums(
            ['provider', 'service', 'currency'],
            ['usage_month' => $month],
            ['list_cost', 'list_covered', 'list_lines', 'list_gaps'],
            []
        );
        $out = [];
        foreach ($rows as $row) {
            if ((int) $row['list_lines'] + (int) $row['list_gaps'] === 0) {
                continue;
            }
            $total = (float) $row['list_cost'];
            $covered = (float) $row['list_covered'];
            $out[] = [
                'provider' => (string) $row['provider'], 'service' => (string) $row['service'],
                'currency' => (string) $row['currency'], 'total' => $total, 'covered' => $covered,
                'rate'     => (int) $row['list_lines'] > 0 ? self::rate($covered, $total) : null,
                'gaps'     => (int) $row['list_gaps'],
            ];
        }
        // Services couverts d'abord, puis la plus forte consommation.
        usort($out, static fn (array $a, array $b): int => [$b['covered'] > 0, $b['total'], $a['service']]
            <=> [$a['covered'] > 0, $a['total'], $b['service']]);

        return $out;
    }

    /**
     * Échéances à venir ou récentes, la plus proche d'abord, avec le contrat GLPI déjà créé.
     *
     * @return list<array<string, mixed>>
     */
    public static function ends(string $today): array
    {
        $since = (new DateTimeImmutable($today))->modify('-' . self::PAST_DAYS . ' days')->format('Y-m-d');
        $rows = array_filter(
            self::sums(
                ['entities_id', 'provider', 'commitment'],
                ['is_commitment' => 1, 'NOT' => ['end_date' => null]],
                [],
                ['name', 'type', 'begin_date', 'end_date']
            ),
            static fn (array $row): bool => (string) $row['end_date'] >= $since && $row['commitment'] !== ''
        );
        $contracts = CommitmentContract::readable();
        $out = [];
        foreach ($rows as $row) {
            $entity = (int) $row['entities_id'];
            $out[] = self::present($row) + [
                'entities_id' => $entity,
                'days'        => (int) (new DateTimeImmutable($today))
                    ->diff(new DateTimeImmutable((string) $row['end_date']))->format('%r%a'),
                'contract'    => $contracts[CommitmentContract::key(
                    $entity,
                    (string) $row['provider'],
                    (string) $row['commitment']
                )] ?? null,
                'can_create'  => CommitmentContract::canCreateIn($entity),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['end'], $a['name']] <=> [$b['end'], $b['name']]);

        return $out;
    }

    /**
     * Engagement qui a une échéance, dans une entité de la session.
     *
     * @return array{name: string, type: string, begin: string, end: string}|null
     */
    public static function find(int $entity, string $provider, string $commitment): ?array
    {
        $row = self::sums(
            ['entities_id', 'provider', 'commitment'],
            ['entities_id' => $entity, 'provider' => $provider, 'commitment' => $commitment, 'is_commitment' => 1],
            [],
            ['name', 'type', 'begin_date', 'end_date']
        )[0] ?? null;
        if ($row === null || $commitment === '' || (string) $row['end_date'] === '') {
            return null;
        }

        return [
            'name' => self::present($row)['name'], 'type' => (string) $row['type'],
            'begin' => (string) $row['begin_date'], 'end' => (string) $row['end_date'],
        ];
    }

    /** Part entre 0 et 1 ; null si le total n'est pas positif ou si des corrections la rendent absurde. */
    public static function rate(float $part, float $total): ?float
    {
        // Arrondi des montants enregistrés : six décimales.
        $rate = $total > 0.000001 ? $part / $total : -1.0;

        return $rate < -0.0001 || $rate > 1.0001 ? null : min(1.0, max(0.0, $rate));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{entity: string, provider: string, commitment: string, name: string, type: string, end: string}
     */
    private static function present(array $row): array
    {
        $id = (string) $row['commitment'];

        return [
            'entity'     => (string) Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'provider'   => (string) $row['provider'],
            'commitment' => $id,
            // Sans nom (AWS), la fin de l'identifiant, qui suit la dernière barre.
            'name'       => (string) $row['name'] !== ''
                ? (string) $row['name']
                : (string) substr((string) strrchr('/' . $id, '/'), 1),
            'type'       => (string) $row['type'],
            'end'        => (string) $row['end_date'],
        ];
    }

    /**
     * @param list<string> $groups
     * @param array<int|string, mixed> $where
     * @param list<string> $sums
     * @param list<string> $latest
     * @return list<array<string, mixed>>
     */
    private static function sums(array $groups, array $where, array $sums, array $latest): array
    {
        global $DB;

        $table = CommitmentTables::USAGES;
        $select = $groups;
        foreach ($sums as $field) {
            $select[] = QueryFunction::sum($field, alias: $field);
        }
        foreach ($latest as $field) {
            $select[] = QueryFunction::max($field, alias: $field);
        }

        return iterator_to_array($DB->request([
            'SELECT'  => $select,
            'FROM'    => $table,
            'WHERE'   => [$where, getEntitiesRestrictCriteria($table)],
            'GROUPBY' => $groups,
        ]), false);
    }
}
