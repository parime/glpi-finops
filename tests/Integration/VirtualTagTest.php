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

use CommonDBTM;
use Computer;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\AccountingExport;
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\VirtualTagTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportCost;
use GlpiPlugin\Finops\TagCompliance;
use GlpiPlugin\Finops\VirtualTag;
use GlpiPlugin\Finops\VirtualTagMath;
use GlpiPlugin\Finops\VirtualTagPreview;
use GlpiPlugin\Finops\VirtualTagResolver;
use Group;
use Group_Item;
use Item_Ticket;
use Location;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;
use TicketCost;

/**
 * Étiquettes virtuelles (issue #168) sur des coûts importés : les montants répartis égalent toujours
 * les coûts d'origine, qui ne changent pas ; ordre des règles, entités, mois clos, budgets, export
 * comptable, conformité et droits. Mois isolés (2012), données fictives supprimées à la fin.
 */
final class VirtualTagTest extends TestCase
{
    private const PROVIDER = 'finops-test-virtual';
    private const MONTH = '2012-03';
    private const NEXT = '2012-04';

    private int $parent = 0;
    private int $child = 0;
    /** @var list<array{0: class-string<CommonDBTM>, 1: int}> */
    private array $items = [];
    /** @var array<string, mixed> */
    private array $session = [];
    /** @var array<string, string> */
    private array $config = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        Config::save(['cost_center_tag' => 'cost-center', 'mandatory_tags' => 'env'] + $this->config);
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->parent = $this->add(Entity::class, ['name' => 'FinOps virtuel ' . $suffix, 'entities_id' => 0]);
        $this->child = $this->add(Entity::class, ['name' => 'FinOps virtuel fille ' . $suffix,
            'entities_id' => $this->parent]);
        Session::changeActiveEntities(0, true);

