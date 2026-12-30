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

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\VirtualTagMath;
use PHPUnit\Framework\TestCase;

/**
 * Règles des étiquettes virtuelles (issue #168) sans base : lecture du formulaire, bornes, ordre,
 * comparaisons, valeur par défaut, et région lue dans les fichiers sans changer la clé d'import.
 */
final class VirtualTagMathTest extends TestCase
{
    /**
     * @param array<string, string> $condition
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $condition, string $value, array $row = []): array
    {
        return $row + [
            'conditions' => [$condition + ['key' => '', 'operator' => 'is']], 'mode' => 'fixed', 'value' => $value,
        ];
    }

    /**
     * @return array{rules: list<mixed>, error: string, line: int}
     */
    private static function parse(mixed $input): array
    {
        return VirtualTagMath::parse(VirtualTagMath::rows($input));
    }

    public function testRulesFollowTheOrderAndSkipEmptyRows(): void
    {
        $parsed = self::parse([
            self::row(['field' => 'service', 'value' => 'Compute'], 'second', ['position' => '20']),
            self::row(['field' => ''], ''),
            self::row(['field' => 'provider', 'value' => 'aws; Azure ;AWS;'], 'first', ['position' => '5']),
            self::row(['field' => 'account', 'value' => 'x'], 'last', ['position' => 'abc']),
        ]);
        $this->assertSame('', $parsed['error']);
        $this->assertSame(['first', 'second', 'last'], array_column($parsed['rules'], 'value'));
        $this->assertSame(['AWS', 'Azure'], $parsed['rules'][0]['conditions'][0]['values']);

        // Aller et retour par la base et par le formulaire.
        $json = (string) json_encode($parsed['rules']);
        $this->assertSame($parsed['rules'], VirtualTagMath::decode($json));
        $rows = VirtualTagMath::toRows($parsed['rules']);
        $this->assertSame(['10', '20', '30'], array_column($rows, 'position'));
        $this->assertCount(VirtualTagMath::MAX_CONDITIONS, $rows[0]['conditions']);
        $this->assertSame($parsed['rules'], self::parse($rows)['rules']);
        foreach ([null, '', 'x', '{"a":1}', '[{"conditions":[3]}]', '[1]'] as $broken) {
            $this->assertSame([], VirtualTagMath::decode($broken));
        }
    }

    public function testIncompleteOrTooLongInputIsRefused(): void
    {
        $ok = self::row(['field' => 'service', 'value' => 'a'], 'v');
        $cases = [
            VirtualTagMath::E_NO_RULE         => [],
            VirtualTagMath::E_NO_CONDITION    => [self::row(['field' => 'bogus', 'value' => 'a'], 'v')],
            VirtualTagMath::E_NO_KEY          => [self::row(['field' => 'tag', 'value' => 'a'], 'v')],
            VirtualTagMath::E_NO_VALUE        => [self::row(['field' => 'service', 'value' => ' ; '], 'v')],
            VirtualTagMath::E_NO_RESULT       => [self::row(['field' => 'service', 'value' => 'a'], '')],
            VirtualTagMath::E_TOO_MANY_VALUES => [
                self::row([
                    'field' => 'service', 'value' => implode(';', range(1, VirtualTagMath::MAX_VALUES + 1)),
                ], 'v'),
            ],
            VirtualTagMath::E_TOO_MANY_RULES  => array_fill(0, VirtualTagMath::MAX_RULES + 1, $ok),
        ];
        foreach ($cases as $error => $rows) {
            $parsed = self::parse($rows);
            $this->assertSame($error, $parsed['error']);
            $this->assertSame([], $parsed['rules']);
        }
        $this->assertSame(2, self::parse([$ok, self::row(['field' => 'service', 'value' => 'a'], '')])['line']);

        // Formes inattendues : jamais autre chose que du texte borné.
        $this->assertSame([], VirtualTagMath::rows('x'));
        $rows = VirtualTagMath::rows(['x', [
            'position' => ['1'], 'conditions' => [['field' => ['a'], 'value' => str_repeat('é', 5000)], 'y'],
            'value' => ['z'],
        ]]);
        $this->assertCount(1, $rows);
        $this->assertSame(['', '', ''], [$rows[0]['position'], $rows[0]['conditions'][0]['field'], $rows[0]['value']]);
        $this->assertSame(VirtualTagMath::MAX_INPUT, mb_strlen($rows[0]['conditions'][0]['value']));
        // Opérateur et mode inconnus : égalité, valeur fixe.
        $rule = self::parse([
            self::row(['field' => 'service', 'operator' => 'regex', 'value' => '.*'], 'v', ['mode' => 'sql']),
        ])['rules'][0];
        $this->assertSame(['is', 'fixed'], [$rule['conditions'][0]['operator'], $rule['mode']]);
    }

    /**
     * @param array<string, mixed> $condition
     */
    private static function fits(array $condition): bool
    {
        $result = VirtualTagMath::resolve(
            self::definition([['conditions' => [$condition + ['key' => '', 'values' => []]], 'mode' => 'fixed',
                'value' => 'yes']]),
            ['provider' => 'aws', 'service' => 'Élastic Compute', 'resource' => 'vm-shop-01', 'region' => ''],
            ['Env' => 'PRD', 'empty' => ''],
            ['asset_group' => ['IT > Web', 'IT > Data']]
        );

        return $result['value'] === 'yes';
    }

