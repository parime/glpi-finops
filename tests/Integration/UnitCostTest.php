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

use Computer;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\BusinessMetric;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\DashboardCards;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\UnitCostTables;
use GlpiPlugin\Finops\NotificationTargetBusinessMetric;
use GlpiPlugin\Finops\UnitCostMath;
use GlpiPlugin\Finops\UnitCostMonitor;
use GlpiPlugin\Finops\UnitCostValues;
use PHPUnit\Framework\TestCase;
use Profile_User;
use SavedSearch;
use Session;
use Ticket;
use User;

/**
 * Coûts unitaires (issue #167) : comptages GLPI limités au périmètre de la métrique, coûts d'une
 * seule devise, rien pour une session qui ne voit pas tout le périmètre, alertes une seule fois,
 * rendu. Données fictives, supprimées à la fin. Aucun texte traduit comparé.
 */
final class UnitCostTest extends TestCase
{
    private const PROVIDER = 'finops-test-unitcost';
    private const TODAY = '2026-03-10';

    private int $parent = 0;
    private int $child = 0;
    private int $import = 0;
    /** @var list<array{0: class-string<\CommonDBTM>, 1: int}> */
    private array $items = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->parent = (int) (new Entity())->add(['name' => 'FinOps unit ' . $suffix, 'entities_id' => 0]);
        $this->child = (int) (new Entity())->add(['name' => 'FinOps unit child ' . $suffix,
            'entities_id' => $this->parent]);
        Session::changeActiveEntities(0, true);

