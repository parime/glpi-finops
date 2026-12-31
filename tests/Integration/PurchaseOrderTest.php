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

use Budget;
use CommonITILValidation;
use Computer;
use Entity;
use GlpiPlugin\Finops\BudgetMath;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\BudgetTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use GlpiPlugin\Finops\Install\PurchaseTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PurchaseAssets;
use GlpiPlugin\Finops\PurchaseBudget;
use GlpiPlugin\Finops\PurchaseEntries;
use GlpiPlugin\Finops\PurchaseException;
use GlpiPlugin\Finops\PurchaseMath;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\PurchasePage;
use GlpiPlugin\Finops\PurchaseReport;
use GlpiPlugin\Finops\PurchaseRequest;
use Infocom;
use Notification;
use NotificationTemplateTranslation;
use PHPUnit\Framework\TestCase;
use Session;
use Supplier;
use Ticket;

/**
 * Commandes imputées aux budgets (issue #140) dans la base de test : étapes, réceptions, factures, matériels,
 * demande d'achat, et surtout engagé, réalisé et disponible sans double compte. Données fictives, supprimées à la
 * fin. Aucun texte traduit comparé.
 */
final class PurchaseOrderTest extends TestCase
{
    private const PROVIDER = 'finops-test-purchase';
    private const TODAY = '2026-03-10';

    /** @var array<string, string> */
    private array $config = [];
    /** @var array<string, mixed> */
    private array $session = [];
    private int $entity = 0;
    private int $child = 0;
    private int $supplier = 0;
    /** @var list<array{0: \CommonDBTM, 1: int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        $this->session = $_SESSION['glpiactiveprofile'];
        Config::savePurchases(['purchase_orders' => '1']);
        \Config::setConfigurationValues('plugin:finops', ['native_currency' => 'EUR', 'reference_currency' => '']);
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = $this->make(new Entity(), ['name' => 'FinOps achats ' . $suffix, 'entities_id' => 0]);
        $this->child = $this->make(new Entity(), ['name' => 'Fille ' . $suffix, 'entities_id' => $this->entity]);
        Session::changeActiveEntities(0, true);
        $this->supplier = $this->make(new Supplier(), [
            'name' => 'Fournisseur ' . $suffix, 'entities_id' => $this->entity, 'is_recursive' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->session;
        $entities = [$this->entity, $this->child];
        $orders = array_column(iterator_to_array(
            $DB->request(['FROM' => PurchaseTables::ORDERS, 'WHERE' => ['entities_id' => $entities]]),
            false
        ), 'id');
        foreach ($orders as $id) {
            (new PurchaseOrder())->delete(['id' => $id], true);
        }
        $DB->delete(PurchaseTables::ORDERS, ['entities_id' => $entities]);
        $tables = [PurchaseTables::LINES, PurchaseTables::RECEIPTS, PurchaseTables::INVOICES, PurchaseTables::ITEMS];
        foreach ($tables as $t) {
            $DB->delete($t, ['plugin_finops_purchaseorders_id' => $orders ?: [0]]);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::IMPORTS, ['entities_id' => $entities]);
        $DB->delete(ExchangeRateTables::RATES, ['usage_month' => '2026-03', 'currency' => 'USD']);
        ClosedMonth::reopen($entities, '2026-02');
        foreach ([Computer::class, Ticket::class] as $itemtype) {
            foreach ($DB->request(['FROM' => $itemtype::getTable(), 'WHERE' => ['entities_id' => $entities]]) as $row) {
                (new $itemtype())->delete(['id' => $row['id']], true);
            }
        }
        foreach (array_reverse($this->created) as [$item, $id]) {
            $item->delete(['id' => $id], true);
        }
        \Config::setConfigurationValues('plugin:finops', $this->config);
        Session::changeActiveEntities(0, true);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function make(\CommonDBTM $item, array $input): int
    {
        $id = (int) $item->add($input);
        $this->assertGreaterThan(0, $id, $item::class);
        $this->created[] = [$item, $id];

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function coreBudget(array $input = []): Budget
    {
        $budget = new Budget();
        $this->make($budget, $input + ['name' => 'Enveloppe', 'value' => 10000, 'entities_id' => $this->entity,
            'is_recursive' => 1, 'begin_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $budget->getFromDB($budget->getID());

        return $budget;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function costBudget(array $input = []): CostBudget
    {
        $budget = new CostBudget();
        $this->make($budget, $input + ['name' => 'Budget achats', 'entities_id' => $this->entity, 'amount' => 1000,
            'currency' => 'EUR', 'period' => 'month', 'scope_type' => CostBudget::SCOPE_PROVIDER,
            'scope_value' => self::PROVIDER]);
        $budget->getFromDB($budget->getID());

        return $budget;
    }

    /**
     * Commande au brouillon avec une ligne : 5 ordinateurs à 100, taxe 20 %.
     *
     * @param array<string, mixed> $input
     */
    private function order(array $input = []): PurchaseOrder
    {
        $order = new PurchaseOrder();
        $id = (int) $order->add($input + ['name' => 'Portables', 'number' => 'BC-1', 'entities_id' => $this->entity,
            'suppliers_id' => $this->supplier, 'currency' => 'EUR', 'order_date' => '2026-03-02']);
        $this->assertGreaterThan(0, $id);
        PurchaseEntries::saveLine($order, ['name' => 'Portable', 'reference' => 'P14', 'itemtype' => Computer::class,
            'quantity' => '5', 'unit_price' => '100,00', 'tax_rate' => '20']);

        return $order;
    }