        $p = self::PROVIDER;
        $head = "date,provider,account,service,resource,cost,currency,tags,region\n";
        $lines = '';
        foreach ([self::MONTH, self::NEXT] as $month) {
            $lines .= "$month-03,$p,acct-1,Compute,vm-shop,300.123456,EUR,env=prod,eu-west-3\n"
                . "$month-04,$p,acct-1,Compute,vm-blog,100.1,EUR,ENV=PRD,eu-west-3\n"
                . "$month-05,$p,acct-2,Storage,disk,40.000001,EUR,env=dev,us-east-1\n"
                . "$month-06,$p,acct-2,Network,,-10.5,EUR,,\n"
                . "$month-07,$p,acct-1,Compute,vm-usd,7,USD,env=production,\n";
        }
        $this->import($this->parent, $head . $lines);
        $this->import($this->child, $head . self::MONTH . "-08,$p,acct-c,Compute,vm-child,50,EUR,env=prod,\n");
        $this->session = $_SESSION;
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION = $this->session;
        $entities = ['entities_id' => [$this->parent, $this->child]];
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, $entities);
        $DB->delete(VirtualTagTables::FROZEN, $entities);
        $DB->delete(VirtualTagTables::TAGS, $entities);
        foreach (array_reverse($this->items) as [$class, $id]) {
            (new $class())->delete(['id' => $id], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        Config::save($this->config);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param class-string<CommonDBTM> $class
     * @param array<string, mixed>     $input
     */
    private function add(string $class, array $input): int
    {
        $id = (int) (new $class())->add($input);
        $this->assertGreaterThan(0, $id, $class);
        $this->items[] = [$class, $id];

        return $id;
    }

    private function import(int $entity, string $csv): void
    {
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->assertSame(0, $parsed['rejected']);
        $this->items[] = [CostImport::class, (new CostImporter())->import($parsed, $entity, 'virtual.csv')['import']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function rule(string $field, string $value, string $result, string $operator = 'is'): array
    {
        [$key, $value] = $field === 'tag' ? explode('=', $value, 2) : ['', $value];

        return [
            'conditions' => [['field' => $field, 'key' => $key, 'operator' => $operator, 'value' => $value]],
            'mode' => 'fixed', 'value' => $result,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function tag(array $input = []): int
    {
        return (int) (new VirtualTag())->add($input + [
            'name' => 'env', 'entities_id' => $this->parent, 'is_recursive' => 1,
            'rows' => [self::rule('tag', 'env=prod; prd; production', 'Production')],
        ]);
    }

    /**
     * @return array<string, float> Montant par valeur ; « ? » : non réparti ; « = » : total.
     */
    private static function showback(string $month = self::MONTH, string $key = 'env', string $currency = 'EUR'): array
    {
        foreach (Allocation::showback($month, $month, AllocationMath::DIMENSION_TAG, $key) as $table) {
            if ($table['currency'] === $currency) {
                return array_column($table['rows'], 'cost', 'label')
                    + ['?' => $table['unallocated'], '=' => $table['total']];
            }
        }

        return [];
    }

    private static function imported(string $month = self::MONTH, string $currency = 'EUR'): float
    {
        global $DB;

        return (float) $DB->request([
            'SELECT' => ['SUM' => 'cost AS total'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => ['provider' => self::PROVIDER, 'usage_month' => $month, 'currency' => $currency],
        ])->current()['total'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rawLines(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM' => CostTables::LINES, 'WHERE' => ['provider' => self::PROVIDER], 'ORDER' => 'id',
        ])));
    }

    public function testValuesAreGroupedWithoutChangingTheCostsNorTheTotal(): void
    {
        $before = self::rawLines();
        $this->assertEqualsCanonicalizing(['prod', 'PRD', 'dev', '?', '='], array_keys(self::showback()));

        $this->assertGreaterThan(0, $this->tag());
        $found = self::showback();
        $this->assertSame(['Production' => 450.2235, '?' => 29.5, '=' => 479.7235], $found);
        $this->assertSame(round(self::imported(), 4), $found['=']);
        $this->assertSame(['Production' => 7.0, '?' => 0.0, '=' => 7.0], self::showback(self::MONTH, 'ENV', 'USD'));
        // Lignes de coût et étiquettes d'origine intactes.
        $this->assertSame($before, self::rawLines());

        // Centre de coût virtuel : showback, export comptable et refacturation, même total.
        $this->tag(['name' => 'cost-center', 'rows' => [
            self::rule('service', 'Compute', 'CC-WEB'),
            self::rule('service', 'Storage', 'CC-DATA'),
        ]]);
        $rows = array_filter(
            AccountingExport::rows(self::MONTH),
            fn (array $row): bool => in_array($row['entity_id'], [$this->parent, $this->child], true)
                && $row['currency'] === 'EUR'
        );
        $this->assertEqualsCanonicalizing(
            ['', 'CC-DATA', 'CC-WEB', 'CC-WEB'],
            array_column($rows, 'cost_center')
        );
        $this->assertSame(self::imported(), round(array_sum(array_column($rows, 'amount')), 6));

        $rule = [
            'entities_id' => $this->parent, 'is_recursive' => 1, 'dimension' => 'tag', 'tag_key' => 'env',
            'shared_scope' => 'cost_center', 'shared_value' => 'cc-data', 'method' => 'proportional',
            'allocation_keys' => '',
        ];
        foreach (['cost_center' => 'cc-data', 'tag' => 'cost-center=CC-DATA', 'none' => ''] as $scope => $value) {
            $tables = Allocation::chargeback(
                ['shared_scope' => $scope, 'shared_value' => $value] + $rule,
                self::MONTH,
                self::MONTH
            );
            $this->assertSame(['Production'], array_column($tables[0]['rows'], 'label'));
            $this->assertSame(479.7235, $tables[0]['total']);
            $this->assertSame(479.7235, round($tables[0]['rows'][0]['total'] + $tables[0]['unallocated'], 4));
        }
    }

    public function testFirstRuleWinsAndTheFallbackIsExplicit(): void
    {
        $id = $this->tag(['name' => 'team', 'rows' => [
            ['position' => 20] + self::rule('service', 'Compute', 'Web'),
            ['position' => 10] + self::rule('resource', 'vm-blog', 'Blog', 'starts'),
            ['position' => 30] + self::rule('region', 'US-EAST-1', 'America'),
        ]]);
        $this->assertSame(
            ['Web' => 350.1235, 'Blog' => 100.1, 'America' => 40.0, '?' => -10.5, '=' => 479.7235],
            self::showback(self::MONTH, 'team')
        );
        $tag = new VirtualTag();
        $this->assertTrue($tag->update(['id' => $id, 'fallback' => 'default', 'default_value' => 'Rest']));
        $this->assertSame([-10.5, 0.0, 479.7235], [
            self::showback(self::MONTH, 'team')['Rest'], self::showback(self::MONTH, 'team')['?'],
            self::showback(self::MONTH, 'team')['='],
        ]);
        // Étiquette désactivée : tout est de nouveau non réparti.
        $this->assertTrue($tag->update(['id' => $id, 'is_active' => 0]));
        $this->assertSame(['?' => 479.7235, '=' => 479.7235], self::showback(self::MONTH, 'team'));

        // Étiquette du fournisseur gardée quand aucune règle ne convient.
        $this->tag(['fallback' => 'provider']);
        $this->assertSame(
            ['Production' => 450.2235, 'dev' => 40.0, '?' => -10.5, '=' => 479.7235],
            self::showback()
        );
    }

    public function testTheTagOnlyActsInItsEntities(): void
    {
        $id = $this->tag(['is_recursive' => 0]);
        // Entité fille : étiquette du fournisseur inchangée.
        $this->assertSame(50.0, self::showback()['prod']);
        $this->assertSame(400.2235, self::showback()['Production']);

        // Récursive : la fille en hérite, sauf si elle a la sienne, qui l'emporte.
        $this->assertTrue((new VirtualTag())->update(['id' => $id, 'is_recursive' => 1]));
        $this->assertSame(450.2235, self::showback()['Production']);
        $this->tag(['entities_id' => $this->child, 'is_recursive' => 0, 'rows' => [
            self::rule('service', 'Compute', 'Child'),
        ]]);
        $found = self::showback();
        $this->assertSame([400.2235, 50.0, 479.7235], [$found['Production'], $found['Child'], $found['=']]);

        // Aperçu de l'étiquette parente : la ligne de la fille est comptée à part.
        $parent = new VirtualTag();
        $parent->getFromDB($id);
        $tables = VirtualTagPreview::build($parent->fields, self::MONTH, self::MONTH);
        $this->assertSame(['amount' => 50.0, 'count' => 1], $tables[0]['rows'][VirtualTagPreview::OTHER]);

        // Session limitée à la fille : aucun coût de l'entité parente, à l'écran comme dans l'aperçu.
        $this->actAs(READ | UPDATE, $this->child, false);
        $this->assertSame(['Child' => 50.0, '?' => 0.0, '=' => 50.0], self::showback());
        $tables = VirtualTagPreview::build($parent->fields, self::MONTH, self::MONTH);
        $this->assertSame([50.0, 1], [$tables[0]['total'], $tables[0]['count']]);
    }

    public function testPreviewCountsEveryLineOnceAndWritesNothing(): void
    {
        global $DB;

        $tag = new VirtualTag();
        $clean = $tag->validate([
            'name' => 'env', 'entities_id' => $this->parent, 'is_recursive' => 1,
            'rows' => [
                self::rule('tag', 'env=prod', 'Production', 'starts'),
                self::rule('tag', 'env=prd', 'Production'),
            ],
        ]);
        $this->assertIsArray($clean);
        $before = self::rawLines();
        $tables = VirtualTagPreview::build($clean, self::MONTH, self::MONTH);
        $this->assertSame(['EUR', 'USD'], array_column($tables, 'currency'));
        [$eur] = $tables;
        $this->assertSame(['amount' => 350.123456, 'count' => 2], $eur['rows'][0]);
        $this->assertSame(['amount' => 100.1, 'count' => 1], $eur['rows'][1]);
        $this->assertSame(['amount' => 29.500001, 'count' => 2], $eur['rows'][VirtualTagMath::FALLBACK_NONE]);
        $this->assertSame(self::imported(), $eur['total']);
        $this->assertSame($eur['total'], round(array_sum(array_column($eur['rows'], 'amount')), 6));
        $this->assertSame(5, $eur['count']);
        $this->assertSame($before, self::rawLines());
        $this->assertSame(0, countElementsInTable(VirtualTagTables::TAGS, ['entities_id' => $this->parent]));

        // Mois clos : compté à part, l'étiquette n'y change rien.
        ClosedMonth::close([$this->parent], self::MONTH, 0, 0, date('Y-m-d H:i:s'));
        [$eur] = VirtualTagPreview::build($clean, self::MONTH, self::NEXT);
        $this->assertSame(429.723457, $eur['rows'][VirtualTagPreview::CLOSED]['amount']);
        $this->assertSame(round(self::imported() + self::imported(self::NEXT), 6), $eur['total']);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => $this->parent]);

        // Les gabarits s'affichent avec et sans effet.
        $html = TemplateRenderer::getInstance()->render('@finops/virtualtags.html.twig', [
            'tabs' => [], 'page_url' => '/x', 'allocation_url' => '/y', 'dimension' => 'tag',
            'rows' => VirtualTag::listing(), 'form' => VirtualTag::present($clean), 'effect' => $tables,
            'editable' => true, 'can_create' => true, 'can_purge' => false,
            'period' => ['from' => self::MONTH, 'to' => self::MONTH],
            'fields_list' => VirtualTag::fieldLabels(), 'operators' => VirtualTag::operatorLabels(),
            'modes' => VirtualTag::modeLabels(), 'fallbacks' => VirtualTag::fallbackLabels(),
            'choices' => VirtualTag::choices(), 'max_rules' => VirtualTagMath::MAX_RULES, 'cost_center' => 'cc',
        ]);
        $this->assertStringContainsString('350.12 EUR', $html);
        $this->assertStringContainsString('name="rows[3][conditions][2][field]"', $html);
        $this->assertContains(self::PROVIDER, array_column(VirtualTag::choices(), 'value'));
    }

    public function testClosedMonthsKeepTheirFigures(): void
    {
        $now = date('Y-m-d H:i:s');
        // Mois clos avant toute étiquette virtuelle : rien ne change.
        ClosedMonth::close([$this->parent, $this->child], self::MONTH, 0, 0, $now);
        $provider = self::showback();
        $id = $this->tag();
        $this->assertSame($provider, self::showback());
        $this->assertArrayHasKey('Production', self::showback(self::NEXT));

        // Rouvert puis clos de nouveau : règles du moment gardées, actif rattaché compris.
        $this->assertSame(2, ClosedMonth::reopen([$this->parent, $this->child], self::MONTH));
        $this->assertSame(450.2235, self::showback()['Production']);
        $computer = $this->linkedComputer('vm-shop');
        $tag = new VirtualTag();
        $this->assertTrue($tag->update(['id' => $id, 'rows' => [
            self::rule('asset', 'pc-virtual', 'Linked'),
            self::rule('service', 'Compute', 'Production'),
        ]]));
        $closed = self::showback();
        $this->assertSame([300.1235, 150.1], [$closed['Linked'], $closed['Production']]);
        ClosedMonth::close([$this->parent, $this->child], self::MONTH, 0, 0, $now);
        $exported = AccountingExport::rows(self::MONTH);

        $this->assertTrue((new Computer())->update(['id' => $computer, 'name' => 'renamed']));
        $this->assertTrue($tag->update(['id' => $id, 'rows' => [self::rule('service', 'Storage', 'Changed')]]));
        $this->assertSame($closed, self::showback());
        $this->assertSame($exported, AccountingExport::rows(self::MONTH));
        $this->assertArrayHasKey('Changed', self::showback(self::NEXT));
        $this->assertTrue($tag->delete(['id' => $id], true));
        $this->assertSame($closed, self::showback());

        // Rouvert : sans étiquette virtuelle, celles du fournisseur ; la copie est supprimée.
        ClosedMonth::reopen([$this->parent, $this->child], self::MONTH);
        $this->assertSame($provider, self::showback());
        $this->assertSame(0, countElementsInTable(VirtualTagTables::FROZEN, ['entities_id' => $this->parent]));
    }

    private function linkedComputer(string $resource): int
    {
        global $DB;

        $location = $this->add(Location::class, [
            'name' => 'Virtual site ' . $resource, 'entities_id' => $this->parent,
        ]);
        $group = $this->add(Group::class, ['name' => 'Virtual team ' . $resource, 'entities_id' => $this->parent]);
        $computer = $this->add(Computer::class, [
            'name' => 'pc-virtual', 'entities_id' => $this->parent, 'locations_id' => $location,
        ]);
        (new Group_Item())->add([
            'itemtype' => Computer::class, 'items_id' => $computer, 'groups_id' => $group,
            'type' => Group_Item::GROUP_TYPE_NORMAL,
        ]);
        $DB->update(CostTables::RESOURCES, ['itemtype' => Computer::class, 'items_id' => $computer], [
            'provider' => self::PROVIDER, 'resource' => $resource,
        ]);

        return $computer;
    }

    public function testLinkedAssetGroupAndLocation(): void
    {
        $this->linkedComputer('vm-shop');
        $this->linkedComputer('disk');
        $this->tag(['name' => 'team', 'rows' => [
            ['conditions' => [
                ['field' => 'asset_group', 'operator' => 'is', 'value' => 'virtual TEAM vm-shop'],
                ['field' => 'service', 'operator' => 'is', 'value' => 'Compute'],
            ], 'value' => 'Group'],
            self::rule('asset_location', 'Virtual', 'Site', 'starts'),
            self::rule('asset', '', 'No asset', 'empty'),
        ]]);
        $this->assertSame(
            ['Group' => 300.1235, 'No asset' => 139.6, 'Site' => 40.0, '?' => 0.0, '=' => 479.7235],
            self::showback(self::MONTH, 'team')
        );
    }

    public function testBudgetsSupportCostsAndComplianceReadTheVirtualTag(): void
    {
        $budget = [
            'entities_id' => $this->parent, 'is_recursive' => 1, 'currency' => 'EUR', 'scope_type' => 'tag',
            'scope_value' => 'env=Production',
        ];
        $consumed = static fn (array $change = []): float => BudgetMonitor::consumption(
            $change + $budget,
            self::MONTH . '-01',
            self::MONTH . '-31'
        )['consumed'];
        $this->assertSame(0.0, $consumed());
        $summary = TagCompliance::summary();
        $this->tag(['rows' => [
            self::rule('tag', 'env=prod; prd; production', 'Production'),
        ], 'fallback' => 'provider']);
        $this->tag(['name' => 'cost-center', 'rows' => [self::rule('service', 'Compute', 'CC-WEB')]]);
        $this->assertSame(450.2235, $consumed());
        $this->assertSame(450.2235, $consumed(['scope_type' => 'cost_center', 'scope_value' => 'cc-web']));
        $this->assertSame($summary['covered'], TagCompliance::summary()['covered']);

        // Étiquette obligatoire absente chez le fournisseur, donnée par une règle.
        Config::save(['mandatory_tags' => 'cost-center'] + Config::load());
        $after = TagCompliance::summary();
        $this->assertSame(4, $after['covered']);
        $this->assertGreaterThanOrEqual($after['rate'], $after['covered_rate']);

        // Coûts du support : centre de coût virtuel de la ressource rattachée à l'actif du ticket.
        $computer = $this->linkedComputer('vm-shop');
        $ticket = $this->add(Ticket::class, [
            'name' => 'Virtual', 'content' => 'Virtual', 'entities_id' => $this->parent,
        ]);
        $this->add(Item_Ticket::class, [
            'tickets_id' => $ticket, 'itemtype' => Computer::class, 'items_id' => $computer,
        ]);
        foreach ([self::MONTH, self::NEXT] as $month) {
            $this->add(TicketCost::class, [
                'tickets_id' => $ticket, 'name' => 'x', 'begin_date' => $month . '-02',
                'end_date' => $month . '-02', 'cost_fixed' => 12,
            ]);
        }
        $this->assertSame([$ticket => 'CC-WEB'], SupportCost::ticketCostCenters([$ticket]));
        $centers = fn (): array => array_map(
            static fn (array $line): array => [$line['tags'], $line['total']],
            array_values(array_filter(
                SupportCost::showbackLines(self::MONTH, self::NEXT),
                fn (array $line): bool => $line['entities_id'] === $this->parent
            ))
        );
        $tags = '{"cost-center":"CC-WEB"}';
        $this->assertSame([[$tags, 24.0]], $centers());
        // Premier mois clos sans copie des règles : son coût reste non réparti, le total est le même.
        ClosedMonth::close([$this->parent], self::MONTH, 0, 0, date('Y-m-d H:i:s'));
        VirtualTagResolver::release([$this->parent], self::MONTH);
        $this->assertSame([['', 12.0], [$tags, 12.0]], $centers());
    }

    public function testPeriodIsSplitAroundClosedMonths(): void
    {
        $this->tag();
        foreach (['2012-02', '2012-05', '2012-06'] as $month) {
            ClosedMonth::close([$this->parent], $month, 0, 0, date('Y-m-d H:i:s'));
        }
        $segments = VirtualTagResolver::forPeriod(['env'], '2012-01', '2012-08')->segments('2012-01', '2012-08');
        $this->assertSame([
            ['from' => '2012-01', 'to' => '2012-01', 'month' => ''],
            ['from' => '2012-02', 'to' => '2012-02', 'month' => '2012-02'],
            ['from' => '2012-03', 'to' => '2012-04', 'month' => ''],
            ['from' => '2012-05', 'to' => '2012-05', 'month' => '2012-05'],
            ['from' => '2012-06', 'to' => '2012-06', 'month' => '2012-06'],
            ['from' => '2012-07', 'to' => '2012-08', 'month' => ''],
        ], $segments);
        // Aucune étiquette demandée, ou aucune de ce nom : lecture inchangée.
        $this->assertFalse(VirtualTagResolver::forPeriod([''], '2012-01', '2012-08')->isActive());
        $this->assertSame(['tags'], VirtualTagResolver::forResources(['absent'])->columns(['tags']));
    }

    public function testInvalidInputIsRefused(): void
    {
        $this->assertGreaterThan(0, $this->tag());
        // Même nom dans la même entité, sans la casse.
        $this->assertSame(0, $this->tag(['name' => 'ENV']));
        foreach (
            [
                ['name' => ''], ['name' => 'a=b'], ['rows' => []], ['rows' => 'x'],
                ['rows' => [self::rule('service', '', 'v')]],
                ['rows' => [self::rule('service', 'a', '')]],
                ['rows' => [self::rule('tag', '=a', 'v')]],
                ['rows' => [self::rule('', 'a', 'v')]],
                ['rows' => [self::rule('service', implode(';', range(1, 21)), 'v')]],
                ['rows' => array_fill(0, 31, self::rule('service', 'a', 'v'))],
                ['fallback' => 'default', 'default_value' => ' '],
            ] as $input
        ) {
            $this->assertSame(0, $this->tag($input + ['name' => 'other']), (string) json_encode($input));
        }
        $this->assertFalse((new VirtualTag())->validate(['name' => 'x', 'entities_id' => $this->parent]));
        $id = $this->tag(['name' => 'other', 'fallback' => 'bogus', 'default_value' => 'dropped']);
        $tag = new VirtualTag();
        $this->assertTrue($tag->getFromDB($id));
        $this->assertSame(['none', ''], [$tag->fields['fallback'], $tag->fields['default_value']]);
        $this->assertNotSame('', VirtualTag::getTypeName(1) . VirtualTag::getIcon());
        $this->assertStringContainsString('virtualtag.php', VirtualTag::getFormURL());
    }

    private function actAs(int $rights, int $entity, bool $recursive): void
    {
        $entities = $recursive ? array_map('intval', getSonsOf('glpi_entities', $entity)) : [$entity];
        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiactiveprofile'] = [
            Menu::RIGHTNAME => $rights, 'interface' => 'central',
            'entities' => [$entity => ['id' => $entity, 'is_recursive' => (int) $recursive]],
        ];
        $_SESSION['glpiactiveentities'] = array_combine($entities, $entities);
        $_SESSION['glpiactive_entity'] = $entity;
        $_SESSION['glpiparententities'] = array_values(getAncestorsOf('glpi_entities', $entity));
    }

    public function testRightsAndEntities(): void
    {
        $id = $this->tag();
        $local = $this->tag(['name' => 'local', 'is_recursive' => 0]);
        $can = static fn (int $item, int $right): bool => (new VirtualTag())->can($item, $right);

        // Lecteur de l'entité parente : lecture seule.
        $this->actAs(READ, $this->parent, true);
        $this->assertSame([true, false, false], [$can($id, READ), $can($id, UPDATE), $can($id, PURGE)]);
        // Gestionnaire de la fille : lit l'étiquette récursive de la mère, sans la changer ni voir l'autre.
        $this->actAs(READ | UPDATE | PURGE, $this->child, false);
        $this->assertSame([true, false, false], [$can($id, READ), $can($id, UPDATE), $can($id, PURGE)]);
        $this->assertFalse($can($local, READ));
        $this->assertSame([$id], array_column(VirtualTag::listing(), 'id'));
        $this->assertSame(0, $this->tag(['name' => 'elsewhere']));
        // Gestionnaire de la mère seule : ni étendre une étiquette aux filles, ni changer celle qui y agit.
        $this->actAs(READ | UPDATE | PURGE, $this->parent, false);
        $this->assertSame([true, false, false], [$can($id, READ), $can($id, UPDATE), $can($id, PURGE)]);
        $this->assertSame([true, true], [$can($local, UPDATE), $can($local, PURGE)]);
        $this->assertFalse((new VirtualTag())->update(['id' => $local, 'is_recursive' => 1]));
        $this->assertFalse((new VirtualTag())->update(['id' => $local, 'entities_id' => $this->child]));
        // Avec les filles : tout est permis.
        $this->actAs(READ | UPDATE | PURGE, $this->parent, true);
        $this->assertSame([true, true], [$can($id, UPDATE), $can($id, PURGE)]);
        // Sans droit : rien.
        $this->actAs(0, $this->parent, true);
        $this->assertSame([false, false], [$can($id, READ), $can($id, UPDATE)]);
    }

    public function testManyLinesAreReadWithAFixedNumberOfQueries(): void
    {
        $this->tag(['name' => 'team', 'rows' => [
            self::rule('resource', 'bulk-1', 'One', 'starts'),
            self::rule('asset_group', 'none', 'Group'),
        ]]);
        $rows = [];
        for ($i = 0; $i < 3000; $i++) {
            $rows[] = self::MONTH . '-09,' . self::PROVIDER . ",acct-b,Bulk,bulk-$i,0.01,EUR,,";
        }
        $count = static function (): int {
            global $DB;

            $read = static fn (): int => (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetch_row()[1];
            $start = $read();
            self::showback(self::MONTH, 'team');

            return $read() - $start;
        };
        $before = $count();
        $this->import(
            $this->parent,
            "date,provider,account,service,resource,cost,currency,tags,region\n" . implode("\n", $rows) . "\n"
        );
        $this->assertSame($before, $count());
        $found = self::showback(self::MONTH, 'team');
        $this->assertSame([11.11, 509.7235], [$found['One'], $found['=']]);
    }
}
