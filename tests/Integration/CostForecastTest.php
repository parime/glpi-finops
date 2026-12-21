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
use GlpiPlugin\Finops\CostForecast;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\ForecastMath;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Menu;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Prévisions et tendances (issue #17) à date fixe, sur des coûts fictifs importés dans deux entités
 * de test : entités de la session seulement, une prévision par devise, coûts postérieurs à la date
 * de référence ignorés. Données supprimées à la fin. Aucun texte traduit comparé.
 */
final class CostForecastTest extends TestCase
{
    private const PROVIDER = 'finops-test-forecast';
    private const TODAY = '2026-04-10';

    private mixed $right = null;
    private int $entity = 0;
    private int $other = 0;
    /** @var list<int> */
    private array $imports = [];

    protected function setUp(): void
    {
        $this->right = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] ?? null;
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = (int) (new Entity())->add(['name' => 'FinOps forecast ' . $suffix, 'entities_id' => 0]);
        $this->other = (int) (new Entity())->add(['name' => 'FinOps forecast other ' . $suffix, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->other);
        Session::changeActiveEntities(0, true);

        // Compute : 100, 110, 120 de janvier à mars puis 5 par jour du 1er au 10 avril ; Storage : 50
        // par mois de janvier à mars ; 30 USD en mars ; une ligne après la date de référence.
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency\n"
            . "2026-01-01,$p-a,acct-1,Compute,vm-1,100,EUR\n"
            . "2026-02-01,$p-a,acct-1,Compute,vm-1,110,EUR\n"
            . "2026-03-01,$p-a,acct-1,Compute,vm-1,120,EUR\n"
            . "2026-01-01,$p-b,acct-2,Storage,disk-1,50,EUR\n"
            . "2026-02-01,$p-b,acct-2,Storage,disk-1,50,EUR\n"
            . "2026-03-01,$p-b,acct-2,Storage,disk-1,50,EUR\n"
            . "2026-03-01,$p-c,acct-3,Compute,vm-usd,30,USD\n"
            . "2026-04-20,$p-a,acct-1,Compute,vm-1,9999,EUR\n";
        for ($day = 1; $day <= 10; $day++) {
            $csv .= sprintf('2026-04-%02d', $day) . ",$p-a,acct-1,Compute,vm-1,5,EUR\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->imports[] = (new CostImporter())->import($parsed, $this->entity, 'forecast.csv')['import'];

        $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency\n2026-04-05,$p-z,acct-z,Compute,vm-z,99999,EUR\n"
        );
        $this->imports[] = (new CostImporter())->import($parsed, $this->other, 'forecast-other.csv')['import'];

        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $p = self::PROVIDER;
        $DB->delete(CostTables::LINES, ['provider' => ["$p-a", "$p-b", "$p-c", "$p-z"]]);
        $DB->delete(CostTables::RESOURCES, ['provider' => ["$p-a", "$p-b", "$p-c", "$p-z"]]);
        foreach ([$this->entity, $this->other] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        if ($this->right === null) {
            unset($_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        } else {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $this->right;
        }
    }

    public function testOneForecastPerCurrencyInTheSessionEntities(): void
    {
        $reports = CostForecast::report(self::TODAY);

        $this->assertSame(['EUR', 'USD'], array_column($reports, 'currency'));
        $eur = $reports[0];
        $this->assertSame('2026-04-10', $eur['last_date']);
        $this->assertSame('2026-04', $eur['last_month']);
        $this->assertSame(['2026-01' => 150.0, '2026-02' => 160.0, '2026-03' => 170.0], $eur['history']);
        $this->assertIsArray($eur['month_end']);
        $this->assertSame(50.0, $eur['month_end']['consumed']);
        $this->assertSame(150.0, $eur['month_end']['projected']);
        // Droite 150, 160, 170 prolongée après avril (projeté à part) : 190, 200, 210.
        $this->assertSame(['2026-05', '2026-06', '2026-07'], array_column($eur['forecast'], 'month'));
        $this->assertSame([190.0, 200.0, 210.0], array_column($eur['forecast'], 'value'));
        $this->assertSame(ForecastMath::UP, $eur['trend']['direction'] ?? '');

        $this->assertSame([self::PROVIDER . '-a', self::PROVIDER . '-b'], array_column($eur['providers'], 'name'));
        $this->assertSame(ForecastMath::UP, $eur['providers'][0]['trend']['direction'] ?? '');
        $this->assertSame(ForecastMath::STABLE, $eur['providers'][1]['trend']['direction'] ?? '');
        $this->assertSame(['Compute', 'Storage'], array_column($eur['services'], 'name'));

        // Dollars : un seul mois, jamais additionné aux euros ; pas assez d'historique pour prévoir.
        $usd = $reports[1];
        $this->assertSame([], $usd['forecast']);
        $this->assertNull($usd['trend']);
    }

    public function testOnlyTheReferenceDateLimitsTheCosts(): void
    {
        // Le 20 avril, la ligne de 9999 EUR compte.
        $eur = CostForecast::report('2026-04-20')[0];
        $this->assertSame('2026-04-20', $eur['last_date']);
        $this->assertSame(10049.0, $eur['month_end']['consumed'] ?? null);
        // Avant tout coût : rien.
        $this->assertSame([], CostForecast::report('2025-12-31'));
    }
}