    private static function key(Budget|CostBudget $budget): string
    {
        return ($budget instanceof Budget ? PurchaseBudget::KEY_CORE : PurchaseBudget::KEY_FINOPS) . $budget->getID();
    }

    private static function line(PurchaseOrder $order): int
    {
        return (int) PurchaseReport::children(PurchaseTables::LINES, [$order->getID()])[$order->getID()][0]['id'];
    }

    private static function receive(PurchaseOrder $order, int $quantity): void
    {
        PurchaseEntries::receive($order, ['quantity' => [self::line($order) => (string) $quantity],
            'receipt_date' => '2026-03-05', 'delivery_number' => 'BL-7']);
    }

    private static function invoice(
        PurchaseOrder $order,
        string $net,
        string $date = '2026-03-08',
        string $n = 'F1'
    ): void {
        PurchaseEntries::invoice($order, ['number' => $n, 'invoice_date' => $date, 'net' => $net, 'tax' => '0']);
    }

    private function refused(callable $operation): void
    {
        try {
            $operation();
        } catch (PurchaseException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('Une opération impossible a été acceptée.');
    }

    /**
     * @param list<array{0: string, 1: float}> $days Date et montant.
     */
    private function import(array $days, string $tags = ''): void
    {
        $csv = "date,provider,account,service,resource,cost,currency,tags\n";
        foreach ($days as $index => [$date, $cost]) {
            $csv .= "$date," . self::PROVIDER . ",acct,Compute,vm-$index,$cost,EUR,$tags\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        (new CostImporter())->import($parsed, $this->entity, 'purchase-test.csv');
    }

    public function testTheCommittedAmountMovesToSpentAndIsNeverCountedTwice(): void
    {
        $budget = $this->coreBudget();
        $order = $this->order(['target' => self::key($budget)]);
        $figures = static fn (): array => array_intersect_key(
            PurchaseBudget::forCoreBudget($budget),
            array_flip(['committed', 'spent', 'available'])
        );
        $expect = static fn (float $committed, float $spent, float $available): array
            => ['committed' => $committed, 'spent' => $spent, 'available' => $available];
        $this->assertEquals($expect(0, 0, 10000), $figures(), 'un brouillon ne compte pas');

        $order->apply('approve');
        $this->assertEquals($expect(500, 0, 9500), $figures());
        $order->apply('send');
        self::receive($order, 2);
        $this->assertEquals($expect(500, 0, 9500), $figures(), 'une réception ne change pas le total');

        self::invoice($order, '200');
        $this->assertEquals($expect(300, 200, 9500), $figures());
        self::invoice($order, '350', '2026-03-09', 'F2');
        $this->assertEquals($expect(0, 550, 9450), $figures());
        $summary = PurchaseReport::summary($order->fields);
        $this->assertSame([PurchaseMath::BILL_OVER, 50.0], [$summary['billing'], $summary['gap']]);

        self::invoice($order, '-50', '2026-03-10', 'AV1');
        $order->apply('close');
        $this->assertEquals($expect(0, 500, 9500), $figures());
        $this->assertFalse($order->can($order->getID(), PURGE), 'une commande soldée ne se supprime pas');
        $order->apply('reopen');
        $this->assertSame(PurchaseMath::PARTIAL, PurchaseReport::summary($order->fields)['status']);
    }

    public function testAssetsCreatedOnReceiptAreCountedOnceWithTheirOrder(): void
    {
        $budget = $this->coreBudget();
        $order = $this->order(['target' => self::key($budget)]);
        $order->apply('approve');
        self::receive($order, 3);
        $receipt = PurchaseAssets::pending($order)[0];
        $this->assertSame([3, true], [$receipt['missing'], $receipt['can_create']]);
        foreach (
            [['count' => '4'], ['count' => '0'], ['count' => '1', 'serials' => "a\nb"],
                ['count' => '2', 'serials' => "a\na"], ['count' => '1', 'receipt' => 0]] as $wrong
        ) {
            $input = $wrong + ['receipt' => $receipt['id']];
            $this->refused(static fn (): array => PurchaseAssets::create($order, $input));
        }
        $serial = bin2hex(random_bytes(4));
        $result = PurchaseAssets::create($order, [
            'receipt' => $receipt['id'], 'count' => '2', 'name' => 'PC achat', 'serials' => "$serial\n",
        ]);
        $this->assertSame(['created' => 2, 'financial' => true], $result);
        $this->assertSame(1, PurchaseAssets::pending($order)[0]['missing']);
        $this->assertCount(2, PurchaseAssets::created($order));

        $computer = new Computer();
        $this->assertTrue($computer->getFromDBByCrit(['serial' => $serial]));
        $this->assertSame(['PC achat 1', $this->entity], [$computer->fields['name'], $computer->fields['entities_id']]);
        $infocom = new Infocom();
        $this->assertTrue($infocom->getFromDBforDevice(Computer::class, $computer->getID()));
        $this->assertSame(
            [$this->supplier, $budget->getID(), 'BC-1', 'BL-7', '2026-03-02', '2026-03-05', 100.0],
            [$infocom->fields['suppliers_id'], $infocom->fields['budgets_id'], $infocom->fields['order_number'],
                $infocom->fields['delivery_number'], $infocom->fields['order_date'], $infocom->fields['delivery_date'],
                (float) $infocom->fields['value']]
        );
        $this->refused(static fn () => PurchaseEntries::deleteReceipt($order, $receipt['id']));

        // Fiche saisie à la main avec le même numéro de commande, puis fiche sans rapport.
        foreach (['bc-1' => 100, 'AUTRE' => 70] as $number => $value) {
            $id = $this->make(new Computer(), ['name' => 'Saisi ' . $number, 'entities_id' => $this->entity]);
            $infocom = new Infocom();
            $fields = ['budgets_id' => $budget->getID(), 'value' => $value, 'order_number' => $number];
            $infocom->getFromDBforDevice(Computer::class, $id)
                ? $infocom->update(['id' => $infocom->getID()] + $fields)
                : $infocom->add(['itemtype' => Computer::class, 'items_id' => $id] + $fields);
        }
        $figures = PurchaseBudget::forCoreBudget($budget);
        $this->assertSame([500.0, 70.0, 9430.0], [$figures['committed'], $figures['native'], $figures['available']]);

        // Soldée sans facture : la valeur saisie dans GLPI reprend sa place.
        $order->apply('close');
        $figures = PurchaseBudget::forCoreBudget($budget);
        $this->assertSame([0.0, 370.0], [$figures['committed'], $figures['native']]);
    }

    public function testFinOpsBudgetPeriodAlertsAndOrdersAlreadyImported(): void
    {
        $this->import([['2026-03-01', 100.0], ['2026-03-10', 200.0]]);
        $budget = $this->costBudget();
        $before = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $this->assertSame([300.0, 0.0, 700.0], [$before['consumed'], $before['committed'], $before['remaining']]);

        $order = $this->order(['target' => self::key($budget)]);
        PurchaseEntries::saveLine($order, ['name' => 'Service', 'quantity' => '1', 'unit_price' => '300']);
        $order->apply('approve');
        $values = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $this->assertSame([800.0, -100.0], [$values['committed'], $values['remaining']]);
        $this->assertSame(BudgetMath::STATUS_COMMITTED, $values['status']);
        $this->assertSame([30, 110], [$values['ratio'], $values['engaged_ratio']]);
        $result = BudgetMonitor::check(['id' => $budget->getID()], self::TODAY, false);
        $this->assertSame(['checked' => 1, 'alerts' => 2], $result);
        $this->assertSame(1, countElementsInTable(BudgetTables::ALERTS, [
            'plugin_finops_costbudgets_id' => $budget->getID(), 'level' => BudgetMath::LEVEL_COMMITTED,
        ]));
        $figures = PurchaseBudget::forCostBudget($budget, self::TODAY);
        $this->assertSame(['2026-03', 300.0], [$figures['period'], $figures['spent']]);

        // Une facture d'avril sort de l'engagé de mars et entre dans le réalisé d'avril.
        self::invoice($order, '300', '2026-04-02');
        $march = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $april = BudgetMonitor::evaluate($budget->fields, '2026-04-10');
        $this->assertSame([300.0, 500.0], [$march['consumed'], $march['committed']]);
        $this->assertSame([300.0, 500.0], [$april['consumed'], $april['committed']]);
        // Avant la date de la commande, rien.
        $this->assertSame(0.0, BudgetMonitor::evaluate($budget->fields, '2026-02-10')['committed']);

        // Déjà dans les coûts importés : jamais comptée une seconde fois.
        $imported = $this->order(['target' => self::key($budget), 'is_imported' => '1']);
        $imported->apply('approve');
        $this->assertSame(500.0, BudgetMonitor::evaluate($budget->fields, self::TODAY)['committed']);

        // Fonction désactivée : le budget ne connaît plus que les coûts importés.
        Config::savePurchases([]);
        $this->assertSame($before, BudgetMonitor::evaluate($budget->fields, self::TODAY));
        $this->assertFalse(PurchaseOrder::canView());
        $this->assertSame([], PurchaseReport::rows());
    }

    public function testImportedCostsOfOverlappingBudgetsAreCountedOnce(): void
    {
        $this->import([['2026-03-01', 100.0], ['2025-12-31', 999.0]], 'env=prod');
        $core = $this->coreBudget();
        $this->costBudget(['budgets_id' => $core->getID()]);
        $finops = $this->costBudget(['budgets_id' => $core->getID(), 'scope_type' => CostBudget::SCOPE_ENTITY]);
        $imported = static fn (): float => PurchaseBudget::forCoreBudget($core)['imported'];
        $this->assertSame(100.0, $imported());
        $this->costBudget(['budgets_id' => $core->getID(), 'scope_type' => CostBudget::SCOPE_TAG,
            'scope_value' => 'env=prod', 'is_recursive' => 1]);
        $this->assertSame(100.0, $imported(), 'budget par étiquette');

        // La commande d'un budget FinOps rattaché pèse aussi sur l'enveloppe de GLPI.
        $order = $this->order(['target' => self::key($finops)]);
        $order->apply('approve');
        $figures = PurchaseBudget::forCoreBudget($core);
        $this->assertSame([500.0, 9400.0], [$figures['committed'], $figures['available']]);
    }

    public function testOtherCurrencyIsConvertedWithTheMonthlyRateOrReported(): void
    {
        $budget = $this->costBudget();
        $order = $this->order(['target' => self::key($budget), 'currency' => 'usd']);
        $order->apply('approve');
        $values = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $this->assertSame(0.0, $values['committed']);
        $this->assertSame([['currency' => 'USD', 'amount' => 500.0]], $values['uncounted']);

        \Config::setConfigurationValues('plugin:finops', ['reference_currency' => 'EUR']);
        $values = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $this->assertSame([['currency' => 'USD', 'amount' => 500.0]], $values['uncounted'], 'taux absent');
        ExchangeRate::save('2026-03', 'USD', '0.9');
        $values = BudgetMonitor::evaluate($budget->fields, self::TODAY);
        $this->assertSame([450.0, []], [$values['committed'], $values['uncounted']]);
    }

    public function testClosedMonthKeepsItsInvoices(): void
    {
        $order = $this->order(['order_date' => '2026-02-01']);
        $order->apply('approve');
        self::invoice($order, '100', '2026-02-10');
        ClosedMonth::close([$this->entity], '2026-02', 0, 0, '2026-03-01 00:00:00');
        $this->refused(static fn () => self::invoice($order, '50', '2026-02-20', 'F2'));
        $rows = PurchaseReport::children(PurchaseTables::INVOICES, [$order->getID()])[$order->getID()];
        $this->refused(static fn () => PurchaseEntries::deleteInvoice($order, (int) $rows[0]['id']));
        self::invoice($order, '50', '2026-03-20', 'F2');
        ClosedMonth::reopen([$this->entity], '2026-02');
        PurchaseEntries::deleteInvoice($order, (int) $rows[0]['id']);
        $this->assertSame(50.0, PurchaseReport::summary($order->fields)['invoiced']);
    }

    public function testTheContentIsFrozenOnceApproved(): void
    {
        $order = $this->order();
        $line = self::line($order);
        PurchaseEntries::saveLine($order, ['name' => 'Portable 14', 'quantity' => '4', 'unit_price' => '100',
            'tax_rate' => '', 'itemtype' => 'Inconnu'], $line);
        $this->assertSame(400.0, PurchaseReport::summary($order->fields)['amount']);
        foreach (
            [['name' => ''], ['quantity' => '0'], ['quantity' => '1.5'], ['unit_price' => '-1'], ['unit_price' => 'x'],
                ['tax_rate' => '101'], ['quantity' => '1000000', 'unit_price' => '999999999']] as $wrong
        ) {
            $this->refused(static fn () => PurchaseEntries::saveLine(
                $order,
                $wrong + ['name' => 'x', 'quantity' => '1', 'unit_price' => '1', 'tax_rate' => '20']
            ));
        }
        $this->refused(static fn () => PurchaseEntries::deleteLine($order, $line + 9999));
        $this->refused(static fn () => self::receive($order, 1));
        $this->refused(static fn () => self::invoice($order, '10'));
        $this->refused(static fn () => $order->apply('close'));
        $this->refused(static fn () => $order->apply('inconnu'));

        $order->apply('approve');
        $this->refused(static fn () => PurchaseEntries::deleteLine($order, $line));
        // Ni le formulaire ni l'API ne changent l'étape, le fournisseur ou le budget.
        $order->update(['id' => $order->getID(), 'state' => 'closed', 'suppliers_id' => 0, 'number' => 'BC-2']);
        $order->getFromDB($order->getID());
        $this->assertSame(
            [PurchaseMath::APPROVED, $this->supplier, 'BC-2'],
            [$order->fields['state'], $order->fields['suppliers_id'], $order->fields['number']]
        );
        foreach (['', '99', '-1'] as $quantity) {
            $this->refused(static fn (): int => PurchaseEntries::receive(
                $order,
                ['quantity' => [$line => $quantity], 'receipt_date' => '2026-03-05']
            ));
        }
        $this->refused(static fn (): int => PurchaseEntries::receive(
            $order,
            ['quantity' => [$line => '1'], 'receipt_date' => '']
        ));
        self::receive($order, 1);
        $this->refused(static fn () => $order->apply('cancel'));
        $receipt = PurchaseReport::children(PurchaseTables::RECEIPTS, [$order->getID()])[$order->getID()][0];
        PurchaseEntries::deleteReceipt($order, (int) $receipt['id']);
        self::invoice($order, '10');
        foreach ([['F1', '10'], ['', '10'], ['F3', ''], ['F3', '0']] as [$number, $net]) {
            $this->refused(static fn () => self::invoice($order, $net, '2026-03-08', $number));
        }
    }

    public function testOnlyABudgetAndASupplierOfTheEntityAreAccepted(): void
    {
        $order = $this->order();
        $elsewhere = $this->costBudget(['entities_id' => 0]);
        $supplier = $this->make(new Supplier(), ['name' => 'Ailleurs', 'entities_id' => $this->child]);
        $id = $order->getID();
        $this->assertFalse($order->update(['id' => $id, 'target' => self::key($elsewhere)]));
        $this->assertFalse($order->update(['id' => $id, 'target' => 'core_99999999']));
        $this->assertFalse($order->update(['id' => $id, 'suppliers_id' => $supplier]));
        $this->assertFalse($order->update(['id' => $id, 'name' => ' ']));
        $this->assertFalse((new PurchaseOrder())->add(['entities_id' => $this->entity]));

        $recursive = $this->coreBudget();
        $own = $this->costBudget();
        $inChild = $this->order(['entities_id' => $this->child, 'target' => self::key($recursive)]);
        $this->assertSame($recursive->getID(), $inChild->fields['budgets_id']);
        $choices = PurchaseBudget::choices($this->child);
        $keys = array_merge(...array_map(static fn ($group): array => (array) $group, array_values($choices)));
        $this->assertArrayHasKey(self::key($recursive), $keys);
        $this->assertArrayNotHasKey(self::key($own), $keys);

        // Budget supprimé : la commande reste, sans budget.
        PurchaseOrder::forgetBudget($recursive);
        $inChild->getFromDB($inChild->getID());
        $this->assertSame(0, $inChild->fields['budgets_id']);
        $order->update(['id' => $id, 'target' => self::key($own)]);
        $own->delete(['id' => $own->getID()], true);
        $order->getFromDB($id);
        $this->assertSame(0, $order->fields['plugin_finops_costbudgets_id']);
    }

    public function testPurchaseRequestMustBeGrantedForTheAmount(): void
    {
        global $DB;

        $order = $this->order();
        Config::savePurchases(['purchase_orders' => '1', 'purchase_request' => '1']);
        $this->refused(static fn () => $order->apply('approve'));
        $ticket = PurchaseRequest::create($order);
        $order->getFromDB($order->getID());
        $request = PurchaseRequest::of($order->fields);
        $this->assertSame([PurchaseRequest::TO_ASK, 500.0], [$request['state'], $request['amount']]);
        $this->refused(static fn (): int => PurchaseRequest::create($order));
        $validation = static function (int $status) use ($DB, $ticket, $order): string {
            $DB->update(Ticket::getTable(), ['global_validation' => $status], ['id' => $ticket]);

            return PurchaseRequest::of($order->fields)['state'];
        };
        $this->assertSame(PurchaseRequest::WAITING, $validation(CommonITILValidation::WAITING));
        $this->refused(static fn () => $order->apply('approve'));
        $this->assertSame(PurchaseRequest::REFUSED, $validation(CommonITILValidation::REFUSED));
        $this->refused(static fn () => $order->apply('approve'));
        $this->assertSame(PurchaseRequest::GRANTED, $validation(CommonITILValidation::ACCEPTED));

        // Montant augmenté après l'accord : nouvelle demande ; la devise ne change plus.
        PurchaseEntries::saveLine($order, ['name' => 'Option', 'quantity' => '1', 'unit_price' => '1']);
        $this->refused(static fn () => $order->apply('approve'));
        $this->assertTrue(PurchaseRequest::canAsk(PurchaseRequest::of($order->fields), 501.0));
        $order->update(['id' => $order->getID(), 'currency' => 'USD']);
        $this->assertSame('EUR', $order->fields['currency']);
        $lines = PurchaseReport::children(PurchaseTables::LINES, [$order->getID()])[$order->getID()];
        PurchaseEntries::deleteLine($order, (int) $lines[1]['id']);
        $order->apply('approve');
        $this->assertSame(PurchaseMath::APPROVED, $order->fields['state']);

        (new Ticket())->delete(['id' => $ticket], true);
        $this->assertSame(PurchaseRequest::MISSING, PurchaseRequest::of($order->fields)['state']);
    }

    public function testListFiltersAndExports(): void
    {
        $budget = $this->costBudget();
        $order = $this->order(['target' => self::key($budget), 'expected_date' => '2026-03-04']);
        $order->apply('approve');
        self::receive($order, 2);
        self::invoice($order, '120.5');
        $this->order(['name' => '=Brouillon', 'number' => 'BC-9']);
        Session::changeActiveEntities($this->entity, false);

        $names = static fn (array $filters): array => array_column(PurchaseReport::rows($filters, self::TODAY), 'name');
        $this->assertCount(2, $names([]));
        foreach (
            [['status' => 'open'], ['status' => 'late'], ['status' => PurchaseMath::PARTIAL], ['search' => 'bc-1'],
                ['target' => self::key($budget)]] as $filters
        ) {
            $this->assertSame(['Portables'], $names($filters), (string) json_encode($filters));
        }
        $this->assertCount(2, $names(['supplier' => $this->supplier, 'status' => 'inconnu', 'target' => 'x']));
        $this->assertCount(1, PurchaseBudget::overview(PurchaseReport::rows()));

        $format = ['csv_separator' => 'semicolon', 'csv_decimal' => 'point', 'csv_encoding' => 'utf-8'];
        Config::save($format + Config::load());
        $csv = static fn (string $kind): string => PurchaseReport::csv(PurchaseReport::rows(), $kind);
        $orders = $csv(PurchaseReport::EXPORT_ORDERS);
        $this->assertStringContainsString(';500.00;100.00;600.00;500.00;120.50;379.50;-379.50;', $orders);
        $this->assertStringContainsString("'=Brouillon", $orders);
        $this->assertStringContainsString(';P14;5;2;3;EUR;100.00;20.00;500.00', $csv(PurchaseReport::EXPORT_LINES));
        $invoices = $csv(PurchaseReport::EXPORT_INVOICES);
        $this->assertStringContainsString(';F1;2026-03-08;EUR;120.50;0.00;120.50', $invoices);

        // Sans accès à l'entité, plus rien.
        Session::changeActiveEntities($this->child, false);
        $this->assertSame([], PurchaseReport::rows());
        $this->assertFalse($order->can($order->getID(), READ));
    }

    public function testRightsOfTheProfile(): void
    {
        $order = $this->order(['target' => self::key($this->coreBudget())]);
        $order->apply('approve');
        self::receive($order, 1);
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $_SESSION['glpiactiveprofile']['computer'] = READ;
        $_SESSION['glpiactiveprofile']['budget'] = 0;
        $_SESSION['glpiactiveprofile']['ticket'] = 0;
        $id = $order->getID();
        $this->assertTrue($order->can($id, READ));
        $this->assertFalse($order->can($id, UPDATE));
        $this->assertFalse($order->can($id, PURGE));
        $this->assertNull(PurchaseBudget::ofOrder($order->fields)['figures'], 'budget de GLPI illisible');
        $this->assertFalse(PurchaseAssets::pending($order)[0]['can_create']);
        $receipt = PurchaseAssets::pending($order)[0]['id'];
        $this->refused(static fn (): array => PurchaseAssets::create($order, ['receipt' => $receipt, 'count' => '1']));
        $this->refused(static fn (): int => PurchaseRequest::create($order));

        // Matériel permis, informations financières refusées : fiche créée sans elles.
        $_SESSION['glpiactiveprofile']['computer'] = READ | CREATE;
        $_SESSION['glpiactiveprofile']['infocom'] = 0;
        $result = PurchaseAssets::create($order, ['receipt' => $receipt, 'count' => '1']);
        $this->assertSame(['created' => 1, 'financial' => false], $result);
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $this->assertFalse(PurchaseOrder::canView());
    }

    /** Réception : la quantité restante est proposée, jamais enregistrée sans l'envoi du formulaire. */
    public function testReceiptsOfferWhatIsLeft(): void
    {
        $order = $this->order(['target' => self::key($this->coreBudget())]);
        PurchaseEntries::saveLine($order, ['name' => 'Station', 'quantity' => '4', 'unit_price' => '10']);
        $order->apply('approve');
        $lines = static fn (): array => array_column(PurchaseReport::lines(
            PurchaseReport::children(PurchaseTables::LINES, [$order->getID()])[$order->getID()] ?? [],
            PurchaseReport::children(PurchaseTables::RECEIPTS, [$order->getID()])[$order->getID()] ?? []
        ), 'remaining', 'id');
        $offered = static function () use ($order): array {
            ob_start();
            PurchasePage::receipts($order);
            preg_match_all(
                '/name="quantity\[(\d+)\]" min="0" max="(\d+)" step="1"\s+value="(\d*)"/',
                (string) ob_get_clean(),
                $found
            );

            return [array_combine($found[1], $found[2]), array_combine($found[1], $found[3])];
        };
        $before = $lines();
        $this->assertCount(2, $before);
        $this->assertEquals([$before, $before], $offered());
        $this->assertSame($before, $lines(), 'afficher la page n\'enregistre rien');

        // Réception partielle : la seconde ligne garde tout, la première ce qui manque.
        [$first, $second] = array_keys($before);
        PurchaseEntries::receive($order, [
            'receipt_date' => self::TODAY, 'quantity' => [$first => '2', $second => '0'],
        ]);
        $left = [$first => $before[$first] - 2, $second => $before[$second]];
        $this->assertEquals([$left, $left], $offered());

        // Le reste reçu : plus rien n'est proposé.
        PurchaseEntries::receive($order, ['receipt_date' => self::TODAY, 'quantity' => array_map('strval', $left)]);
        $this->assertSame([[], []], $offered());
    }

    public function testScreensAndTabs(): void
    {
        $budget = $this->coreBudget();
        $order = $this->order(['target' => self::key($budget), 'name' => '<b>Piège</b>']);
        $render = static function (callable $display): string {
            ob_start();
            $display();

            return (string) ob_get_clean();
        };
        $form = static fn (): string => $render(static fn () => $order->showForm($order->getID()));
        $this->assertStringContainsString('name="save_line"', $form());
        $this->assertStringContainsString('value="approve"', $form());
        $this->assertStringNotContainsString('<b>Piège</b>', $form());
        $this->assertStringContainsString(
            'name="add"',
            $render(static fn () => PurchasePage::order(new PurchaseOrder(), 0, ['entities_id' => 0]))
        );
        $this->assertSame('', $order->getTabNameForItem($order), 'pas de réception au brouillon');
        PurchaseEntries::saveLine($order, ['name' => 'Appels', 'quantity' => '1000', 'unit_price' => '0,0125']);
        $this->assertStringContainsString('value="0.0125"', $form(), 'prix unitaire arrondi dans le formulaire');
        $this->assertStringContainsString('value="100.00"', $form());

        $order->apply('approve');
        self::receive($order, 5);
        self::invoice($order, '600');
        $this->assertCount(2, (array) $order->getTabNameForItem($order));
        $tab = static fn (\CommonGLPI $item, int $n): string
            => $render(static fn () => PurchaseOrder::displayTabContentForItem($item, $n));
        $this->assertStringContainsString('name="create_assets"', $tab($order, 1));
        $this->assertStringContainsString('name="delete_invoice"', $tab($order, 2));
        $this->assertStringNotContainsString('name="save_line"', $form());
        $supplier = new Supplier();
        $supplier->getFromDB($this->supplier);
        $this->assertNotSame('', $order->getTabNameForItem($supplier));
        $this->assertStringContainsString('BC-1', $tab($supplier, 1));
        $core = $render(static fn () => CostBudget::displayTabContentForItem($budget));
        $this->assertStringContainsString('BC-1', $core);
        $this->assertFalse(PurchaseOrder::displayTabContentForItem(new \Contact()));
        $this->assertNotEmpty($order->defineTabs());
        $this->assertNotEmpty($order->rawSearchOptions());

        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $this->assertSame('', $order->getTabNameForItem($order));
        $this->assertSame('', $tab($order, 1));
    }

    public function testUpgradeAddsTheAlertOnlyOnce(): void
    {
        global $DB;

        $where = ['itemtype' => CostBudget::class, 'event' => BudgetMonitor::EVENT_COMMITTED];
        $count = static fn (): int => countElementsInTable(Notification::getTable(), $where);
        $this->assertSame(1, $count());
        // Comme avant la mise à jour : ni la notification, ni le montant engagé dans le modèle.
        foreach ($DB->request(['FROM' => Notification::getTable(), 'WHERE' => $where]) as $row) {
            (new Notification())->delete(['id' => $row['id']], true);
        }
        BudgetTables::addCommittedAlert();
        BudgetTables::addCommittedAlert();
        $this->assertSame(1, $count());
        $this->assertGreaterThan(0, countElementsInTable(NotificationTemplateTranslation::getTable(), [
            'content_text' => ['LIKE', '%##budget.committed##%'],
        ]));
    }
}
