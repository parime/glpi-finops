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
use GlpiPlugin\Finops\AnomalyMath;
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\DashboardCards;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AnomalyTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Menu;
use PHPUnit\Framework\TestCase;
use QueuedNotification;
use Session;

/**
 * Anomalies de coût (issue #18) à dates fixes, sur des coûts fictifs importés dans deux entités de
 * test : détection limitée aux entités de la session (page) ou sur toutes (tâche automatique),
 * séries séparées par devise, pas de doublon d'une détection à l'autre, anomalie retirée quand elle
 * ne tient plus, notification seulement si elle est activée. Données supprimées à la fin. Aucun
 * texte traduit comparé.
 */
final class CostAnomalyTest extends TestCase
{
    private const PROVIDER = 'finops-test-anomaly';
    private const TODAY = '2026-03-31';
    private const CONTEXT = 'plugin:finops';

    private mixed $right = null;
    private int $entity = 0;
    private int $other = 0;
    /** @var list<int> */
    private array $imports = [];
    /** @var array<string, string> */
    private array $config = [];

    protected function setUp(): void
    {
        $this->right = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] ?? null;
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ | UPDATE;
        $this->config = \Config::getConfigurationValues(self::CONTEXT, [
            'anomaly_factor', 'anomaly_window', 'anomaly_min_amount', 'anomaly_notify',
        ]);
        \Config::setConfigurationValues(self::CONTEXT, [
            'anomaly_factor'     => '3',
            'anomaly_window'     => '28',
            'anomaly_min_amount' => '10',
            'anomaly_notify'     => '0',
        ]);
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->entity = (int) (new Entity())->add(['name' => 'FinOps anomaly ' . $suffix, 'entities_id' => 0]);
        $this->other = (int) (new Entity())->add(['name' => 'FinOps anomaly other ' . $suffix, 'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->other);
        Session::changeActiveEntities(0, true);

        $p = self::PROVIDER;
        // Entité de la session : Compute à 20 EUR par jour du 1er au 30 mars, 200 EUR le 31 ; la même
        // série en dollars, stable (jamais additionnée aux euros) ; Storage stable.
        $csv = "date,provider,account,service,resource,cost,currency\n";
        for ($day = 1; $day <= 31; $day++) {
            $date = sprintf('2026-03-%02d', $day);
            $csv .= "$date,$p-a,acct-1,Compute,vm-1," . ($day === 31 ? 200 : 20) . ",EUR\n";
            $csv .= "$date,$p-a,acct-1,Compute,vm-usd,40,USD\n";
            $csv .= "$date,$p-a,acct-1,Storage,disk-1,5,EUR\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->imports[] = (new CostImporter())->import($parsed, $this->entity, 'anomaly.csv')['import'];

        // Autre entité, hors de la session : la même hausse.
        $csv = "date,provider,account,service,resource,cost,currency\n";
        for ($day = 1; $day <= 31; $day++) {
            $csv .= sprintf('2026-03-%02d', $day) . ",$p-z,acct-z,Compute,vm-z," . ($day === 31 ? 900 : 30) . ",EUR\n";
        }
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->imports[] = (new CostImporter())->import($parsed, $this->other, 'anomaly-other.csv')['import'];

        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        Session::changeActiveEntities(0, true);
        $DB->delete(QueuedNotification::getTable(), ['itemtype' => CostAnomaly::class]);
        $DB->delete(AnomalyTables::ANOMALIES, ['entities_id' => [$this->entity, $this->other]]);
        foreach ($this->imports as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $p = self::PROVIDER;
        $DB->delete(CostTables::LINES, ['provider' => ["$p-a", "$p-z"]]);
        $DB->delete(CostTables::RESOURCES, ['provider' => ["$p-a", "$p-z"]]);
        foreach ([$this->entity, $this->other] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        \Config::setConfigurationValues(self::CONTEXT, $this->config);
        if ($this->right === null) {
            unset($_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        } else {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $this->right;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        global $DB;

        return iterator_to_array($DB->request([
            'FROM'  => AnomalyTables::ANOMALIES,
            'WHERE' => ['entities_id' => [$this->entity, $this->other]],
            'ORDER' => ['entities_id', 'usage_date'],
        ]), false);
    }

    public function testDetectionIsLimitedToTheSessionEntitiesAndSeparatesCurrencies(): void
    {
        $result = CostAnomaly::detect(self::TODAY);

        $this->assertSame(1, $result['added']);
        $this->assertSame(0, $result['notified']);
        $stored = $this->stored();
        $this->assertCount(1, $stored);
        $this->assertSame($this->entity, (int) $stored[0]['entities_id']);
        $this->assertSame(self::PROVIDER . '-a', $stored[0]['provider']);
        $this->assertSame('Compute', $stored[0]['service']);
        $this->assertSame('EUR', $stored[0]['currency']);
        $this->assertSame(self::TODAY, $stored[0]['usage_date']);
        $this->assertEqualsWithDelta(200.0, (float) $stored[0]['amount'], 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $stored[0]['baseline'], 0.0001);
    }

    public function testASecondDetectionAddsNothingAndTheTaskCoversEveryEntity(): void
    {
        CostAnomaly::detect(self::TODAY);
        $again = CostAnomaly::detect(self::TODAY);
        $this->assertSame(0, $again['added']);
        $this->assertSame(0, $again['removed']);
        $this->assertCount(1, $this->stored());

        // Tâche automatique : toutes les entités, y compris celle hors de la session.
        CostAnomaly::detect(self::TODAY, false);
        $stored = $this->stored();
        $this->assertSame([$this->entity, $this->other], array_map('intval', array_column($stored, 'entities_id')));
    }

    public function testAnAnomalyThatNoLongerHoldsIsRemoved(): void
    {
        CostAnomaly::detect(self::TODAY);
        \Config::setConfigurationValues(self::CONTEXT, ['anomaly_min_amount' => '500']);

        $result = CostAnomaly::detect(self::TODAY);
        $this->assertSame(1, $result['removed']);
        $this->assertSame([], $this->stored());
    }

    public function testListingCardAndSeverityStayInTheSessionEntities(): void
    {
        CostAnomaly::detect(self::TODAY, false);

        $listing = CostAnomaly::listing(self::TODAY);
        $this->assertSame(1, $listing['total']);
        $this->assertSame(self::PROVIDER . '-a', $listing['rows'][0]['provider']);
        $this->assertSame(AnomalyMath::SEVERITY_STRONG, $listing['rows'][0]['severity']);
        $this->assertSame(10.0, $listing['rows'][0]['multiple']);
        $this->assertSame(0, CostAnomaly::listing(self::TODAY, AnomalyMath::SEVERITY_MODERATE)['total']);
        $this->assertSame(1, CostAnomaly::recentCount(self::TODAY));
        // Plus d'un mois après : hors de la carte, encore dans la liste.
        $this->assertSame(0, CostAnomaly::recentCount('2026-05-15'));
        $this->assertSame(1, CostAnomaly::listing('2026-05-15')['total']);
    }

    public function testNotificationOnlyWhenTurnedOn(): void
    {
        \Config::setConfigurationValues(self::CONTEXT, ['anomaly_notify' => '1']);

        $result = CostAnomaly::detect(self::TODAY);
        $this->assertSame(1, $result['added']);
        $this->assertSame(1, $result['notified']);
        // Déjà connue : pas de nouvelle notification.
        $this->assertSame(0, CostAnomaly::detect(self::TODAY)['notified']);
    }

    public function testCardAndTaskNeedTheirRightsAndName(): void
    {
        $this->assertNotSame([], CostAnomaly::cronInfo(CostAnomaly::CRON_NAME));
        $this->assertSame([], CostAnomaly::cronInfo('other'));
        $this->assertArrayHasKey('number', DashboardCards::costAnomalies());

        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = 0;
        $this->assertSame([], DashboardCards::costAnomalies());
    }
}
