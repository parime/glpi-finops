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

use Alert;
use Contract;
use DateTimeImmutable;
use GlpiPlugin\Finops\Install\CommitmentTables;
use Session;

/**
 * Contrat GLPI proposé pour l'échéance d'un engagement (issue #20) : créé seulement quand une personne qui
 * a le droit de créer un contrat dans l'entité clique, sans montant (les coûts sont déjà importés).
 */
final class CommitmentContract
{
    public static function key(int $entity, string $provider, string $commitment): string
    {
        return $entity . "\x1F" . $provider . "\x1F" . $commitment;
    }

    public static function canCreateIn(int $entity): bool
    {
        $input = ['entities_id' => $entity];

        return Session::haveAccessToEntity($entity) && (new Contract())->can(-1, CREATE, $input);
    }

    /**
     * Contrats déjà créés et toujours présents ; adresse et nom seulement s'ils sont lisibles.
     *
     * @return array<string, array{name: string, url: string}>
     */
    public static function readable(): array
    {
        global $DB;

        $table = CommitmentTables::CONTRACTS;
        $contracts = [];
        foreach ($DB->request(['FROM' => $table, 'WHERE' => getEntitiesRestrictCriteria($table)]) as $row) {
            $contract = self::existing((int) $row['contracts_id']);
            if ($contract !== null) {
                $readable = $contract->can((int) $contract->getID(), READ);
                $key = self::key((int) $row['entities_id'], (string) $row['provider'], (string) $row['commitment']);
                $contracts[$key] = [
                    'name' => $readable ? (string) $contract->fields['name'] : '',
                    'url'  => $readable ? (string) $contract->getLinkURL() : '',
                ];
            }
        }

        return $contracts;
    }

    /**
     * Crée le contrat. L'appelant a vérifié canCreateIn().
     *
     * @return array{id: int, created: bool} id 0 : engagement sans échéance connue, ou refus de GLPI.
     */
    public static function create(int $entity, string $provider, string $commitment): array
    {
        global $DB;

        $found = CommitmentReport::find($entity, $provider, $commitment);
        if ($found === null) {
            return ['id' => 0, 'created' => false];
        }
        $key = ['entities_id' => $entity, 'provider' => $provider, 'commitment' => $commitment];
        $link = $DB->request(['FROM' => CommitmentTables::CONTRACTS, 'WHERE' => $key])->current();
        $known = is_array($link) ? (int) $link['contracts_id'] : 0;
        if (self::existing($known) !== null) {
            return ['id' => $known, 'created' => false];
        }
        $contract = new Contract();
        $id = (int) $contract->add([
            'entities_id' => $entity,
            'name'        => mb_substr(trim($found['type'] . ' ' . $found['name']), 0, 255),
            'num'         => mb_substr($commitment, 0, 255),
            'comment'     => sprintf(
                __('Cloud commitment read by FinOps. Provider: %1$s. End date given by the export: %2$s.', 'finops'),
                $provider,
                $found['end']
            ),
            // Alerte de fin de GLPI, envoyée si l'entité a activé les alertes des contrats.
            'alert'       => 2 ** Alert::END,
        ] + self::dates($found['begin'], $found['end']));
        if ($id > 0) {
            $DB->updateOrInsert(CommitmentTables::CONTRACTS, [
                'contracts_id'  => $id,
                'users_id'      => (int) Session::getLoginUserID(),
                'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            ], $key);
        }

        return ['id' => $id, 'created' => $id > 0];
    }

    /**
     * GLPI calcule la fin d'un contrat : début + durée en mois, moins un jour. Le début est donc placé pour
     * que cette fin soit l'échéance ; sans début connu, un contrat d'un an.
     *
     * @return array{begin_date: string, duration: int}
     */
    public static function dates(string $begin, string $end): array
    {
        $last = new DateTimeImmutable($end);
        $days = $begin === '' ? 365 : (int) (new DateTimeImmutable($begin))->diff($last)->format('%r%a');
        $months = max(1, (int) round($days / 30.4375));
        $last = $last->modify('+1 day');
        $first = $last->modify('first day of this month')->modify('-' . $months . ' months');
        // 31 mars moins un mois : dernier jour de février.
        $day = min((int) $last->format('j'), (int) $first->format('t'));

        return ['begin_date' => $first->modify('+' . ($day - 1) . ' days')->format('Y-m-d'), 'duration' => $months];
    }

    private static function existing(int $id): ?Contract
    {
        $contract = new Contract();

        return $id > 0 && $contract->getFromDB($id) && !$contract->fields['is_deleted'] ? $contract : null;
    }
}
