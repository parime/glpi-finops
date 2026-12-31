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
use Change;
use Change_Item;
use CommonDBTM;
use Computer;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimateActual;
use GlpiPlugin\Finops\EstimateException;
use GlpiPlugin\Finops\EstimatePage;
use GlpiPlugin\Finops\EstimateStore;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\EstimateTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Pricing\InfracostFile;
use GlpiPlugin\Finops\Pricing\PriceException;
use GlpiPlugin\Finops\PurchaseBudget;
use GlpiPlugin\Finops\Resource;
use GlpiPlugin\Finops\Tests\Fake\FakeRetailPrices;
use GlpiPlugin\Finops\Tests\Fake\InfracostSamples;
use GlpiPlugin\Finops\VirtPlatform;
use Item_Ticket;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;

/**
 * Estimations avant déploiement (issue #170) dans la base de test : droits et entités, totaux, budget, imports, prix
 * publics et coût réel. Données fictives, supprimées à la fin. Aucun texte traduit comparé.
 */
final class EstimateTest extends TestCase
{
    private const PROVIDER = 'finops-test-estimate';
    private const SEARCH = ['region' => 'westeurope', 'sku' => 'Standard_D2s_v5', 'currency' => 'EUR'];

    /** @var array<string, string> */
    private array $config = [];
    /** @var array<string, mixed> */
    private array $session = [];
    private int $entity = 0;
    private int $other = 0;
    /** @var list<array{0: CommonDBTM, 1: int}> */
    private array $created = [];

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
    private function make(CommonDBTM $item, array $input): int
    {
        $id = (int) $item->add($input);
        $this->assertGreaterThan(0, $id, $item::class);
        $this->created[] = [$item, $id];
        $item->getFromDB($id);

        return $id;
    }

    private function ticket(int $entity = 0): Ticket
    {
        $ticket = new Ticket();
        $this->make($ticket, ['name' => 'Nouvelle VM', 'content' => 'Besoin',
            'entities_id' => $entity ?: $this->entity]);

        return $ticket;
    }

