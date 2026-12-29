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

use GlpiPlugin\Finops\UnitCostMath;
use PHPUnit\Framework\TestCase;

/**
 * Coûts unitaires (issue #167) : jamais de ratio sans dénominateur positif ni sans coût, mois,
 * évolution, alertes et fichier CSV de valeurs. Aucun texte traduit comparé.
 */
final class UnitCostMathTest extends TestCase
{
    public function testMonthsEndWithTheCurrentOneAndCrossYears(): void
    {
        $this->assertSame(['2025-11', '2025-12', '2026-01'], UnitCostMath::months('2026-01-31', 3));
        $this->assertCount(UnitCostMath::MONTHS, UnitCostMath::months('2026-03-31'));
        $this->assertSame(['start' => '2028-02-01', 'end' => '2028-02-29'], UnitCostMath::bounds('2028-02'));
    }

    public function testNoUnitCostWithoutAKnownPositiveDenominatorOrWithoutCost(): void
    {
        $this->assertSame(['value' => 2.5, 'reason' => ''], UnitCostMath::unitCost(100.0, 40.0));
        $this->assertSame(['value' => null, 'reason' => UnitCostMath::NO_VALUE], UnitCostMath::unitCost(100.0, null));
        $this->assertSame(['value' => null, 'reason' => UnitCostMath::ZERO_VALUE], UnitCostMath::unitCost(100.0, 0.0));
        $this->assertSame(['value' => null, 'reason' => UnitCostMath::NO_COST], UnitCostMath::unitCost(null, 40.0));
        // Un coût réellement nul (lignes à zéro) reste un coût.
        $this->assertSame(['value' => 0.0, 'reason' => ''], UnitCostMath::unitCost(0.0, 40.0));
    }

    public function testChangeAndAlertLevels(): void
    {
        $this->assertSame(50.0, UnitCostMath::change(3.0, 2.0));
        $this->assertSame(-25.0, UnitCostMath::change(1.5, 2.0));
        $this->assertNull(UnitCostMath::change(3.0, null));
        $this->assertNull(UnitCostMath::change(null, 2.0));
        $this->assertNull(UnitCostMath::change(3.0, 0.0));

        $both = [UnitCostMath::LEVEL_THRESHOLD, UnitCostMath::LEVEL_INCREASE];
        $this->assertSame($both, UnitCostMath::levels(11.0, 30.0, 10.0, 20));
        $this->assertSame([], UnitCostMath::levels(10.0, 20.0, 10.0, 20));
        $this->assertSame([], UnitCostMath::levels(11.0, 30.0, 0.0, 0));
        $this->assertSame([], UnitCostMath::levels(null, null, 10.0, 20));
    }

    public function testNumbers(): void
    {
        $this->assertSame(1234.5, UnitCostMath::number('1 234,5'));
        $this->assertSame(0.0, UnitCostMath::number('0'));
        foreach (['', '-1', 'abc', '1e9', '=1+1', '1.2.3'] as $bad) {
            $this->assertNull(UnitCostMath::number($bad), $bad);
        }
    }

    public function testCsvFile(): void
    {
        $parsed = UnitCostMath::parseCsv("\xEF\xBB\xBFmonth;value\r\n2026-01;250\n\n2026-02;12,5\n");
        $this->assertSame(['values' => ['2026-01' => 250.0, '2026-02' => 12.5], 'errors' => []], $parsed);

        $this->assertSame(['2026-01' => 3.0], UnitCostMath::parseCsv('2026-01,3')['values']);

        // Mois invalide, valeur négative, mois répété, colonne en trop : signalés par leur ligne.
        $parsed = UnitCostMath::parseCsv("2026-01;1\n2026-13;1\n2026-02;-4\n2026-01;9\n2026-03;1;x\n");
        $this->assertSame([2, 3, 4, 5], $parsed['errors']);
        // Une première ligne avec des chiffres n'est pas un en-tête.
        $this->assertSame([1], UnitCostMath::parseCsv("01/2026;5\n")['errors']);
    }
}
