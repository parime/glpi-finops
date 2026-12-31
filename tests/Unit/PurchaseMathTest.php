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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\BudgetMath;
use GlpiPlugin\Finops\PurchaseMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Montants, reste engagé, statuts et étapes d'une commande ; alertes d'un budget étendues à l'engagé (issue #140). */
final class PurchaseMathTest extends TestCase
{
    public function testLinesAreRoundedToTheCentThenAdded(): void
    {
        $line = PurchaseMath::line(3, 33.335, 20.0);
        $this->assertSame(['net' => 100.01, 'tax' => 20.0, 'gross' => 120.01], $line);
        $this->assertSame(
            ['net' => 110.01, 'tax' => 20.55, 'gross' => 130.56],
            PurchaseMath::sum([$line, PurchaseMath::line(1, 10.0, 5.5)])
        );
        $this->assertSame(['net' => 0.0, 'tax' => 0.0, 'gross' => 0.0], PurchaseMath::sum([]));
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: float, 3: float}>
     */
    public static function commitments(): array
    {
        return [
            'brouillon : rien'         => [PurchaseMath::DRAFT, 1000.0, 0.0, 0.0],
            'validée : tout'           => [PurchaseMath::APPROVED, 1000.0, 0.0, 1000.0],
            'facturée en partie'       => [PurchaseMath::SENT, 1000.0, 400.0, 600.0],
            'facturée au-delà'         => [PurchaseMath::SENT, 1000.0, 1100.0, 0.0],
            'soldée : le reste rendu'  => [PurchaseMath::CLOSED, 1000.0, 400.0, 0.0],
            'annulée : rien'           => [PurchaseMath::CANCELLED, 1000.0, 0.0, 0.0],
        ];
    }

    #[DataProvider('commitments')]
    public function testCommitment(string $state, float $ordered, float $invoiced, float $expected): void
    {
        $this->assertSame($expected, PurchaseMath::committed($state, $ordered, $invoiced));
    }

    public function testStatusFollowsTheReceipts(): void
    {
        $this->assertSame(PurchaseMath::SENT, PurchaseMath::status(PurchaseMath::SENT, 5, 0));
        $this->assertSame(PurchaseMath::PARTIAL, PurchaseMath::status(PurchaseMath::APPROVED, 5, 4));
        $this->assertSame(PurchaseMath::RECEIVED, PurchaseMath::status(PurchaseMath::SENT, 5, 5));
        $this->assertSame(PurchaseMath::CLOSED, PurchaseMath::status(PurchaseMath::CLOSED, 5, 4));
    }

    public function testBilling(): void
    {
        $this->assertSame(PurchaseMath::BILL_NONE, PurchaseMath::billing(100.0, 0.0, 0));
        $this->assertSame(PurchaseMath::BILL_PARTIAL, PurchaseMath::billing(100.0, 99.99, 1));
        $this->assertSame(PurchaseMath::BILL_MATCH, PurchaseMath::billing(100.0, 100.0, 2));
        $this->assertSame(PurchaseMath::BILL_OVER, PurchaseMath::billing(100.0, 100.01, 1));
    }

    public function testNothingReceivedNorInvoicedCanBeUndone(): void
    {
        $this->assertSame(['approve', 'cancel'], PurchaseMath::actions(PurchaseMath::DRAFT, false));
        $this->assertSame(['send', 'close', 'draft', 'cancel'], PurchaseMath::actions(PurchaseMath::APPROVED, false));
        $this->assertSame(['close'], PurchaseMath::actions(PurchaseMath::SENT, true));
        $this->assertSame(['reopen'], PurchaseMath::actions(PurchaseMath::CLOSED, true));
        $this->assertSame(['draft'], PurchaseMath::actions(PurchaseMath::CANCELLED, false));
    }

    public function testBudgetLevelsCountTheCommittedAmount(): void
    {
        $levels = static fn (float $consumed, float $committed): array
            => BudgetMath::levels(1000.0, $consumed, $consumed + $committed, 80, 100, true, $committed);
        $this->assertSame([], $levels(300.0, 400.0));
        $this->assertSame([BudgetMath::LEVEL_WARNING], $levels(300.0, 500.0));
        $this->assertSame([BudgetMath::LEVEL_WARNING, BudgetMath::LEVEL_COMMITTED], $levels(300.0, 800.0));
        $this->assertSame([BudgetMath::LEVEL_WARNING, BudgetMath::LEVEL_EXCEEDED], $levels(1100.0, 800.0));
        $this->assertSame(BudgetMath::STATUS_COMMITTED, BudgetMath::status($levels(300.0, 800.0), 1100.0));
        $this->assertSame(BudgetMath::LEVEL_COMMITTED, BudgetMath::ticketLevel(BudgetMath::STATUS_COMMITTED));
    }
}
