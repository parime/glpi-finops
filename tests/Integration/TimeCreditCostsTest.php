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

namespace GlpiPlugin\Finops\Tests\Integration;

use Contract;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Install\NativeCostTables;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use GlpiPlugin\Finops\NativeCost;
use GlpiPlugin\Finops\SupportCost;
use GlpiPlugin\Finops\TimeCredit;
use GlpiPlugin\Finops\TimeCreditCosts;
use GlpiPlugin\Finops\TimeCreditMonitor;
use GlpiPlugin\Finops\TimeCreditRates;
use PHPUnit\Framework\TestCase;
use Ticket;
use Ticket_Contract;
use TicketCost;

/**
 * Coûts de ticket de GLPI écrits à partir des forfaits de temps (issue #156) : rejouables, jamais en double,
 * jamais sur une saisie humaine, dans la limite des droits de GLPI. Données fictives.
 */
final class TimeCreditCostsTest extends TestCase
{
    use SupportFixtures;

    protected function setUp(): void
    {
        $this->openSupport();
        Config::saveSupport(['credit_ticket_costs' => 1]);
    }

    protected function tearDown(): void
    {
        global $DB;

        $tickets = array_column(array_filter(
            $this->created,
            static fn (array $made): bool => $made[0] === Ticket::class
        ), 1);
        if ($tickets !== []) {
            $DB->delete(TimeCreditTables::COSTS, ['tickets_id' => $tickets]);
            $DB->delete('glpi_ticketcosts', ['tickets_id' => $tickets]);
        }
        $DB->delete(NativeCostTables::DECISIONS, ['itemtype' => Contract::class, 'items_id' => array_column(
            array_filter($this->created, static fn (array $made): bool => $made[0] === Contract::class),
            1
        ) ?: [0]]);
        $this->closeSupport();
    }

