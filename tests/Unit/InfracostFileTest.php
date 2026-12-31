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

use GlpiPlugin\Finops\Pricing\InfracostFile;
use GlpiPlugin\Finops\Tests\Fake\InfracostSamples;
use PHPUnit\Framework\TestCase;

/** Fichiers JSON d'Infracost, d'après son schéma et son code (sources dans tests/Fake/InfracostSamples.php). */
final class InfracostFileTest extends TestCase
{
    public function testTheWholeInfrastructureIsReadWithoutInventingAPrice(): void
    {
        $file = InfracostFile::parse(InfracostSamples::breakdown(), InfracostFile::MODE_ALL);

        $this->assertSame('', $file['error']);
        $this->assertSame('USD', $file['currency']);
        $this->assertSame('2026-03-02', $file['date']);
        $this->assertSame(1, $file['free']);
        $this->assertSame(2, $file['unsupported']);
        $this->assertSame([
            // Le montant de la ressource comprend déjà ses sous-ressources : il n'est pas additionné de nouveau.
            ['name' => 'aws_instance.web_app', 'detail' => 'aws_instance', 'price' => 742.64, 'partial' => false],
            ['name' => 'aws_lambda_function.hello', 'detail' => 'aws_lambda_function', 'price' => null,
                'partial' => false],
            ['name' => 'aws_db_instance.db', 'detail' => 'aws_db_instance', 'price' => 10.5, 'partial' => true],
        ], $file['rows']);
    }

    public function testOnlyTheChangeIsReadWithWhatItRemoves(): void
    {
        $file = InfracostFile::parse(InfracostSamples::breakdown(), InfracostFile::MODE_CHANGE);
        $this->assertSame([742.64, -42.5], array_column($file['rows'], 'price'));
    }

    public function testTheScanFormatAddsTheComponentsOfEachResource(): void
    {
        $file = InfracostFile::parse(InfracostSamples::scan(), InfracostFile::MODE_ALL);

        $this->assertSame('', $file['error']);
        $this->assertSame('EUR', $file['currency']);
        $this->assertSame('', $file['date']);
        $this->assertSame([1, 1], [$file['free'], $file['unsupported']]);
        $this->assertCount(2, $file['rows']);
        $this->assertEqualsWithDelta(742.64, $file['rows'][0]['price'], 0.0001);
        $this->assertSame('aws_instance - web', $file['rows'][0]['detail']);
        $this->assertNull($file['rows'][1]['price']);
        $this->assertSame(
            InfracostFile::E_NO_CHANGE,
            InfracostFile::parse(InfracostSamples::scan(), InfracostFile::MODE_CHANGE)['error']
        );
    }

    public function testAnythingElseIsRefusedWithItsReason(): void
    {
        $bad = [
            InfracostFile::E_JSON     => '{"version": ',
            InfracostFile::E_FORMAT   => '{"version": "0.2", "currency": "USD", "projects": []}',
            InfracostFile::E_VERSION  => InfracostSamples::breakdown(['version' => '9.9']),
            InfracostFile::E_CURRENCY => InfracostSamples::breakdown(['currency' => '<b>']),
        ];
        foreach ($bad as $error => $content) {
            $file = InfracostFile::parse($content, InfracostFile::MODE_ALL);
            $this->assertSame([$error, []], [$file['error'], $file['rows']]);
            $this->assertNotSame('', InfracostFile::errorLabel($error));
        }
        $shapes = [
            [['name' => 'x', 'breakdown' => null]],
            [['name' => 'x', 'breakdown' => ['resources' => ['text']]]],
            [['name' => 'x', 'breakdown' => ['resources' => [['monthlyCost' => '3']]]]],
            ['text'],
        ];
        foreach ($shapes as $projects) {
            $content = InfracostSamples::breakdown(['projects' => $projects]);
            $this->assertSame(InfracostFile::E_FORMAT, InfracostFile::parse($content, 'breakdown')['error']);
        }
        $many = array_fill(0, InfracostFile::MAX_ROWS + 1, ['name' => 'vm', 'monthlyCost' => '1']);
        $content = InfracostSamples::breakdown(['projects' => [['breakdown' => ['resources' => $many]]]]);
        $this->assertSame(InfracostFile::E_TOO_MANY, InfracostFile::parse($content, 'breakdown')['error']);
        $this->assertNotSame('', InfracostFile::errorLabel(InfracostFile::E_TOO_MANY));
        $this->assertNotSame('', InfracostFile::errorLabel(InfracostFile::E_NO_CHANGE));
    }

    public function testAnUnreadableAmountIsAnUnknownPrice(): void
    {
        foreach (['1e9', 'abc', '99999999999999999', 12] as $amount) {
            $resources = [['name' => 'vm', 'monthlyCost' => $amount]];
            $content = InfracostSamples::breakdown(['projects' => [['breakdown' => ['resources' => $resources]]]]);
            $this->assertNull(InfracostFile::parse($content, 'breakdown')['rows'][0]['price']);
        }
    }
}
