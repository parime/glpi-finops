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
 * Arithmétique des commandes (issue #140), sans base ni session : montants des lignes, reste engagé, écart de
 * facturation, statuts et passages de l'un à l'autre.
 *
 * Un montant commandé quitte l'engagé à mesure qu'il est facturé : une commande n'est jamais comptée deux fois.
 *
 * @phpstan-type Amounts array{net: float, tax: float, gross: float}
 */
final class PurchaseMath
{
    /** Étapes enregistrées. */
    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const SENT = 'sent';
    public const CLOSED = 'closed';
    public const CANCELLED = 'cancelled';
    /** Statuts déduits des réceptions, jamais enregistrés. */
    public const PARTIAL = 'partial';
    public const RECEIVED = 'received';

    /** Commandes engagées : leur reste à facturer pèse sur le budget. */
    public const OPEN = [self::APPROVED, self::SENT];

    /**
     * Passages d'une étape à l'autre ; untouched : seulement si rien n'est reçu ni facturé.
     *
     * @var array<string, array{from: list<string>, to: string, untouched: bool}>
     */
    public const ACTIONS = [
        'approve' => ['from' => [self::DRAFT], 'to' => self::APPROVED, 'untouched' => false],
        'send'    => ['from' => [self::APPROVED], 'to' => self::SENT, 'untouched' => false],
        'close'   => ['from' => self::OPEN, 'to' => self::CLOSED, 'untouched' => false],
        'reopen'  => ['from' => [self::CLOSED], 'to' => self::SENT, 'untouched' => false],
        'draft'   => ['from' => [...self::OPEN, self::CANCELLED], 'to' => self::DRAFT, 'untouched' => true],
        'cancel'  => ['from' => [self::DRAFT, ...self::OPEN], 'to' => self::CANCELLED, 'untouched' => true],
    ];

    public const BASIS_NET = 'net';
    public const BASIS_GROSS = 'gross';

    public const BILL_NONE = 'none';
    public const BILL_PARTIAL = 'partial';
    public const BILL_MATCH = 'match';
    public const BILL_OVER = 'over';

    /** Deux montants égaux au centime près. */
    private const CENT = 0.005;

    /**
     * Montants d'une ligne, arrondis au centime comme sur un bon de commande.
     *
     * @return Amounts
     */
    public static function line(int $quantity, float $price, float $taxRate): array
    {
        $net = round($quantity * $price, 2);
        $tax = round($net * $taxRate / 100, 2);

        return ['net' => $net, 'tax' => $tax, 'gross' => round($net + $tax, 2)];
    }

    /**
     * @param iterable<Amounts> $amounts
     * @return Amounts
     */
    public static function sum(iterable $amounts): array
    {
        $total = ['net' => 0.0, 'tax' => 0.0, 'gross' => 0.0];
        foreach ($amounts as $amount) {
            foreach ($total as $key => $value) {
                $total[$key] = round($value + $amount[$key], 2);
            }
        }

        return $total;
    }

    /** Reste engagé : ce qui est commandé et pas encore facturé, tant que la commande n'est pas soldée. */
    public static function committed(string $state, float $ordered, float $invoiced): float
    {
        return in_array($state, self::OPEN, true) ? max(0.0, round($ordered - $invoiced, 2)) : 0.0;
    }

    /** Statut montré : étape enregistrée, ou réception partielle ou complète d'une commande ouverte. */
    public static function status(string $state, int $ordered, int $received): string
    {
        if (!in_array($state, self::OPEN, true) || $received <= 0) {
            return $state;
        }

        return $received >= $ordered ? self::RECEIVED : self::PARTIAL;
    }

    public static function billing(float $ordered, float $invoiced, int $invoices): string
    {
        if ($invoices === 0) {
            return self::BILL_NONE;
        }
        $gap = $invoiced - $ordered;

        return abs($gap) < self::CENT ? self::BILL_MATCH : ($gap > 0 ? self::BILL_OVER : self::BILL_PARTIAL);
    }

    /** Un montant dépasse-t-il l'autre d'au moins un centime ? */
    public static function above(float $amount, float $limit): bool
    {
        return $amount - $limit >= self::CENT;
    }

    /**
     * Actions possibles depuis une étape. $touched : au moins une réception ou une facture.
     *
     * @return list<string>
     */
    public static function actions(string $state, bool $touched): array
    {
        return array_keys(array_filter(
            self::ACTIONS,
            static fn (array $action): bool => in_array($state, $action['from'], true)
                && !($touched && $action['untouched'])
        ));
    }
}