        $p = self::PROVIDER;
        // Janvier : 100 EUR ; février : 300 EUR (et des dollars, jamais comptés) ; mars : rien.
        $csv = "date,provider,account,service,resource,cost,currency\n"
            . "2026-01-05,$p,acct,Compute,vm,100,EUR\n2026-02-05,$p,acct,Compute,vm,300,EUR\n"
            . "2026-02-06,$p,acct,Compute,vm,999,USD\n";
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->import = (new CostImporter())->import($parsed, $this->parent, 'unitcost.csv')['import'];
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach (array_reverse($this->items) as [$class, $id]) {
            (new $class())->delete(['id' => $id], true);
        }
        (new CostImport())->delete(['id' => $this->import], true);
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        foreach ([$this->child, $this->parent] as $entity) {
            (new Entity())->delete(['id' => $entity], true);
        }
    }

    /**
     * @param class-string<\CommonDBTM> $class
     * @param array<string, mixed>      $input
     */
    private function add(string $class, array $input): int
    {
        $id = (int) (new $class())->add($input);
        $this->assertGreaterThan(0, $id, $class);
        $this->items[] = [$class, $id];

        return $id;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> Ligne enregistrée.
     */
    private function metric(array $input = []): array
    {
        $id = $this->add(BusinessMetric::class, $input + [
            'entities_id' => $this->parent, 'is_recursive' => 1, 'name' => 'Cost per widget', 'unit' => 'widget',
            'source' => 'manual', 'scope_type' => 'provider', 'scope_value' => self::PROVIDER, 'currency' => 'EUR',
        ]);
        $item = new BusinessMetric();
        $this->assertTrue($item->getFromDB($id));

        return $item->fields;
    }

    public function testInvalidMetricsAreRefused(): void
    {
        $base = ['entities_id' => $this->parent, 'name' => 'x', 'unit' => 'u'];
        foreach (
            [['name' => ''], ['unit' => ''], ['scope_type' => 'provider'], ['threshold' => '-3'],
                ['scope_type' => 'tag', 'scope_value' => 'team'],
                ['source' => 'savedsearch', 'savedsearches_id' => 0]] as $bad
        ) {
            $this->assertFalse((new BusinessMetric())->add($bad + $base), json_encode($bad));
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    public function testNotificationAndScheduledTaskDescribeTheAlert(): void
    {
        $row = $this->metric(['threshold' => 1]);
        UnitCostValues::set((int) $row['id'], '2026-01', 50, UnitCostValues::ORIGIN_MANUAL);
        UnitCostValues::set((int) $row['id'], '2026-02', 100, UnitCostValues::ORIGIN_MANUAL);
        $metric = new BusinessMetric();
        $this->assertTrue($metric->getFromDB((int) $row['id']));
        $month = BusinessMetric::present($row, self::TODAY)['latest'];

        $target = new NotificationTargetBusinessMetric($this->parent, UnitCostMonitor::EVENT_THRESHOLD, $metric);
        $this->assertSame(UnitCostMonitor::EVENTS, array_keys($target->getEvents()));
        // Sans le mois de l'alerte, aucune donnée.
        $target->addDataForTemplate(UnitCostMonitor::EVENT_THRESHOLD);
        $this->assertArrayNotHasKey('##unitcost.name##', $target->data);

        $target->addDataForTemplate(UnitCostMonitor::EVENT_THRESHOLD, ['month' => $month]);
        $expected = ['name' => 'Cost per widget', 'unit' => 'widget', 'month' => '2026-02', 'value' => '3.0000',
            'cost' => '300.00', 'quantity' => '100', 'currency' => 'EUR', 'change' => '50 %'];
        foreach ($expected as $tag => $value) {
            $this->assertSame($value, $target->data["##unitcost.$tag##"], $tag);
        }
        $this->assertStringContainsString('id=' . $row['id'], $target->data['##unitcost.url##']);
        $this->assertArrayHasKey('##lang.unitcost.value##', $target->data);

        $target->addDataForTemplate(UnitCostMonitor::EVENT_THRESHOLD, ['month' => ['change' => null] + $month]);
        $this->assertSame('-', $target->data['##unitcost.change##']);

        $this->assertArrayHasKey('description', BusinessMetric::cronInfo(UnitCostMonitor::CRON_NAME));
        $this->assertSame([], BusinessMetric::cronInfo('other'));
    }

    public function testUnitCostPerMonthShowsNumeratorDenominatorAndReasons(): void
    {
        $row = $this->metric();
        UnitCostValues::set((int) $row['id'], '2026-01', 50, UnitCostValues::ORIGIN_MANUAL);
        UnitCostValues::set((int) $row['id'], '2026-02', 100, UnitCostValues::ORIGIN_CSV);
        UnitCostValues::set((int) $row['id'], '2026-03', 100, UnitCostValues::ORIGIN_MANUAL);

        $metric = BusinessMetric::present($row, self::TODAY);
        $months = array_column($metric['months'], null, 'month');

        $this->assertSame('2026-02', $metric['latest']['month']);
        $this->assertSame([300.0, 100.0, 3.0, 50.0], [$metric['latest']['cost'], $metric['latest']['quantity'],
            $metric['latest']['value'], $metric['latest']['change']]);
        $this->assertSame(2.0, $months['2026-01']['value']);
        $this->assertSame([null, UnitCostMath::NO_COST], [$months['2026-03']['value'], $months['2026-03']['reason']]);
        $this->assertSame([null, UnitCostMath::NO_VALUE], [$months['2025-12']['value'], $months['2025-12']['reason']]);

        UnitCostValues::set((int) $row['id'], '2026-02', 0, UnitCostValues::ORIGIN_MANUAL);
        $latest = BusinessMetric::present($row, self::TODAY)['latest'];
        $this->assertSame([null, UnitCostMath::ZERO_VALUE], [$latest['value'], $latest['reason']]);
    }

    public function testASessionThatDoesNotSeeTheWholeMetricGetsNothing(): void
    {
        $row = $this->metric();
        UnitCostValues::set((int) $row['id'], '2026-02', 100, UnitCostValues::ORIGIN_MANUAL);

        Session::changeActiveEntities($this->child, false);
        $metric = BusinessMetric::present($row, self::TODAY);

        $this->assertTrue($metric['restricted']);
        foreach ($metric['months'] as $month) {
            $this->assertSame([null, null, null, UnitCostMath::RESTRICTED], [$month['cost'], $month['quantity'],
                $month['value'], $month['reason']]);
        }
        Session::changeActiveEntities(0, true);
    }

    public function testCountsFromGlpiStayInsideTheMetricEntities(): void
    {
        $suffix = bin2hex(random_bytes(3));
        // Un poste dans chaque entité du périmètre, un à la racine et un supprimé, jamais comptés.
        foreach ([$this->parent, $this->child, 0] as $i => $entity) {
            $this->add(Computer::class, ['name' => "unit-pc-$i-$suffix", 'entities_id' => $entity]);
        }
        $deleted = $this->add(Computer::class, ['name' => "unit-pc-del-$suffix", 'entities_id' => $this->parent]);
        (new Computer())->delete(['id' => $deleted]);
        // Deux comptes habilités dans le périmètre (un inactif), un à la racine.
        foreach ([[$this->child, 1], [$this->parent, 0], [0, 1]] as $i => [$entity, $active]) {
            $user = $this->add(User::class, ['name' => "unit-user-$i-$suffix", 'is_active' => $active]);
            (new Profile_User())->add(['users_id' => $user, 'profiles_id' => 1, 'entities_id' => $entity]);
        }
        $ticket = $this->add(Ticket::class, ['name' => "unit-$suffix", 'content' => 'x',
            'entities_id' => $this->child]);
        // Date de résolution passée : écrite directement, GLPI poserait l'heure courante.
        global $DB;
        $DB->update('glpi_tickets', ['solvedate' => '2026-02-15 10:00:00'], ['id' => $ticket]);
        $search = $this->add(SavedSearch::class, ['name' => "unit-search-$suffix", 'type' => SavedSearch::SEARCH,
            'itemtype' => 'Computer', 'entities_id' => 0, 'is_recursive' => 1, 'is_private' => 1,
            'users_id' => (int) Session::getLoginUserID(), 'url' => '/front/computer.php?is_deleted=0']);
        $active = $_SESSION['glpiactiveentities'];

        $expected = ['computers' => 2, 'users' => 1, 'savedsearch' => 2, 'tickets' => 1];
        foreach ($expected as $source => $count) {
            $row = $this->metric(['source' => $source, 'savedsearches_id' => $search, 'name' => "m $source"]);
            UnitCostValues::compute($row, self::TODAY);
            $values = UnitCostValues::all((int) $row['id']);
            $month = $source === 'tickets' ? '2026-02' : '2026-03';
            $this->assertSame((float) $count, $values[$month]['value'] ?? null, $source);
            $this->assertSame(UnitCostValues::ORIGIN_GLPI, $values[$month]['origin'], $source);
        }
        $this->assertSame($active, $_SESSION['glpiactiveentities'], 'entités de la session rétablies');

        // Changer de source efface les valeurs comptées.
        (new BusinessMetric())->update(['id' => $row['id'], 'source' => 'manual']);
        $this->assertSame([], UnitCostValues::all((int) $row['id']));
    }

    public function testAlertsOfTheLastCompleteMonthAreSentOnceAndCardsAndPagesRender(): void
    {
        $row = $this->metric(['threshold' => '2,5', 'increase_threshold' => 20]);
        $id = (int) $row['id'];
        UnitCostValues::set($id, '2026-01', 100, UnitCostValues::ORIGIN_MANUAL);
        UnitCostValues::set($id, '2026-02', 100, UnitCostValues::ORIGIN_MANUAL);

        $this->assertSame(['checked' => 1, 'alerts' => 2], UnitCostMonitor::check(['id' => $id], self::TODAY, false));
        $this->assertSame(0, UnitCostMonitor::check(['id' => $id], self::TODAY, false)['alerts']);
        $this->assertCount(2, UnitCostMonitor::history($id));

        $metric = BusinessMetric::present($row, self::TODAY);
        $html = TemplateRenderer::getInstance()->render('@finops/_unitcost_table.html.twig', ['metrics' => [$metric]]);
        foreach (['Cost per widget', Display::month('2026-02'), '300.00 EUR', '100 widget', '3.00 EUR'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        // Page complète : fiche d'une métrique saisie (formulaires de valeurs), puis comptée dans GLPI.
        foreach (['manual' => 'name="save_value"', 'tickets' => 'name="compute"'] as $source => $form) {
            $page = TemplateRenderer::getInstance()->render('@finops/unitcosts.html.twig', [
                'tabs' => [], 'page_url' => '/unitcost.php', 'rows' => [$metric], 'history' => [],
                'selected' => ['source' => $source] + $metric, 'creating' => true, 'can_manage' => true,
                'can_purge' => true, 'sources' => BusinessMetric::sources(), 'scopes' => CostBudget::scopes(),
                'levels' => BusinessMetric::levels(), 'entity' => 0,
                'defaults' => ['currency' => 'EUR', 'increase' => 0, 'cost_center_tag' => 'cost-center'],
            ]);
            $this->assertStringContainsString($form, $page, $source);
            $this->assertStringContainsString('name="purge"', $page, $source);
        }

        // Carte : jamais de 0 pour une métrique non calculable (les mois réels n'ont pas de valeur).
        $card = DashboardCards::unitCosts(['label' => 'card']);
        $this->assertNotContains(0, array_column(array_filter($card['data'], 'is_array'), 'number'));

        (new BusinessMetric())->delete(['id' => $id], true);
        $this->assertSame(0, countElementsInTable(UnitCostTables::ALERTS, ['plugin_finops_businessmetrics_id' => $id]));
        $this->assertSame(0, countElementsInTable(UnitCostTables::VALUES, ['plugin_finops_businessmetrics_id' => $id]));
    }
}