    /**
     * Forfait à 60 par heure, de novembre et décembre 2025, et un ticket lié à son contrat.
     *
     * @param array<string, mixed> $input
     * @return array{credit: int, ticket: int, contract: int}
     */
    private function credit(array $input = [], ?int $ticket = null): array
    {
        $contract = $this->make(Contract::class, ['name' => 'Contrat fictif 156', 'entities_id' => $this->clientA]);
        $ticket ??= $this->ticket($this->clientA);
        $this->make(Ticket_Contract::class, ['tickets_id' => $ticket, 'contracts_id' => $contract]);

        return ['credit' => $this->make(TimeCredit::class, $input + [
            'contracts_id' => $contract, 'name' => 'Forfait fictif 156', 'begin_date' => '2025-11-01',
            'end_date' => '2025-12-31', 'quantity' => 10, 'notify' => 0, 'hourly_rate' => 60,
            'currency' => Config::defaultCurrency(),
        ]), 'ticket' => $ticket, 'contract' => $contract];
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(int $credit): array
    {
        $item = new TimeCredit();
        $this->assertTrue($item->getFromDB($credit));

        return $item->fields;
    }

    /**
     * @return array{created: int, updated: int, removed: int, denied: int}
     */
    private function apply(int $credit): array
    {
        $done = TimeCreditCosts::apply($this->fields($credit));
        $this->assertNotNull($done);

        return $done;
    }

    /**
     * @return array{removed: int, denied: int}
     */
    private function withdraw(int $credit): array
    {
        $done = TimeCreditCosts::withdraw($this->fields($credit));
        $this->assertNotNull($done);

        return $done;
    }

    /**
     * @return list<array{0: string, 1: string, 2: int, 3: float}> Début, fin, durée en minutes, coût horaire.
     */
    private function costs(int $ticket): array
    {
        global $DB;

        $costs = [];
        $rows = $DB->request([
            'FROM' => 'glpi_ticketcosts', 'WHERE' => ['tickets_id' => $ticket], 'ORDER' => ['begin_date', 'cost_time'],
        ]);
        foreach ($rows as $row) {
            $costs[] = [
                (string) $row['begin_date'], (string) $row['end_date'], intdiv((int) $row['actiontime'], 60),
                (float) $row['cost_time'],
            ];
        }

        return $costs;
    }

    public function testCostsFollowTheCountedTimeWithoutEverDoubling(): void
    {
        global $DB;

        ['credit' => $credit, 'ticket' => $ticket] = $this->credit(['rounding' => 30]);
        $this->assertTrue(TimeCreditRates::save($credit, 0, '80', '2025-11-20'));
        $this->task($ticket, 20, '2025-11-03 09:00:00');
        $this->task($ticket, 60, '2025-11-05 09:00:00');
        $this->task($ticket, 60, '2025-11-21 09:00:00');
        $december = $this->task($ticket, 90, '2025-12-02 09:00:00');
        $excluded = $this->task($ticket, 45, '2025-12-03 09:00:00');
        $this->assertTrue(TimeCreditMonitor::setExcluded($excluded, true, 'Garantie'));
        // Un coût matériel saisi à la main ne valorise pas de temps : il n'empêche rien.
        $material = $this->cost($ticket, ['cost_material' => 12, 'begin_date' => '2025-10-01']);

        $this->assertCount(3, TimeCreditCosts::plan($this->fields($credit))['create']);
        $this->assertSame(['created' => 3, 'updated' => 0, 'removed' => 0, 'denied' => 0], $this->apply($credit));
        $expected = [
            ['2025-11-03', '2025-11-05', 90, 60.0], ['2025-11-21', '2025-11-21', 60, 80.0],
            ['2025-12-02', '2025-12-02', 90, 80.0],
        ];
        $this->assertSame($expected, array_slice($this->costs($ticket), 1));
        $this->assertSame(3, TimeCreditCosts::count($credit));
        $this->assertSame(0, countElementsInTable('glpi_ticketcosts', [
            'tickets_id' => $ticket, 'budgets_id' => ['>', 0],
        ]));

        // Rejouée : rien ne change.
        $this->assertSame(['created' => 0, 'updated' => 0, 'removed' => 0, 'denied' => 0], $this->apply($credit));
        $this->assertSame(3, TimeCreditCosts::plan($this->fields($credit))['kept']);

        // Une tâche allongée, une autre retirée du décompte.
        $DB->update('glpi_tickettasks', ['actiontime' => 7200], [
            'tickets_id' => $ticket, 'date' => '2025-11-21 09:00:00',
        ]);
        $this->assertTrue(TimeCreditMonitor::setExcluded($december, true, 'Geste'));
        $this->assertSame(['created' => 0, 'updated' => 1, 'removed' => 1, 'denied' => 0], $this->apply($credit));
        $expected = [$expected[0], ['2025-11-21', '2025-11-21', 120, 80.0]];
        $this->assertSame($expected, array_slice($this->costs($ticket), 1));

        // Ligne supprimée dans GLPI : recréée à la demande suivante, sans doublon.
        $line = $DB->request([
            'FROM' => TimeCreditTables::COSTS, 'WHERE' => ['tickets_id' => $ticket], 'LIMIT' => 1,
        ])->current();
        $this->assertTrue((new TicketCost())->delete(['id' => $line['ticketcosts_id']], true));
        $this->assertSame(1, $this->apply($credit)['created']);
        $this->assertCount(3, $this->costs($ticket));

        // Retrait : la saisie humaine reste.
        $this->assertSame(['removed' => 2, 'denied' => 0], TimeCreditCosts::withdraw($this->fields($credit)));
        $this->assertCount(1, $this->costs($ticket));
        $this->assertTrue((new TicketCost())->getFromDB($material));
    }

    public function testATicketValuedByHandIsLeftAsItIs(): void
    {
        global $DB;

        ['credit' => $credit, 'ticket' => $ticket] = $this->credit();
        $this->task($ticket, 60, '2025-11-05 09:00:00');
        $hand = $this->cost($ticket, ['actiontime' => 1800, 'cost_time' => 50, 'begin_date' => '2025-11-05']);
        $plan = TimeCreditCosts::plan($this->fields($credit));
        $this->assertSame([[$ticket], []], [$plan['manual'], $plan['create']]);
        $this->assertSame(0, array_sum($this->apply($credit)));
        $this->assertSame([['2025-11-05', '', 30, 50.0]], $this->costs($ticket));
        $this->assertTrue((new TicketCost())->delete(['id' => $hand], true));
        $this->assertSame(1, $this->apply($credit)['created']);

        // Ligne du plugin changée à la main : plus jamais modifiée ni supprimée.
        $line = (int) $DB->request([
            'FROM' => 'glpi_ticketcosts', 'WHERE' => ['tickets_id' => $ticket],
        ])->current()['id'];
        $this->assertTrue((new TicketCost())->update([
            'id' => $line, 'tickets_id' => $ticket, 'cost_time' => 45,
        ]));
        $this->task($ticket, 60, '2025-11-06 09:00:00');
        $this->assertSame([$ticket], TimeCreditCosts::plan($this->fields($credit))['manual']);
        $this->assertSame(0, array_sum($this->apply($credit)));
        $this->assertSame(0, TimeCreditCosts::count($credit));
        $this->assertSame(['removed' => 0, 'denied' => 0], TimeCreditCosts::withdraw($this->fields($credit)));
        $this->assertSame([['2025-11-05', '2025-11-05', 60, 45.0]], $this->costs($ticket));
    }

    public function testATaskCoveredByTwoCreditsIsWrittenOnce(): void
    {
        ['credit' => $first, 'ticket' => $ticket] = $this->credit();
        $second = $this->credit(['hourly_rate' => 90, 'begin_date' => '2025-11-10'], $ticket)['credit'];
        $this->task($ticket, 60, '2025-11-12 09:00:00');
        $this->assertSame(1, $this->apply($second)['created']);
        $this->assertSame([['2025-11-12', '2025-11-12', 60, 60.0]], $this->costs($ticket));
        $this->assertSame(0, array_sum($this->apply($first)));

        // Le premier forfait désactivé, la tâche passe au second : une seule ligne encore.
        $this->assertTrue((new TimeCredit())->update(['id' => $first, 'is_active' => 0]));
        $this->assertSame(['created' => 1, 'updated' => 0, 'removed' => 1, 'denied' => 0], $this->apply($second));
        $this->assertSame([['2025-11-12', '2025-11-12', 60, 90.0]], $this->costs($ticket));
    }

    public function testNothingIsWrittenWhenTurnedOffRefusedOrWithoutTheGlpiRight(): void
    {
        ['credit' => $credit, 'ticket' => $ticket] = $this->credit();
        $this->task($ticket, 60, '2025-11-05 09:00:00');
        Config::saveSupport([]);
        $this->assertFalse(TimeCreditCosts::isEnabled());
        $this->assertNull(TimeCreditCosts::apply($this->fields($credit)));
        Config::saveSupport(['credit_ticket_costs' => 1]);

        // Autre devise que celle des coûts de GLPI, ou aucun tarif.
        $foreign = $this->credit(['currency' => Config::defaultCurrency() === 'CHF' ? 'USD' : 'CHF'])['credit'];
        $this->assertNotSame('', TimeCreditCosts::refusal($this->fields($foreign)));
        $this->assertNull(TimeCreditCosts::apply($this->fields($foreign)));
        $free = $this->credit(['hourly_rate' => 0])['credit'];
        $this->assertNotSame('', TimeCreditCosts::refusal($this->fields($free)));

        $rights = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['ticketcost'] = READ;
        $this->assertSame(['created' => 0, 'updated' => 0, 'removed' => 0, 'denied' => 1], $this->apply($credit));
        $_SESSION['glpiactiveprofile'] = $rights;
        $this->assertSame(1, $this->apply($credit)['created']);
        $_SESSION['glpiactiveprofile']['ticketcost'] = READ;
        $this->assertSame(['removed' => 0, 'denied' => 1], $this->withdraw($credit));
        $_SESSION['glpiactiveprofile'] = ['ticket' => 0] + $rights;
        $this->assertSame(0, $this->withdraw($credit)['removed']);
        $_SESSION['glpiactiveprofile'] = $rights;
        $this->assertCount(1, $this->costs($ticket));
    }

    public function testTheShowbackLeavesOutAContractAlreadyPaid(): void
    {
        global $DB;

        ['credit' => $credit, 'ticket' => $ticket, 'contract' => $contract] = $this->credit();
        $this->task($ticket, 60, '2025-11-05 09:00:00');
        $this->cost($ticket, ['cost_fixed' => 15, 'begin_date' => '2025-11-06']);
        $this->assertSame(1, $this->apply($credit)['created']);
        $total = fn (): float => (float) array_sum(array_map(
            fn (array $line): float => $line['entities_id'] === $this->clientA ? $line['total'] : 0.0,
            SupportCost::showbackLines('2025-11', '2025-11')
        ));
        $decide = static fn (string $decision): mixed => $DB->updateOrInsert(
            NativeCostTables::DECISIONS,
            ['decision' => $decision],
            ['itemtype' => Contract::class, 'items_id' => $contract]
        );
        $native = Config::load();
        $this->assertSame(75.0, $total());
        $decide(NativeCost::IMPORTED);
        $this->assertSame(15.0, $total());
        $decide(NativeCost::IGNORED);
        $this->assertSame(75.0, $total());
        // Contrat compté : seulement si la lecture des contrats est activée.
        $decide(NativeCost::COUNTED);
        try {
            Config::saveNative(['native_currency' => 'EUR']);
            $this->assertSame(75.0, $total());
            Config::saveNative(['native_currency' => 'EUR', 'native_contracts' => 1]);
            $this->assertSame(15.0, $total());
        } finally {
            \Config::setConfigurationValues('plugin:finops', array_intersect_key(
                $native,
                array_flip(['native_contracts', 'native_licenses', 'native_currency'])
            ));
        }
    }
}
