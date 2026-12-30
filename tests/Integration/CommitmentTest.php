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
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\CommitmentContract;
use GlpiPlugin\Finops\CommitmentReport;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CommitmentTables;
use GlpiPlugin\Finops\Install\CostTables;
use Infocom;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Commitments (issue #20) in a real GLPI: utilization, coverage and end dates from an AWS report, and the
 * GLPI contract that only a click creates.
 */
final class CommitmentTest extends TestCase
{
    private const RI = 'arn:aws:ec2:eu-west-3:111122223333:reserved-instances/finops-demo';
    private const HEADER = 'lineItem/LineItemType,lineItem/UsageStartDate,lineItem/ProductCode,'
        . 'lineItem/UnblendedCost,lineItem/CurrencyCode,reservation/ReservationARN,reservation/StartTime,'
        . 'reservation/EndTime,reservation/AmortizedUpfrontFeeForBillingPeriod,'
        . 'reservation/UnusedAmortizedUpfrontFeeForBillingPeriod,reservation/UnusedRecurringFee,'
        . 'pricing/publicOnDemandCost';

    private int $entity;

    /** @var list<int> */
    private array $contracts = [];

    /** @var array<string, mixed> */
    private array $profile = [];

    protected function setUp(): void
    {
        Session::changeActiveEntities(0, true);
        $this->profile = $_SESSION['glpiactiveprofile'];
        $this->entity = (int) (new Entity())->add(['name' => 'finops commitment ' . uniqid(), 'entities_id' => 0]);
        $this->assertGreaterThan(0, $this->entity);
        Session::changeActiveEntities($this->entity, false);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION['glpiactiveprofile'] = $this->profile;
        ClosedMonth::reopen([$this->entity], '2026-01');
        Session::changeActiveEntities(0, true);
        $tables = [CommitmentTables::USAGES, CommitmentTables::CONTRACTS, CostTables::LINES, CostTables::IMPORTS];
        foreach ($tables as $table) {
            $DB->delete($table, ['entities_id' => $this->entity]);
        }
        foreach ($this->contracts as $id) {
            (new Contract())->delete(['id' => $id], true);
        }
        (new Entity())->delete(['id' => $this->entity], true);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @return array{import: int, created: int, known: int, rejected: int, frozen: int}
     */
    private function import(string ...$lines): array
    {
        $parsed = (new CsvCostParser())->parseString(self::HEADER . "\n" . implode("\n", $lines));
        $this->assertNull($parsed['fatal']);
        $this->assertSame(0, $parsed['rejected']);

        return (new CostImporter())->import($parsed, $this->entity, 'cur.csv', $parsed['format']);
    }

    private function fee(string $arn, string $unused = '15', string $end = '2027-01-10T00:00:00Z'): string
    {
        return 'RIFee,2026-01-01T00:00:00Z,AmazonEC2,60,USD,' . $arn . ',2026-01-10T00:00:00Z,' . $end
            . ',40,10,' . $unused . ',';
    }

    public function testUtilizationAndCoverage(): void
    {
        $lines = [
            $this->fee(self::RI),
            $this->fee('arn:aws:dynamodb:eu-west-3:111122223333:reserved/no-data', '', ''),
            'DiscountedUsage,2026-01-02T00:00:00Z,AmazonEC2,0,USD,' . self::RI . ',,,,,,30',
            'Usage,2026-01-02T00:00:00Z,AmazonEC2,10,USD,,,,,,,10',
            'Usage,2026-01-02T00:00:00Z,AmazonEC2,3,USD,,,,,,,',
            'Usage,2026-01-02T00:00:00Z,Marketplace,3,USD,,,,,,,',
        ];
        $import = $this->import(...$lines);
        $this->assertSame(6, $import['created']);
        $this->assertSame(6, $this->import(...$lines)['known']);

        $this->assertSame(['2026-01'], CommitmentReport::months());
        $rows = CommitmentReport::utilization('2026-01');
        $this->assertSame(['finops-demo', 'no-data'], array_column($rows, 'name'));
        $this->assertSame([75.0, 25.0, 0.75], [$rows[0]['used'], $rows[0]['unused'], $rows[0]['rate']]);
        $this->assertSame([null, null, null], [$rows[1]['used'], $rows[1]['unused'], $rows[1]['rate']]);

        $coverage = CommitmentReport::coverage('2026-01');
        $this->assertSame(['AmazonEC2', 'Marketplace'], array_column($coverage, 'service'));
        $this->assertSame([40.0, 30.0, 0.75, 1], [
            $coverage[0]['total'], $coverage[0]['covered'], $coverage[0]['rate'], $coverage[0]['gaps'],
        ]);
        $this->assertNull($coverage[1]['rate']);

        $html = TemplateRenderer::getInstance()->render('@finops/commitments.html.twig', [
            'tabs' => [], 'page_url' => '', 'optimization_url' => '', 'import_url' => '',
            'months' => ['2026-01'], 'month' => '2026-01', 'max_rows' => 200, 'soon_days' => 90,
            'utilization' => $rows, 'utilization_count' => 2, 'coverage' => $coverage, 'coverage_count' => 2,
            'ends' => CommitmentReport::ends('2026-12-01'),
        ]);
        $this->assertStringContainsString('75.0 %', $html);
        $this->assertStringContainsString('name="create_contract"', $html);
        $this->assertDoesNotMatchRegularExpression('/\D0\.0 %/', $html);

        Session::changeActiveEntities(0, false);
        $this->assertSame([], array_filter(
            CommitmentReport::utilization('2026-01'),
            static fn (array $row): bool => $row['commitment'] === self::RI
        ), 'Another entity sees nothing');
        Session::changeActiveEntities($this->entity, false);

        $this->assertTrue((new CostImport())->delete(['id' => $import['import']], true));
        $this->assertSame([], CommitmentReport::months());
    }

    public function testClosedMonthDoesNotChange(): void
    {
        ClosedMonth::close([$this->entity], '2026-01', 0, 0, '2026-02-01 00:00:00');
        $this->assertSame(1, $this->import($this->fee(self::RI))['frozen']);
        $this->assertSame([], CommitmentReport::months());
    }

    public function testContractIsCreatedOnceAndOnlyOnRequest(): void
    {
        $this->import($this->fee(self::RI));
        $contracts = countElementsInTable(Contract::getTable());
        $ends = CommitmentReport::ends('2026-12-11');
        $this->assertCount(1, $ends);
        $this->assertSame(['2027-01-10', 30, null, true], [
            $ends[0]['end'], $ends[0]['days'], $ends[0]['contract'], $ends[0]['can_create'],
        ]);
        $this->assertSame([], CommitmentReport::ends('2028-01-01'));
        $this->assertSame($contracts, countElementsInTable(Contract::getTable()), 'Reading creates nothing');

        $this->assertSame(0, CommitmentContract::create($this->entity, 'aws', 'unknown')['id']);
        $result = CommitmentContract::create($this->entity, 'aws', self::RI);
        $this->contracts[] = $result['id'];
        $this->assertTrue($result['created']);
        $contract = new Contract();
        $this->assertTrue($contract->getFromDB($result['id']));
        $this->assertSame([$this->entity, '2026-01-11', 12, self::RI], [
            (int) $contract->fields['entities_id'], $contract->fields['begin_date'],
            (int) $contract->fields['duration'], $contract->fields['num'],
        ]);
        $_SESSION['glpidate_format'] = 0;
        $this->assertSame('2027-01-10', Infocom::getWarrantyExpir('2026-01-11', 12));

        $this->assertSame(['id' => $result['id'], 'created' => false], CommitmentContract::create(
            $this->entity,
            'aws',
            self::RI
        ));
        $this->assertNotSame('', CommitmentReport::ends('2026-12-11')[0]['contract']['url']);
        $_SESSION['glpiactiveprofile']['contract'] = 0;
        $this->assertSame(['name' => '', 'url' => ''], CommitmentReport::ends('2026-12-11')[0]['contract']);
        $this->assertFalse(CommitmentContract::canCreateIn($this->entity));
        $_SESSION['glpiactiveprofile'] = $this->profile;
        $contract->delete(['id' => $result['id']], true);
        $this->assertNull(CommitmentReport::ends('2026-12-11')[0]['contract']);
    }

    public function testDatesEndOnTheEndDate(): void
    {
        $this->assertSame(
            ['begin_date' => '2024-01-11', 'duration' => 36],
            CommitmentContract::dates('2024-01-11', '2027-01-10')
        );
        $year = CommitmentContract::dates('', '2027-01-10');
        $this->assertSame(['begin_date' => '2026-01-11', 'duration' => 12], $year);
        $this->assertSame(
            ['begin_date' => '2027-03-01', 'duration' => 1],
            CommitmentContract::dates('2027-03-01', '2027-03-31')
        );
        $this->assertNull(CommitmentReport::rate(5.0, 0.0));
        $this->assertNull(CommitmentReport::rate(-5.0, 10.0));
        $this->assertSame(0.0, CommitmentReport::rate(0.0, 10.0));
    }
}
