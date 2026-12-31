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

namespace GlpiPlugin\Finops\Tests\Fake;

/**
 * Sorties d'Infracost réduites, bâties sur les sources officielles, montants repris de leur exemple :
 * - format 0.2 : https://github.com/infracost/infracost/blob/master/schema/infracost.schema.json et
 *   cmd/infracost/testdata/breakdown_format_json/breakdown_format_json.golden ;
 * - « scan --json » : https://github.com/infracost/cli/blob/main/internal/format/json.go
 */
final class InfracostSamples
{
    /**
     * @param array<string, mixed> $root Champs de la racine remplacés.
     */
    public static function breakdown(array $root = []): string
    {
        $component = static fn (string $cost): array => ['name' => 'Instance usage', 'unit' => 'hours',
            'hourlyQuantity' => '1', 'monthlyQuantity' => '730', 'price' => '0.768', 'hourlyCost' => '0.768',
            'monthlyCost' => $cost, 'priceNotFound' => false];
        $web = ['name' => 'aws_instance.web_app', 'resourceType' => 'aws_instance', 'metadata' => [],
            'monthlyCost' => '742.64', 'costComponents' => [$component('560.64')], 'subresources' => [
                ['name' => 'ebs_block_device[0]', 'metadata' => [], 'monthlyCost' => '182',
                    'costComponents' => [$component('182')]],
            ]];
        $free = ['name' => 'aws_s3_bucket.usage', 'resourceType' => 'aws_s3_bucket', 'metadata' => [],
            'monthlyCost' => '0'];
        $usage = ['name' => 'aws_lambda_function.hello', 'resourceType' => 'aws_lambda_function', 'metadata' => [],
            'monthlyCost' => null, 'costComponents' => [
                ['monthlyQuantity' => null, 'monthlyCost' => null] + $component('0'),
            ]];
        $partial = ['name' => 'aws_db_instance.db', 'resourceType' => 'aws_db_instance', 'metadata' => [],
            'monthlyCost' => '10.5', 'costComponents' => [$component('10.5')], 'subresources' => [
                ['name' => 'extra', 'metadata' => [], 'monthlyCost' => '0', 'costComponents' => [
                    ['priceNotFound' => true] + $component('0'),
                ]],
            ]];
        $removed = ['monthlyCost' => '-42.5', 'name' => 'aws_instance.old', 'costComponents' => [
            $component('-42.5'),
        ]] + $free;
        $totals = ['totalHourlyCost' => '1', 'totalMonthlyCost' => '753.14', 'totalMonthlyUsageCost' => '0'];

        return (string) json_encode($root + [
            'version' => '0.2', 'metadata' => ['vcsCommitAuthorEmail' => 'personne@example.org'], 'currency' => 'USD',
            'projects' => [[
                'name' => 'infra/web', 'displayName' => '', 'metadata' => ['path' => '.', 'type' => 'terraform_dir'],
                'pastBreakdown' => ['resources' => []] + $totals,
                'breakdown' => ['resources' => [$web, $free, $usage, $partial]] + $totals,
                'diff' => ['resources' => [$web, $removed]] + $totals,
                'summary' => [],
            ]],
            'totalHourlyCost' => '1', 'totalMonthlyCost' => '753.14', 'timeGenerated' => '2026-03-02T10:11:12.13Z',
            'summary' => ['totalUnsupportedResources' => 2],
        ]);
    }

    public static function scan(): string
    {
        $component = static fn (string $cost, bool $unknown = false): array => ['name' => 'Instance usage',
            'unit' => 'hours', 'price' => '0.768', 'quantity' => '730', 'base_monthly_cost' => $cost,
            'usage_monthly_cost' => '0', 'total_monthly_cost' => $cost]
            + ($unknown ? ['usage_unknown' => true, 'usage_based' => true] : []);
        $resource = static fn (string $name, array $more): array => $more + ['name' => $name,
            'type' => 'aws_instance', 'is_supported' => true, 'is_free' => false, 'metadata' => []];

        return (string) json_encode([
            'currency' => 'EUR', 'summary' => ['projects' => 2, 'total_monthly_cost' => '742.64'],
            'projects' => [
                ['project_name' => 'web', 'path' => '.', 'finops_results' => [], 'resources' => [
                    $resource('aws_instance.web_app', ['cost_components' => [$component('560.64')],
                        'subresources' => [$resource('ebs', ['cost_components' => [$component('182')]])]]),
                    $resource('aws_vpc.main', ['is_free' => true]),
                    $resource('custom_thing.x', ['is_supported' => false]),
                ]],
                ['project_name' => 'data', 'path' => 'data', 'finops_results' => [], 'resources' => [
                    $resource('aws_lambda_function.hello', ['cost_components' => [$component('0', true)]]),
                ]],
            ],
        ]);
    }
}