    private function change(): Change
    {
        $change = new Change();
        $this->make($change, ['name' => 'Migration', 'content' => 'Plan', 'entities_id' => $this->entity]);

        return $change;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function line(CommonDBTM $item, array $input = []): void
    {
        EstimateStore::saveLine($item, $input + ['name' => 'Serveur', 'quantity' => '2', 'unit_price' => '50,00',
            'price_unit' => 'month', 'currency' => 'EUR', 'hours' => '', 'months' => '12']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function lines(CommonDBTM $item): array
    {
        return EstimateStore::lines((int) (EstimateStore::find($item)['id'] ?? 0));
    }

    /**
     * @return array<string, mixed>
     */
    private function search(CommonDBTM $item): array
    {
        $search = EstimateStore::lastSearch($item);
        $this->assertNotNull($search);

        return $search;
    }

    private static function tab(CommonDBTM $item): string
    {
        ob_start();
        $shown = Estimate::displayTabContentForItem($item);
        $html = (string) ob_get_clean();

        return $shown ? $html : '';
    }

    private function refused(callable $operation): void
    {
        try {
            $operation();
        } catch (EstimateException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('Une opération impossible a été acceptée.');
    }

    private function denied(CommonDBTM $item, int $right): void
    {
        try {
            Estimate::item($item::getType(), $item->getID(), $right);
        } catch (AccessDeniedHttpException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Accès accordé à tort.');
    }

    public function testATicketAndAChangeGetTheirTotals(): void
    {
        foreach ([$this->ticket(), $this->change()] as $item) {
            self::line($item);
            self::line($item, ['name' => 'Horaire', 'quantity' => '1', 'unit_price' => '0.1', 'price_unit' => 'hour',
                'hours' => '200', 'months' => '3']);
            $summary = EstimatePage::summary(self::lines($item));
            $this->assertSame('EUR', $summary['currency']);
            $this->assertEqualsWithDelta(120.0, $summary['month']['total'], 0.001);
            $this->assertEqualsWithDelta(1260.0, $summary['year']['total'], 0.001);

            $html = self::tab($item);
            $this->assertStringContainsString('1 260.00', $html);
            $this->assertStringContainsString('Horaire', $html);
            $this->assertNotSame('', (new Estimate())->getTabNameForItem($item));
        }
    }

    public function testAnEstimateOfAnotherEntityNeverAppears(): void
    {
        $mine = $this->ticket();
        $theirs = $this->ticket($this->other);
        self::line($mine, ['name' => 'Ressource visible']);
        self::line($theirs, ['name' => 'Ressource cachee']);

        Session::changeActiveEntities($this->entity, false);
        $this->assertSame('', self::tab($theirs));
        $this->denied($theirs, READ);
        $this->denied($theirs, UPDATE);
        $html = self::tab($mine);
        $this->assertStringContainsString('Ressource visible', $html);
        $this->assertStringNotContainsString('Ressource cachee', $html);

        // La ligne d'une autre estimation ne se modifie ni ne se retire en passant par la sienne.
        $id = self::lines($theirs)[0]['id'];
        $this->refused(static fn () => EstimateStore::deleteLine($mine, $id));
        $this->refused(static fn () => self::saveOver($mine, $id));
        $this->assertSame('Ressource cachee', self::lines($theirs)[0]['name']);
        $this->assertCount(1, self::lines($mine));
    }

    private static function saveOver(CommonDBTM $item, int $id): void
    {
        EstimateStore::saveLine($item, ['name' => 'Volee', 'unit_price' => '1', 'currency' => 'EUR'], $id);
    }

    public function testRightsFollowTheTicketAndFinops(): void
    {
        $ticket = $this->ticket();
        self::line($ticket);

        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertSame($ticket->getID(), Estimate::item('Ticket', $ticket->getID(), READ)->getID());
        $this->denied($ticket, UPDATE);
        $this->assertStringNotContainsString('name="save_line"', self::tab($ticket));

        // Droit d'écrire dans FinOps, mais seulement de lire le ticket.
        $_SESSION['glpiactiveprofile'] = [Menu::RIGHTNAME => READ | UPDATE, 'ticket' => Ticket::READALL]
            + $this->session;
        $this->assertFalse(Estimate::canEdit($ticket));
        $this->denied($ticket, UPDATE);

        $_SESSION['glpiactiveprofile'] = [Menu::RIGHTNAME => 0] + $this->session;
        $this->denied($ticket, READ);
        $this->assertSame('', self::tab($ticket));

        $_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk'] + $this->session;
        $this->denied($ticket, READ);
        $this->assertSame('', (new Estimate())->getTabNameForItem($ticket));

        $_SESSION['glpiactiveprofile'] = $this->session;
        $this->denied(new Computer(), READ);
        Config::saveEstimates([]);
        $this->assertFalse(Estimate::azureEnabled());
        $this->denied($ticket, READ);
        $this->assertSame('', self::tab($ticket));
    }

    public function testTheBudgetIsComparedAndNeverChanged(): void
    {
        $ticket = $this->ticket();
        self::line($ticket);
        $core = new Budget();
        $this->make($core, ['name' => 'Enveloppe', 'value' => 1000, 'entities_id' => $this->entity,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31')]);
        $monthly = new CostBudget();
        $this->make($monthly, ['name' => 'Cloud', 'entities_id' => $this->entity, 'amount' => 1000,
            'currency' => 'EUR', 'period' => 'month', 'scope_type' => CostBudget::SCOPE_PROVIDER,
            'scope_value' => self::PROVIDER]);
        $foreign = new Budget();
        $this->make($foreign, ['name' => 'Ailleurs', 'value' => 1, 'entities_id' => $this->other]);

        $before = PurchaseBudget::forCoreBudget($core);
        EstimateStore::setBudget($ticket, PurchaseBudget::KEY_CORE . $core->getID());
        $this->assertStringContainsString('-200.00 EUR', self::tab($ticket), '12 mois à 100 pour 1000');
        EstimateStore::setBudget($ticket, PurchaseBudget::KEY_FINOPS . $monthly->getID());
        $this->assertStringContainsString('900.00 EUR', self::tab($ticket), 'un seul mois à 100 pour 1000');
        $this->assertSame($before, PurchaseBudget::forCoreBudget($core), 'ni réalisé, ni engagé');
        $this->assertSame(0.0, PurchaseBudget::forCostBudget($monthly)['committed']);

        $this->refused(static fn () => EstimateStore::setBudget($ticket, 'core_' . $foreign->getID()));
        $this->refused(static fn () => EstimateStore::setBudget($ticket, 'core_999999'));

        $monthly->delete(['id' => $monthly->getID()], true);
        $this->assertSame(0, (int) EstimateStore::find($ticket)['plugin_finops_costbudgets_id']);
        EstimateStore::setBudget($ticket, '');
        $this->assertSame(0, (int) EstimateStore::find($ticket)['budgets_id']);
    }

    public function testAnotherCurrencyIsConvertedOnlyWithAKnownRate(): void
    {
        global $DB;

        $ticket = $this->ticket();
        self::line($ticket);
        self::line($ticket, ['currency' => 'USD', 'quantity' => '1', 'unit_price' => '10']);
        \Config::setConfigurationValues('plugin:finops', ['reference_currency' => 'EUR']);
        $month = EstimatePage::summary(self::lines($ticket))['month'];
        $this->assertEqualsWithDelta(100.0, $month['total'], 0.001);
        $this->assertEquals([['currency' => 'USD', 'amount' => 10.0]], $month['uncounted']);

        $DB->insert(ExchangeRateTables::RATES, ['usage_month' => date('Y-m'), 'currency' => 'USD',
            'reference_currency' => 'EUR', 'rate' => '0.9']);
        $month = EstimatePage::summary(self::lines($ticket))['month'];
        $this->assertEqualsWithDelta(109.0, $month['total'], 0.001);
        $this->assertSame([], $month['uncounted']);
    }

    public function testWrongValuesAreRefused(): void
    {
        $ticket = $this->ticket();
        $wrong = [['name' => ''], ['quantity' => '0'], ['quantity' => 'x'], ['unit_price' => ''],
            ['unit_price' => '-1'], ['currency' => 'E'], ['hours' => '800'], ['months' => '1.5'], ['months' => '0']];
        foreach ($wrong as $input) {
            $this->refused(static fn () => self::line($ticket, $input));
        }
        $this->assertSame([], self::lines($ticket));
        $this->assertNotSame('', self::tab($ticket));
    }

    public function testAnInfracostFileReplacesItsOwnLinesOnly(): void
    {
        $change = $this->change();
        self::line($change, ['name' => 'Saisie']);
        $content = InfracostSamples::breakdown();
        $result = EstimateStore::importInfracost($change, $content, InfracostFile::MODE_ALL);
        $this->assertSame(['lines' => 3, 'free' => 1, 'unsupported' => 2], $result);
        $this->assertCount(4, self::lines($change));
        $html = self::tab($change);
        $this->assertStringContainsString('aws_instance.web_app', $html);
        $this->assertStringNotContainsString('personne@example.org', $html);

        EstimateStore::importInfracost($change, $content, InfracostFile::MODE_CHANGE);
        $lines = self::lines($change);
        $this->assertSame(['Saisie', 'aws_instance.web_app', 'aws_instance.old'], array_column($lines, 'name'));
        $this->assertSame('2026-03-02', $lines[1]['price_date']);

        // Quantité modifiée : le prix, même négatif, garde sa provenance ; prix modifié : il devient saisi.
        $old = ['name' => 'aws_instance.old', 'unit_price' => '-42.50', 'price_unit' => 'month', 'currency' => 'USD'];
        EstimateStore::saveLine($change, ['quantity' => '2'] + $old, $lines[2]['id']);
        $this->assertSame([2.0, -42.5, 'infracost'], [self::lines($change)[2]['quantity'],
            self::lines($change)[2]['unit_price'], self::lines($change)[2]['source']]);
        EstimateStore::saveLine($change, ['unit_price' => '7'] + $old, $lines[2]['id']);
        $this->assertSame(['manual', ''], [self::lines($change)[2]['source'], self::lines($change)[2]['price_date']]);

        $kept = self::lines($change);
        foreach (['{', '<?php echo 1;', '{"version":"0.2","currency":"EUR","projects":[]}'] as $bad) {
            $this->refused(static fn () => EstimateStore::importInfracost($change, $bad, 'breakdown'));
        }
        $this->assertSame($kept, self::lines($change));
        EstimateStore::deleteLine($change, $kept[0]['id']);
        $this->assertCount(2, self::lines($change));
    }

    public function testAnUnknownPriceStaysUnknownUntilItIsEntered(): void
    {
        $change = $this->change();
        EstimateStore::importInfracost($change, InfracostSamples::breakdown(), InfracostFile::MODE_ALL);
        $line = self::lines($change)[1];
        $this->assertNull($line['unit_price']);
        $input = ['name' => $line['name'], 'unit_price' => '', 'price_unit' => 'month', 'currency' => 'USD'];
        EstimateStore::saveLine($change, $input, $line['id']);
        $this->assertNull(self::lines($change)[1]['unit_price']);
        EstimateStore::saveLine($change, ['unit_price' => '3'] + $input, $line['id']);
        $this->assertSame(3.0, self::lines($change)[1]['unit_price']);
    }

    public function testAnAzurePriceIsReadOnceAndAddedFromTheServerCopy(): void
    {
        $ticket = $this->ticket();
        $fake = new FakeRetailPrices();
        $this->assertNull(EstimateStore::lastSearch($ticket));
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(2, EstimateStore::searchAzure($ticket, self::SEARCH, $fake));
        }
        $this->assertCount(1, $fake->requests, 'la réponse du jour est reprise');
        $search = $this->search($ticket);
        $this->assertTrue($search['fresh']);
        $this->assertNull(EstimateStore::lastSearch($this->ticket()), 'une recherche reste sur son ticket');
        $this->assertStringContainsString('Virtual Machines Dsv5 Series', self::tab($ticket));

        EstimateStore::addFromAzure($ticket, [
            'offer' => $search['offers'][0]['key'], 'unit_price' => '0', 'quantity' => '2',
        ]);
        $line = self::lines($ticket)[0];
        $this->assertSame(['azure', 0.1, 'hour', 2.0, 730.0], [
            $line['source'], $line['unit_price'], $line['price_unit'], $line['quantity'], $line['hours'],
        ]);
        $this->assertSame(date('Y-m-d'), $line['price_date']);
        $this->refused(static fn () => EstimateStore::addFromAzure($ticket, ['offer' => 'inconnue']));

        $fake->items = [FakeRetailPrices::item(['unitOfMeasure' => '10K', 'armSkuName' => 'Autre'])];
        EstimateStore::searchAzure($ticket, ['sku' => 'Autre'] + self::SEARCH, $fake);
        $key = $this->search($ticket)['offers'][0]['key'];
        $this->refused(static fn () => EstimateStore::addFromAzure($ticket, ['offer' => $key]));
        $this->assertSame(0, EstimateStore::searchAzure($ticket, ['sku' => 'Inconnu'] + self::SEARCH, $fake));
        $this->assertStringContainsString('Inconnu', self::tab($ticket));

        $calls = count($fake->requests);
        try {
            EstimateStore::searchAzure($ticket, ['region' => "x' or 1"] + self::SEARCH, $fake);
            $this->fail('Recherche invalide acceptée.');
        } catch (PriceException $e) {
            $this->assertSame(PriceException::R_QUERY, $e->reason);
        }
        $this->assertCount($calls, $fake->requests);
    }

    public function testAnOldPriceIsReadAgain(): void
    {
        global $DB;

        $ticket = $this->ticket();
        $fake = new FakeRetailPrices();
        EstimateStore::searchAzure($ticket, self::SEARCH, $fake);
        $DB->update(EstimateTables::PRICES, ['date_creation' => date('Y-m-d H:i:s', time() - 2 * DAY_TIMESTAMP)], [
            new \Glpi\DBAL\QueryExpression('true'),
        ]);
        $this->assertFalse($this->search($ticket)['fresh']);
        EstimateStore::searchAzure($ticket, self::SEARCH, $fake);
        $this->assertCount(2, $fake->requests);
        $this->assertTrue($this->search($ticket)['fresh']);
    }

    public function testTheOnPremisesPriceListIsReused(): void
    {
        $platform = new VirtPlatform();
        $this->make($platform, ['name' => 'Salle A', 'kind' => 'hyperv', 'entities_id' => $this->entity,
            'currency' => 'EUR', 'price_vcpu' => '10', 'price_ram_gb' => '2', 'price_disk_gb' => '']);
        $id = $platform->getID();
        $ticket = $this->ticket();
        $this->assertArrayHasKey($id, EstimateStore::grids());
        EstimateStore::addFromGrid($ticket, ['platform' => $id, 'vcpu' => '4', 'ram' => '8', 'disk' => '']);
        $this->assertSame([56.0, 'grid', 'Salle A'], [self::lines($ticket)[0]['unit_price'],
            self::lines($ticket)[0]['source'], self::lines($ticket)[0]['name']]);

        // Prix du disque absent : rien n'est deviné.
        $this->refused(static fn () => EstimateStore::addFromGrid($ticket, ['platform' => $id, 'disk' => '10']));
        $this->refused(static fn () => EstimateStore::addFromGrid($ticket, ['platform' => $id]));
        $this->refused(static fn () => EstimateStore::addFromGrid($ticket, ['platform' => $id, 'vcpu' => 'x']));
        Session::changeActiveEntities($this->other, false);
        $this->assertArrayNotHasKey($id, EstimateStore::grids());
        $this->refused(static fn () => EstimateStore::addFromGrid($ticket, ['platform' => $id, 'vcpu' => '1']));
    }

    public function testTheActualCostComesFromTheItemsAlreadyLinked(): void
    {
        global $DB;

        $computer = new Computer();
        $this->make($computer, ['name' => 'srv-estimation', 'entities_id' => $this->entity]);
        $hidden = new Computer();
        $this->make($hidden, ['name' => 'srv-voisin', 'entities_id' => $this->other]);
        $csv = "date,provider,account,service,resource,cost,currency\n"
            . '2026-02-10,' . self::PROVIDER . ",a,VM,vm-1,130,EUR\n" . '2026-03-02,' . self::PROVIDER
            . ",a,VM,vm-1,5,EUR\n";
        foreach ([[$this->entity, $computer], [$this->other, $hidden]] as [$entity, $asset]) {
            (new CostImporter())->import((new CsvCostParser('EUR', 1048576))->parseString($csv), $entity, 'e.csv');
            $row = $DB->request(['FROM' => CostTables::RESOURCES, 'WHERE' => [
                'provider' => self::PROVIDER, 'entities_id' => $entity,
            ]])->current();
            $this->assertTrue(Resource::link((int) $row['id'], 'Computer', $asset->getID()));
        }
        $ticket = $this->ticket();
        $change = $this->change();
        $this->assertNull(EstimateActual::of($ticket, 'EUR', '2026-03-15'));
        foreach ([$computer, $hidden] as $asset) {
            $this->make(new Item_Ticket(), ['tickets_id' => $ticket->getID(), 'itemtype' => 'Computer',
                'items_id' => $asset->getID()]);
        }
        $this->make(new Change_Item(), ['changes_id' => $change->getID(), 'itemtype' => 'Computer',
            'items_id' => $computer->getID()]);

        Session::changeActiveEntities($this->entity, false);
        foreach ([$ticket, $change] as $item) {
            $actual = EstimateActual::of($item, 'EUR', '2026-03-15');
            $this->assertSame('2026-02', $actual['month'], 'dernier mois complet');
            $this->assertEqualsWithDelta(130.0, $actual['total'], 0.001, "sans l'élément de l'autre entité");
            $this->assertSame(['srv-estimation'], array_column($actual['items'], 'name'));
        }
        $this->assertNull(EstimateActual::of($ticket, 'EUR', '2026-09-15'));
    }

    public function testTheExportNeutralizesFormulasAndMarksUnknownPrices(): void
    {
        \Config::setConfigurationValues('plugin:finops', ['csv_separator' => 'semicolon', 'csv_decimal' => 'comma',
            'csv_encoding' => 'utf-8']);
        $change = $this->change();
        self::line($change, ['name' => '=HYPERLINK("http://example.org")', 'unit_price' => '0,0125',
            'price_unit' => 'hour']);
        EstimateStore::importInfracost($change, InfracostSamples::breakdown(), InfracostFile::MODE_ALL);
        $rows = array_map(
            static fn (string $row): array => str_getcsv($row, ';', '"', ''),
            explode("\r\n", trim(EstimatePage::csv($change)))
        );
        $this->assertCount(5, $rows);
        $this->assertStringStartsWith("'=HYPERLINK", (string) $rows[1][1]);
        $this->assertSame(['2', '0,0125'], [$rows[1][3], $rows[1][4]]);
        $this->assertSame(['18,25', '219,00'], [$rows[1][8], $rows[1][9]]);
        $this->assertSame('', $rows[3][4]);
        $this->assertDoesNotMatchRegularExpression('/^\d/', (string) $rows[3][8]);
    }

    public function testNothingIsLeftBehindWhenTheTicketIsPurged(): void
    {
        $ticket = $this->ticket();
        self::line($ticket);
        $id = (int) EstimateStore::find($ticket)['id'];
        $ticket->delete(['id' => $ticket->getID()], true);
        $this->assertNull(EstimateStore::find($ticket));
        $this->assertSame([], EstimateStore::lines($id));
        $this->assertStringContainsString('forcetab=', Estimate::tabUrl($this->ticket()));
    }
}