    /**
     * @param list<mixed> $rules
     * @return array{name: string, fallback: string, default_value: string, rules: list<mixed>}
     */
    private static function definition(array $rules, string $fallback = 'none', string $default = ''): array
    {
        return ['name' => 'env', 'fallback' => $fallback, 'default_value' => $default, 'rules' => $rules];
    }

    public function testComparisonsIgnoreCaseAndNeverInterpretPatterns(): void
    {
        $true = [
            ['field' => 'provider', 'operator' => 'is', 'values' => ['x', 'AWS']],
            ['field' => 'service', 'operator' => 'starts', 'values' => ['élastic']],
            ['field' => 'resource', 'operator' => 'contains', 'values' => ['SHOP']],
            ['field' => 'resource', 'operator' => 'ends', 'values' => ['-01']],
            ['field' => 'region', 'operator' => 'empty'],
            ['field' => 'asset', 'operator' => 'empty'],
            ['field' => 'provider', 'operator' => 'filled'],
            ['field' => 'tag', 'key' => 'ENV', 'operator' => 'is', 'values' => ['prd']],
            ['field' => 'tag', 'key' => 'empty', 'operator' => 'empty'],
            ['field' => 'asset_group', 'operator' => 'is', 'values' => ['it > data']],
        ];
        foreach ($true as $condition) {
            $this->assertTrue(self::fits($condition), (string) json_encode($condition));
        }
        $false = [
            ['field' => 'resource', 'operator' => 'is', 'values' => ['vm-.*', 'vm-%']],
            ['field' => 'resource', 'operator' => 'contains', 'values' => ['.', '%']],
            ['field' => 'region', 'operator' => 'filled'],
            ['field' => 'provider', 'operator' => 'empty'],
            ['field' => 'asset_location', 'operator' => 'is', 'values' => ['paris']],
        ];
        foreach ($false as $condition) {
            $this->assertFalse(self::fits($condition), (string) json_encode($condition));
        }
        if (class_exists(\Normalizer::class)) {
            $this->assertSame('equipe', VirtualTagMath::fold(' Équipe '));
        }
    }

    public function testFirstRuleWinsThenTheFallback(): void
    {
        $service = static fn (string $value): array => [
            'field' => 'service', 'key' => '', 'operator' => 'is', 'values' => [$value],
        ];
        $rules = [
            ['conditions' => [$service('a'), ['field' => 'provider', 'key' => '', 'operator' => 'is',
                'values' => ['aws']]], 'mode' => 'fixed', 'value' => 'both'],
            ['conditions' => [$service('a')], 'mode' => 'tag', 'value' => 'team'],
            ['conditions' => [$service('a')], 'mode' => 'fixed', 'value' => 'third'],
        ];
        $resolve = static fn (array $line, array $tags, string $fallback = 'none', string $default = ''): array
            => array_values(VirtualTagMath::resolve(self::definition($rules, $fallback, $default), $line, $tags, []));
        $this->assertSame(['both', 0], $resolve(['service' => 'a', 'provider' => 'aws'], ['team' => 'red']));
        $this->assertSame(['red', 1], $resolve(['service' => 'a', 'provider' => 'x'], ['Team' => 'red']));
        // Étiquette à recopier absente : la règle suivante est essayée.
        $this->assertSame(['third', 2], $resolve(['service' => 'a', 'provider' => 'x'], []));
        $other = ['service' => 'b'];
        $this->assertSame(['', 'none'], $resolve($other, ['env' => 'kept']));
        $this->assertSame(['kept', 'provider'], $resolve($other, ['ENV' => 'kept'], 'provider'));
        $this->assertSame(['', 'none'], $resolve($other, [], 'provider'));
        $this->assertSame(['rest', 'default'], $resolve($other, ['env' => 'x'], 'default', 'rest'));
        $this->assertSame(['', 'none'], $resolve($other, [], 'default'));

        $this->assertTrue(VirtualTagMath::uses(self::definition($rules), ['provider']));
        $this->assertFalse(VirtualTagMath::uses(self::definition($rules), VirtualTagMath::ASSET_FIELDS));
        $tags = ['ENV' => 'a', 'app' => 'x'];
        $this->assertSame(['app' => 'x', 'env' => 'new'], VirtualTagMath::replace($tags, 'env', 'new'));
        $this->assertSame(['app' => 'x'], VirtualTagMath::replace($tags, 'env', ''));
    }

    public function testRegionIsReadWithoutChangingTheImportKey(): void
    {
        $parser = new CsvCostParser('EUR', 1048576);
        $with = $parser->parseString("date,provider,cost,region\n2026-01-02,aws,5,eu-west-3\n")['rows'][0];
        $without = $parser->parseString("date,provider,cost\n2026-01-02,aws,5\n")['rows'][0];
        $this->assertSame(['eu-west-3', ''], [$with['region'], $without['region']]);
        $this->assertSame($without['source_key'], $with['source_key']);

        $expected = [
            'focus-1.0-extract.csv'       => 'us-west-2',
            'aws-cur-legacy-sample.csv'   => 'eu-west-3',
            'aws-cur-2.0-sample.csv'      => 'eu-west-3',
            'azure-ea-actual-sample.csv'  => 'westeurope',
            'azure-mca-amortized-sample.csv' => '',
        ];
        foreach ($expected as $file => $region) {
            $rows = $parser->parseFile(dirname(__DIR__) . '/fixtures/' . $file)['rows'];
            $this->assertSame($region, $rows[0]['region'], $file);
        }
    }
}
