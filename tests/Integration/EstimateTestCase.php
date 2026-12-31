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

use Change;
use CommonDBTM;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimateException;
use GlpiPlugin\Finops\EstimateStore;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\EstimateTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;

/**
 * Socle des tests des estimations (issue #170) : deux entités fictives, éléments créés et supprimés à la fin.
 */
abstract class EstimateTestCase extends TestCase
{
    protected const PROVIDER = 'finops-test-estimate';

    /** @var array<string, string> */
    protected array $config = [];
    /** @var array<string, mixed> */
    protected array $session = [];
    protected int $entity = 0;
    protected int $other = 0;
    /** @var list<array{0: CommonDBTM, 1: int}> */
    protected array $created = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        $this->session = $_SESSION['glpiactiveprofile'];
        Config::saveEstimates(['estimates' => '1', 'estimates_azure' => '1']);
        \Config::setConfigurationValues('plugin:finops', [
            'reference_currency' => '', 'default_currency' => 'EUR', 'native_currency' => 'EUR',
        ]);
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = $this->make(new Entity(), ['name' => 'FinOps estimation ' . $suffix, 'entities_id' => 0]);
        $this->other = $this->make(new Entity(), ['name' => 'Voisine ' . $suffix, 'entities_id' => 0]);
        Session::changeActiveEntities(0, true);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->session;
        $_SESSION['glpiactiveprofile']['interface'] = 'central';
        Session::changeActiveEntities(0, true);
        foreach (array_reverse($this->created) as [$item, $id]) {
            $item->delete(['id' => $id], true);
        }
        foreach ([CostTables::LINES, CostTables::RESOURCES] as $table) {
            $DB->delete($table, ['provider' => self::PROVIDER]);
        }
        $DB->delete(CostTables::IMPORTS, ['entities_id' => [$this->entity, $this->other]]);
        $DB->delete(EstimateTables::PRICES, [new \Glpi\DBAL\QueryExpression('true')]);
        $DB->delete(ExchangeRateTables::RATES, ['usage_month' => date('Y-m'), 'currency' => 'USD']);
        \Config::setConfigurationValues('plugin:finops', $this->config);
        unset($_SESSION['plugin_finops_estimate']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function make(CommonDBTM $item, array $input): int
    {
        $id = (int) $item->add($input);
        $this->assertGreaterThan(0, $id, $item::class);
        $this->created[] = [$item, $id];
        $item->getFromDB($id);

        return $id;
    }

    protected function ticket(int $entity = 0): Ticket
    {
        $ticket = new Ticket();
        $this->make($ticket, ['name' => 'Nouvelle VM', 'content' => 'Besoin',
            'entities_id' => $entity ?: $this->entity]);

        return $ticket;
    }

    protected function change(): Change
    {
        $change = new Change();
        $this->make($change, ['name' => 'Migration', 'content' => 'Plan', 'entities_id' => $this->entity]);

        return $change;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected static function line(CommonDBTM $item, array $input = []): void
    {
        EstimateStore::saveLine($item, $input + ['name' => 'Serveur', 'quantity' => '2', 'unit_price' => '50,00',
            'price_unit' => 'month', 'currency' => 'EUR', 'hours' => '', 'months' => '12']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function lines(CommonDBTM $item): array
    {
        return EstimateStore::lines((int) (EstimateStore::find($item)['id'] ?? 0));
    }

    protected static function tab(CommonDBTM $item): string
    {
        ob_start();
        $shown = Estimate::displayTabContentForItem($item);
        $html = (string) ob_get_clean();

        return $shown ? $html : '';
    }

    protected function refused(callable $operation): void
    {
        try {
            $operation();
        } catch (EstimateException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('Une opération impossible a été acceptée.');
    }

    protected function denied(CommonDBTM $item, int $right): void
    {
        try {
            Estimate::item($item::getType(), $item->getID(), $right);
        } catch (AccessDeniedHttpException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Accès accordé à tort.');
    }
}
