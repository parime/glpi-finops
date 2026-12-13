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

use GlpiPlugin\Finops\AccountingCsv;
use GlpiPlugin\Finops\AllocationMath;
use PHPUnit\Framework\TestCase;

/**
 * Répartition des coûts (issue #7) sur des données fictives, sans base : axes, coûts partagés, clé
 * manuelle, répartition directe, au prorata, à parts égales et selon la clé, non réparti visible.
 */
final class AllocationMathTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function line(string $tags = '', string $service = 'Compute'): array
    {
        return [
            'entities_id' => 7, 'provider' => 'cloud-demo', 'account' => 'acct-1', 'service' => $service,
            'tags' => $tags,
        ];
    }

    public function testDimensionValueReadsTheLine(): void
    {
        $line = self::line((string) json_encode(['Cost-Center' => ' CC1 ', 'app' => 'Shop']));
        $this->assertSame('7', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_ENTITY, ''));
        $center = AllocationMath::DIMENSION_COST_CENTER;
        $this->assertSame('CC1', AllocationMath::dimensionValue($line, $center, 'cost-center'));
        $this->assertSame('Shop', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_TAG, 'APP'));
        $this->assertSame('', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_TAG, 'team'));
        $this->assertSame('Compute', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_SERVICE, ''));
        $this->assertSame('cloud-demo', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_PROVIDER, ''));
        $this->assertSame('acct-1', AllocationMath::dimensionValue($line, AllocationMath::DIMENSION_ACCOUNT, ''));
        // Ligne sans étiquette : non affectée.
        $this->assertSame('', AllocationMath::dimensionValue(self::line(), $center, 'cost-center'));
        $this->assertSame('', AllocationMath::dimensionValue($line, 'unknown', ''));
        $this->assertSame('cc1', AllocationMath::groupKey(' CC1 '));
    }

    public function testSharedScopesMatchLikeBudgets(): void
    {
        $line = self::line((string) json_encode(['cost-center' => 'CC-Shared', 'shared' => 'Yes']), 'Network');
        $this->assertFalse(AllocationMath::matchesShared($line, AllocationMath::SHARED_NONE, 'x', 'cost-center'));
        $this->assertTrue(AllocationMath::matchesShared($line, 'provider', 'cloud-demo', 'cost-center'));
        $this->assertFalse(AllocationMath::matchesShared($line, 'provider', 'other', 'cost-center'));
        $this->assertTrue(AllocationMath::matchesShared($line, 'account', 'acct-1', 'cost-center'));
        $this->assertTrue(AllocationMath::matchesShared($line, 'service', 'Network', 'cost-center'));
        $this->assertTrue(AllocationMath::matchesShared($line, 'cost_center', 'cc-shared', 'cost-center'));
        $this->assertTrue(AllocationMath::matchesShared($line, 'tag', 'shared=yes', 'cost-center'));
        $this->assertFalse(AllocationMath::matchesShared($line, 'tag', 'shared=no', 'cost-center'));
        $this->assertFalse(AllocationMath::matchesShared($line, 'tag', '=yes', 'cost-center'));
        $this->assertFalse(AllocationMath::matchesShared($line, 'provider', '', 'cost-center'));
    }

    public function testManualKeyIsParsedAndBounded(): void
    {
        $keys = AllocationMath::parseKeys("CC1=60\ncc1 = 5 ; CC2=25,5%\n\n");
        $this->assertSame(
            ['cc1' => ['label' => 'CC1', 'percent' => 65.0], 'cc2' => ['label' => 'CC2', 'percent' => 25.5]],
            $keys
        );
        $this->assertSame("CC1=65\nCC2=25.5", AllocationMath::formatKeys($keys));
        $this->assertSame([], AllocationMath::parseKeys(''));
        // Total au-dessus de 100 %, ligne sans =, pourcentage nul ou illisible : refusés.
        $this->assertNull(AllocationMath::parseKeys("A=60\nB=41"));
        $this->assertNull(AllocationMath::parseKeys('A 60'));
        $this->assertNull(AllocationMath::parseKeys('A=0'));
        $this->assertNull(AllocationMath::parseKeys('A=abc'));
        $this->assertNull(AllocationMath::parseKeys('=50'));
        // Un destinataire peut contenir un signe = (étiquette key=value) : le dernier sépare la part.
        $this->assertSame(
            ['env=prod' => ['label' => 'env=prod', 'percent' => 100.0]],
            AllocationMath::parseKeys('env=prod=100')
        );
    }

    public function testDirectMethodKeepsTheSharedCostsUnallocated(): void
    {
        $result = AllocationMath::allocate(['cc1' => 300.0, 'cc2' => 100.0], 50.0, AllocationMath::METHOD_DIRECT);
        $this->assertSame(['direct' => 300.0, 'shared' => 0.0, 'total' => 300.0], $result['rows']['cc1']);
        $this->assertSame(['direct' => 100.0, 'shared' => 0.0, 'total' => 100.0], $result['rows']['cc2']);
        $this->assertSame(50.0, $result['unallocated']);
    }

    public function testProportionalMethodFollowsTheDirectCosts(): void
    {
        $direct = ['cc1' => 300.0, 'cc2' => 100.0, 'cc3' => 0.0];
        $result = AllocationMath::allocate($direct, 40.0, AllocationMath::METHOD_PROPORTIONAL);
        $this->assertSame(30.0, $result['rows']['cc1']['shared']);
        $this->assertSame(10.0, $result['rows']['cc2']['shared']);
        $this->assertSame(0.0, $result['rows']['cc3']['shared']);
        $this->assertSame(330.0, $result['rows']['cc1']['total']);
        $this->assertSame(0.0, $result['unallocated']);
        // Aucun coût direct positif : rien n'est réparti, tout reste visible.
        $none = AllocationMath::allocate([], 40.0, AllocationMath::METHOD_PROPORTIONAL);
        $this->assertSame([], $none['rows']);
        $this->assertSame(40.0, $none['unallocated']);
    }

    public function testEvenMethodRoundsWithoutLosingACent(): void
    {
        $result = AllocationMath::allocate(['a' => 1.0, 'b' => 2.0, 'c' => 3.0], 100.0, AllocationMath::METHOD_EVEN);
        $parts = array_column($result['rows'], 'shared');
        $this->assertEqualsWithDelta(100.0, array_sum($parts), 0.00001);
        $this->assertSame(0.0, $result['unallocated']);
        foreach ($parts as $part) {
            $this->assertEqualsWithDelta(33.3333, $part, 0.0002);
        }
    }

    public function testManualKeyLeavesTheUncoveredShareVisible(): void
    {
        $keys = (array) AllocationMath::parseKeys("CC1=50\nCC-NEW=30");
        $result = AllocationMath::allocate(['cc1' => 100.0, 'cc2' => 20.0], 200.0, AllocationMath::METHOD_FIXED, $keys);
        $this->assertSame(100.0, $result['rows']['cc1']['shared']);
        // Destinataire de la clé sans coût direct : il reçoit sa part.
        $this->assertSame(['direct' => 0.0, 'shared' => 60.0, 'total' => 60.0], $result['rows']['cc-new']);
        // Destinataire absent de la clé : seulement ses coûts directs.
        $this->assertSame(0.0, $result['rows']['cc2']['shared']);
        // 20 % non couverts par la clé : 40 non répartis.
        $this->assertSame(40.0, $result['unallocated']);
    }

    public function testNegativeSharedCostsAreSpreadToo(): void
    {
        // Avoir (crédit) partagé : réparti comme un coût.
        $result = AllocationMath::allocate(['a' => 75.0, 'b' => 25.0], -8.0, AllocationMath::METHOD_PROPORTIONAL);
        $this->assertSame(-6.0, $result['rows']['a']['shared']);
        $this->assertSame(-2.0, $result['rows']['b']['shared']);
        $this->assertSame(0.0, $result['unallocated']);
    }

    public function testHelpers(): void
    {
        $this->assertSame(25.0, AllocationMath::share(50.0, 200.0));
        $this->assertSame(0.0, AllocationMath::share(50.0, 0.0));
        $this->assertSame('2026-03', AllocationMath::month('2026-03', '2026-01'));
        $this->assertSame('2026-01', AllocationMath::month('2026-13', '2026-01'));
        $this->assertSame('2026-01', AllocationMath::month(['x'], '2026-01'));
        $this->assertSame("'=SUM(A1)", AccountingCsv::neutralizeCell('=SUM(A1)'));
        $this->assertSame("'-1+2", AccountingCsv::neutralizeCell('-1+2'));
        $this->assertSame('CC1', AccountingCsv::neutralizeCell('CC1'));
        $this->assertSame('', AccountingCsv::neutralizeCell(''));
    }
}
