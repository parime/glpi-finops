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

use Entity;
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\ChargebackRule;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AllocationTables;
use GlpiPlugin\Finops\Install\CostTables;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Showback et chargeback (issue #7) sur des coûts importés par l'import CSV dans la base de test :
 * axes, coûts non affectés visibles, devises séparées, entités de la session, règles de
 * refacturation (directe, au prorata, clé manuelle, axe entité), export CSV. Mois isolé (2011-07)
 * pour ne pas croiser d'autres coûts de la base partagée. Données fictives, supprimées à la fin.
 * Aucun texte traduit comparé.
 */
final class AllocationTest extends TestCase
{
    private const PROVIDER = 'finops-test-alloc';
    private const MONTH = '2011-07';

    /** @var array<string, string> */
    private array $config = [];
    /** @var list<int> */
    private array $imports = [];
    private int $parent = 0;
    private int $child = 0;
    private string $childName = '';
    /** @var list<int> */
    private array $rules = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        Config::save(['cost_center_tag' => 'cost-center', 'allocation_method' => 'proportional'] + $this->config);
        Session::changeActiveEntities(0, true);

        $suffix = bin2hex(random_bytes(3));
        $this->parent = (int) (new Entity())->add(['name' => 'FinOps alloc ' . $suffix, 'entities_id' => 0]);
        $this->childName = 'FinOps alloc child ' . $suffix;
        $this->child = (int) (new Entity())->add(['name' => $this->childName, 'entities_id' => $this->parent]);
        $this->assertGreaterThan(0, $this->child);
        Session::changeActiveEntities(0, true);

        // Entité parente : CC1 300, CC2 100, 40 sans étiquette (non affecté), 60 de support partagé
        // (centre de coût SHARED, autre fournisseur), et 999 USD sur CC1 (devise séparée).
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency,tags\n"
            . "2011-07-03,$p,acct-1,Compute,vm-shop,300,EUR,cost-center=CC1;app=shop\n"
            . "2011-07-04,$p,acct-2,Storage,disk-blog,100,EUR,Cost-Center=cc2;app=@evil\n"
            . "2011-07-05,$p,acct-1,Network,net-main,40,EUR,\n"
            . "2011-07-06,$p-shared,acct-9,Support,support,60,EUR,cost-center=SHARED\n"
            . "2011-07-07,$p,acct-1,Compute,vm-usd,999,USD,cost-center=CC1\n";
        $this->imports[] = $this->import($csv, $this->parent, 'alloc-parent.csv');
        // Entité fille : CC2 50.
        $this->imports[] = $this->import(
            "date,provider,account,service,resource,cost,currency,tags\n"
            . "2011-07-08,$p,acct-c,Compute,vm-child,50,EUR,cost-center=CC2\n",
            $this->child,
            'alloc-child.csv'
        );
    }

    private function import(string $csv, int $entity, string $name): int
    {
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);

        return (new CostImporter())->import($parsed, $entity, $name)['import'];
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach ($this->rules as $id) {
            (new ChargebackRule())->delete(['id' => $id], true);
        }
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => [self::PROVIDER, self::PROVIDER . '-shared']]);
        $DB->delete(CostTables::RESOURCES, ['provider' => [self::PROVIDER, self::PROVIDER . '-shared']]);
        foreach ([$this->child, $this->parent] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        Config::save($this->config);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function rule(array $input): int
    {
        $id = (int) (new ChargebackRule())->add($input + [
            'entities_id' => $this->parent, 'is_recursive' => 1, 'name' => 'Rule ' . bin2hex(random_bytes(3)),
            'dimension' => 'cost_center', 'shared_scope' => 'cost_center', 'shared_value' => 'SHARED',
        ]);
        if ($id > 0) {
            $this->rules[] = $id;
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(int $id): array
    {
        $rule = new ChargebackRule();
        $this->assertTrue($rule->getFromDB($id));

        return $rule->fields;
    }

    /**
     * @param list<array<string, mixed>> $tables
     * @return array<string, mixed>
     */
    private static function table(array $tables, string $currency): array
    {
        foreach ($tables as $table) {
            if ($table['currency'] === $currency) {
                return $table;
            }
        }
        self::fail('No table in ' . $currency);
    }

    /**
     * @param array<string, mixed> $table
     * @return array<int|string, array<string, mixed>>
     */
    private static function byKey(array $table): array
    {
        return array_column($table['rows'], null, 'key');
    }

    public function testShowbackByCostCenterKeepsTheUnallocatedCostsVisible(): void
    {
        $tables = Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_COST_CENTER);
        $eur = self::table($tables, 'EUR');
        $rows = self::byKey($eur);
        // Valeurs regroupées sans la casse : CC2 (100) et cc2 de l'entité fille (50).
        $this->assertSame(300.0, $rows['cc1']['cost']);
        $this->assertSame(150.0, $rows['cc2']['cost']);
        $this->assertSame(60.0, $rows['shared']['cost']);
        $this->assertSame(40.0, $eur['unallocated']);
        $this->assertSame(550.0, $eur['total']);
        $this->assertSame(7.3, $eur['unallocated_share']);
        // Le plus cher en premier.
        $this->assertSame('cc1', $eur['rows'][0]['key']);
        // Dollars à part, jamais additionnés aux euros.
        $this->assertSame(999.0, self::byKey(self::table($tables, 'USD'))['cc1']['cost']);
    }

    public function testShowbackByEntityTagAndService(): void
    {
        $eur = self::table(Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_ENTITY), 'EUR');
        $rows = self::byKey($eur);
        $this->assertSame(500.0, $rows[(string) $this->parent]['cost']);
        $this->assertSame(50.0, $rows[(string) $this->child]['cost']);
        $this->assertStringContainsString($this->childName, $rows[(string) $this->child]['label']);
        $this->assertSame(0.0, $eur['unallocated']);

        $eur = self::table(Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_TAG, 'app'), 'EUR');
        $rows = self::byKey($eur);
        $this->assertSame(300.0, $rows['shop']['cost']);
        $this->assertSame(100.0, $rows['@evil']['cost']);
        $this->assertSame(150.0, $eur['unallocated']);

        $rows = self::byKey(self::table(
            Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_SERVICE),
            'EUR'
        ));
        $this->assertSame(350.0, $rows['compute']['cost']);
        $this->assertSame('Compute', $rows['compute']['label']);

        // Période sans coût : aucun relevé.
        $this->assertSame([], Allocation::showback('2011-01', '2011-02', AllocationMath::DIMENSION_COST_CENTER));
    }

    public function testShowbackStaysInTheEntitiesOfTheSession(): void
    {
        Session::changeActiveEntities($this->child, false);
        $eur = self::table(
            Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_COST_CENTER),
            'EUR'
        );
        $this->assertSame(['cc2'], array_keys(self::byKey($eur)));
        $this->assertSame(50.0, $eur['total']);
    }

    public function testProportionalRuleSpreadsTheSharedAndUnallocatedCosts(): void
    {
        $id = $this->rule(['method' => 'proportional']);
        $this->assertGreaterThan(0, $id);
        $eur = self::table(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), 'EUR');
        $rows = self::byKey($eur);
        // Partagé : 40 non affectés + 60 de SHARED = 100, au prorata de 300 et 150.
        $this->assertSame(100.0, $eur['shared']);
        $this->assertSame(['key' => 'cc1', 'label' => 'CC1', 'direct' => 300.0, 'shared' => 66.6667,
            'total' => 366.6667, 'share' => 66.7], $rows['cc1']);
        $this->assertSame(33.3333, $rows['cc2']['shared']);
        $this->assertArrayNotHasKey('shared', $rows);
        $this->assertSame(0.0, $eur['unallocated']);
        $this->assertSame(550.0, $eur['total']);
    }

    public function testDirectAndManualRulesLeaveTheRestVisible(): void
    {
        $id = $this->rule(['method' => 'direct']);
        $eur = self::table(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), 'EUR');
        $this->assertSame(100.0, $eur['unallocated']);
        $this->assertSame(300.0, self::byKey($eur)['cc1']['total']);

        $id = $this->rule(['method' => 'fixed', 'allocation_keys' => "CC1=50\nCC-NEW=20"]);
        $eur = self::table(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), 'EUR');
        $rows = self::byKey($eur);
        $this->assertSame(50.0, $rows['cc1']['shared']);
        $this->assertSame(20.0, $rows['cc-new']['total']);
        $this->assertSame(30.0, $eur['unallocated']);

        // Règle non récursive : les coûts de l'entité fille ne comptent pas.
        $id = $this->rule(['method' => 'direct', 'is_recursive' => 0]);
        $eur = self::table(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), 'EUR');
        $this->assertSame(100.0, self::byKey($eur)['cc2']['direct']);
        $this->assertSame(500.0, $eur['total']);
    }

    public function testEntityRuleWithAManualKeyByEntityName(): void
    {
        $id = $this->rule([
            'dimension' => 'entity', 'shared_scope' => 'provider', 'shared_value' => self::PROVIDER . '-shared',
            'method' => 'fixed', 'allocation_keys' => $this->childName . '=100',
        ]);
        $eur = self::table(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), 'EUR');
        $rows = self::byKey($eur);
        $this->assertSame(440.0, $rows[(string) $this->parent]['direct']);
        $this->assertSame(['direct' => 50.0, 'shared' => 60.0, 'total' => 110.0], array_intersect_key(
            $rows[(string) $this->child],
            ['direct' => true, 'shared' => true, 'total' => true]
        ));
        $this->assertSame(0.0, $eur['unallocated']);
    }

    public function testRuleValidationAndEntities(): void
    {
        $this->assertSame(0, $this->rule(['dimension' => 'tag', 'tag_key' => '']));
        $this->assertSame(0, $this->rule(['method' => 'fixed', 'allocation_keys' => "A=60\nB=50"]));
        $this->assertSame(0, $this->rule(['method' => 'fixed', 'allocation_keys' => '']));
        $this->assertSame(0, $this->rule(['shared_scope' => 'tag', 'shared_value' => 'shared']));
        $this->assertSame(0, $this->rule(['shared_scope' => 'provider', 'shared_value' => '']));

        // Valeurs inconnues ramenées aux valeurs par défaut ; clé manuelle remise en forme.
        $id = $this->rule(['dimension' => 'bogus', 'method' => 'bogus', 'shared_scope' => 'bogus',
            'allocation_keys' => 'cc1 = 10 ; CC2=5']);
        $fields = $this->fields($id);
        $this->assertSame('cost_center', $fields['dimension']);
        $this->assertSame('proportional', $fields['method']);
        $this->assertSame('none', $fields['shared_scope']);
        $this->assertSame('', $fields['shared_value']);
        $this->assertSame("cc1=10\nCC2=5", $fields['allocation_keys']);
        $id = $this->rule(['dimension' => 'tag', 'tag_key' => ' team ']);
        $this->assertSame('team', $this->fields($id)['tag_key']);

        // Liste limitée aux entités de la session : une règle non récursive de l'entité parente
        // n'apparaît pas depuis l'entité fille.
        $local = $this->rule(['is_recursive' => 0]);
        $listed = static fn (): array => array_column(ChargebackRule::listing(), 'id');
        $this->assertContains($local, $listed());
        Session::changeActiveEntities($this->child, false);
        $this->assertNotContains($local, $listed());
        $this->assertContains($id, $listed());
    }

    public function testCsvExportNeutralisesFormulas(): void
    {
        $csv = Allocation::csv(
            Allocation::showback(self::MONTH, self::MONTH, AllocationMath::DIMENSION_TAG, 'app'),
            false,
            ['Period' => self::MONTH]
        );
        $this->assertStringStartsWith("\u{FEFF}Period;2011-07", $csv);
        $this->assertStringContainsString("'@evil;100.0000;", $csv);
        $this->assertStringContainsString('shop;300.0000;', $csv);

        $id = $this->rule(['method' => 'proportional']);
        $csv = Allocation::csv(Allocation::chargeback($this->fields($id), self::MONTH, self::MONTH), true, []);
        $this->assertStringContainsString('CC1;300.0000;66.6667;366.6667;66.7000;EUR', $csv);
        // Total dans la colonne des totaux.
        $this->assertMatchesRegularExpression('/\n[^;\n]+;;;550\.0000;;EUR\n/', $csv);
    }

    public function testTablesAreInstalled(): void
    {
        global $DB;

        $this->assertTrue($DB->tableExists(AllocationTables::RULES));
    }
}
