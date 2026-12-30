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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Import\CommitmentColumns;
use GlpiPlugin\Finops\Import\CsvCostParser;
use PHPUnit\Framework\TestCase;

/**
 * Commitments read from the documented columns of FOCUS, AWS and Azure exports (issue #20). A missing value
 * is a gap, never zero.
 */
final class CommitmentColumnsTest extends TestCase
{
    /**
     * @param array<string, string> $cells
     * @return array<string, string>
     */
    private function read(string $format, array $cells, string $variant = ''): array
    {
        return (new CommitmentColumns($format, array_keys($cells), $variant))->read(array_values($cells));
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $row
     */
    private function assertRow(array $expected, array $row): void
    {
        ksort($expected);
        $row = array_intersect_key($row, $expected);
        ksort($row);
        $this->assertSame($expected, $row);
    }

    public function testFocus(): void
    {
        $line = [
            'ChargeCategory' => 'Usage', 'CommitmentDiscountId' => 'sp-1', 'CommitmentDiscountName' => 'NULL',
            'CommitmentDiscountType' => 'Savings Plan', 'CommitmentDiscountStatus' => 'Used',
            'EffectiveCost'  => '6e-1', 'ListCost' => '1.0',
        ];
        $format = CsvCostParser::FORMAT_FOCUS;
        $this->assertRow([
            'c_id' => 'sp-1', 'c_name' => '', 'c_type' => 'Savings Plan', 'c_used' => '0.600000',
            'c_unused' => '0.000000', 'c_list' => '1.000000', 'c_covered' => '1', 'c_end' => '',
        ], $this->read($format, $line));
        $unused = $this->read($format, ['CommitmentDiscountStatus' => 'Unused'] + $line);
        $this->assertRow(['c_used' => '0.000000', 'c_unused' => '0.600000'], $unused);
        $this->assertArrayNotHasKey('c_usage', $unused, 'What was not used is not usage');

        $plain = $this->read($format, [
            'CommitmentDiscountId' => 'NULL', 'CommitmentDiscountStatus' => 'NULL', 'ListCost' => 'NULL',
        ] + $line);
        $this->assertSame(['c_usage' => '1', 'c_list' => '', 'c_covered' => ''], $plain);
        $this->assertRow(['c_gap' => '1'], $this->read($format, ['CommitmentDiscountStatus' => ''] + $line));
        $this->assertRow(['c_gap' => '1'], $this->read($format, ['EffectiveCost' => ''] + $line));
        $this->assertSame([], $this->read($format, ['ChargeCategory' => 'Purchase'] + $line));
    }

    public function testAwsReservedInstance(): void
    {
        $line = [
            'lineItem/LineItemType' => 'RIFee', 'lineItem/UnblendedCost' => '60',
            'reservation/ReservationARN' => 'arn:aws:ec2:eu-west-3:111122223333:reserved-instances/demo',
            'reservation/StartTime' => '2026-01-10T04:23:14.000Z', 'reservation/EndTime' => '2027-01-10T04:23:13.000Z',
            'reservation/AmortizedUpfrontFeeForBillingPeriod' => '40',
            'reservation/UnusedAmortizedUpfrontFeeForBillingPeriod' => '10', 'reservation/UnusedRecurringFee' => '15',
        ];
        $format = CsvCostParser::FORMAT_AWS_CUR;
        $this->assertRow([
            'c_id' => $line['reservation/ReservationARN'], 'c_begin' => '2026-01-10', 'c_end' => '2027-01-10',
            'c_used' => '75.000000', 'c_unused' => '25.000000',
        ], $this->read($format, $line));
        $gap = $this->read($format, ['reservation/UnusedRecurringFee' => ''] + $line);
        $this->assertRow(['c_gap' => '1'], $gap);
        $this->assertArrayNotHasKey('c_used', $gap);
    }

    public function testAwsSavingsPlanAndUsageInCur2(): void
    {
        $line = [
            'line_item_line_item_type' => 'SavingsPlanRecurringFee', 'line_item_unblended_cost' => '10',
            'savings_plan_savings_plan_a_r_n' => 'arn:aws:savingsplans::111122223333:savingsplan/demo',
            'savings_plan_offering_type' => 'ComputeSavingsPlans',
            'savings_plan_end_time' => '2027-03-01T00:00:00.000Z',
            'savings_plan_total_commitment_to_date' => '10', 'savings_plan_used_commitment' => '8',
            'pricing_public_on_demand_cost' => '12.5',
        ];
        $format = CsvCostParser::FORMAT_AWS_CUR;
        $this->assertRow([
            'c_type' => 'ComputeSavingsPlans', 'c_end' => '2027-03-01', 'c_used' => '8.000000',
            'c_unused' => '2.000000',
        ], $this->read($format, $line));
        $this->assertRow(['c_gap' => '1'], $this->read($format, ['savings_plan_used_commitment' => ''] + $line));
        foreach (['Usage' => '', 'DiscountedUsage' => '1', 'SavingsPlanCoveredUsage' => '1'] as $type => $covered) {
            $this->assertSame(
                ['c_usage' => '1', 'c_list' => '12.500000', 'c_covered' => $covered],
                $this->read($format, ['line_item_line_item_type' => $type] + $line)
            );
        }
        $this->assertSame([], $this->read($format, ['line_item_line_item_type' => 'SavingsPlanNegation'] + $line));
    }

    public function testAzureNeedsTheAmortizedExport(): void
    {
        $line = [
            'Charge Type' => 'Usage', 'PricingModel' => 'Reservation', 'ReservationId' => 'r-1',
            'ReservationName' => 'VM demo', 'Term' => 'P1Y', 'CostInBillingCurrency' => '3',
            'PayGPrice' => '0.5', 'Quantity' => '10',
        ];
        $format = CsvCostParser::FORMAT_AZURE;
        $this->assertRow([
            'c_id' => 'r-1', 'c_name' => 'VM demo', 'c_type' => 'Reservation P1Y', 'c_used' => '3.000000',
            'c_unused' => '0.000000', 'c_list' => '5.000000', 'c_covered' => '1',
        ], $this->read($format, $line, 'amortized'));
        foreach (['', 'actual'] as $variant) {
            $this->assertRow(['c_gap' => '1', 'c_list' => '5.000000'], $this->read($format, $line, $variant));
        }
        $this->assertRow(
            ['c_used' => '0.000000', 'c_unused' => '3.000000'],
            $this->read($format, ['Charge Type' => 'UnusedReservation'] + $line, 'amortized')
        );
        $plan = ['PricingModel' => 'SavingsPlan', 'BenefitId' => 'b-1', 'BenefitName' => 'Plan'] + $line;
        $this->assertRow(['c_id' => 'b-1', 'c_name' => 'Plan'], $this->read($format, $plan, 'amortized'));
        $this->assertSame([], $this->read($format, ['Charge Type' => 'Purchase'] + $line));
    }

    public function testAzurePublicPrice(): void
    {
        $line = ['ChargeType' => 'Usage', 'PricingModel' => 'OnDemand', 'PayGPrice' => '2', 'Quantity' => '3'];
        $format = CsvCostParser::FORMAT_AZURE;
        $this->assertSame(['c_usage' => '1', 'c_list' => '6.000000', 'c_covered' => ''], $this->read($format, $line));
        $this->assertRow(['c_list' => ''], $this->read($format, ['PricingModel' => 'Spot'] + $line));
        $this->assertRow(['c_list' => ''], $this->read($format, $line + ['PricingCurrency' => 'USD']));
        $this->assertRow(['c_list' => '7.000000'], $this->read($format, $line + [
            'PricingCurrency' => 'USD', 'paygCostInBillingCurrency' => '7',
        ]));
        $this->assertRow(['c_covered' => '1'], $this->read($format, ['PricingModel' => 'FlexPlan'] + $line));
    }

    public function testOtherFilesSayNothing(): void
    {
        $this->assertSame([], $this->read(CsvCostParser::FORMAT_CSV, ['date' => '2026-01-01', 'cost' => '1']));
    }
}
