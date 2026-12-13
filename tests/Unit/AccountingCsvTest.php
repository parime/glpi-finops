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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Format de l'export comptable (issue #22), sans base : neutralisation des formules, montants,
 * séparateurs, encodages, réglages inconnus. Données fictives ; aucun texte traduit comparé.
 */
final class AccountingCsvTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function formulaProvider(): array
    {
        return [
            'égal'                  => ['=SUM(A1:A9)', "'=SUM(A1:A9)"],
            'plus'                  => ['+33 1 23', "'+33 1 23"],
            'moins'                 => ['-2+3', "'-2+3"],
            'arobase'               => ['@SUM(A1)', "'@SUM(A1)"],
            'tabulation'            => ["\t=1+1", "'\t=1+1"],
            'retour chariot'        => ["\r=1+1", "'\r=1+1"],
            'saut de ligne'         => ["\n=1+1", "'\n=1+1"],
            'égal pleine chasse'    => ['＝1+1', "'＝1+1"],
            'lien piégé'            => ['=HYPERLINK("http://x.invalid")', "'=HYPERLINK(\"http://x.invalid\")"],
            'texte ordinaire'       => ['CC-VENTES', 'CC-VENTES'],
            'égal au milieu'        => ['CC=1', 'CC=1'],
            'espace puis égal'      => [' CC', ' CC'],
            'vide'                  => ['', ''],
            'accentué'              => ['Entité racine > Siège', 'Entité racine > Siège'],
        ];
    }

    #[DataProvider('formulaProvider')]
    public function testCellNeutralizesFormulas(string $value, string $expected): void
    {
        $this->assertSame($expected, AccountingCsv::neutralizeCell($value));
    }

    public function testNeutralizeCellKeepsNumbersAndNull(): void
    {
        $this->assertSame('-5', AccountingCsv::neutralizeCell('-5'));
        $this->assertSame('12.50', AccountingCsv::neutralizeCell('12.50'));
        $this->assertSame('-12,30', AccountingCsv::neutralizeCell('-12,30'));
        $this->assertSame('+3', AccountingCsv::neutralizeCell('+3'));
        $this->assertSame('-7', AccountingCsv::neutralizeCell(-7));
        $this->assertSame('2.5', AccountingCsv::neutralizeCell(2.5));
        $this->assertSame('', AccountingCsv::neutralizeCell(null));
        // Un nombre suivi d'une opération reste une formule.
        $this->assertSame("'-1+1", AccountingCsv::neutralizeCell('-1+1'));
        $this->assertSame("'+1+1", AccountingCsv::neutralizeCell('+1+1'));
        $this->assertSame("'@cmd", AccountingCsv::neutralizeCell('@cmd'));
        $this->assertSame("'＋1", AccountingCsv::neutralizeCell('＋1'));
    }

    public function testNeutralizeRowKeepsKeysAndNeutralizesEveryCell(): void
    {
        $this->assertSame(
            [
                'a' => "'=HYPERLINK(\"http://x.invalid\")",
                'b' => 'CC 1',
                'c' => '-12.50',
                'd' => "'\t=1",
                'e' => "'\r=1",
            ],
            AccountingCsv::neutralizeRow(
                ['a' => '=HYPERLINK("http://x.invalid")', 'b' => 'CC 1', 'c' => '-12.50', 'd' => "\t=1", 'e' => "\r=1"]
            )
        );
    }

    public function testAmounts(): void
    {
        $this->assertSame('1234,57', AccountingCsv::amount(1234.5678, 'comma'));
        $this->assertSame('1234.50', AccountingCsv::amount(1234.5, 'point'));
        $this->assertSame('-12,30', AccountingCsv::amount(-12.3, 'comma'));
        $this->assertSame('0,00', AccountingCsv::amount(-0.001, 'comma'));
        $this->assertSame('1000000.00', AccountingCsv::amount(1000000.0, 'unknown'));
    }

    public function testSettingsKeepKnownValuesOnly(): void
    {
        $this->assertSame(AccountingCsv::DEFAULTS, AccountingCsv::settings([]));
        $this->assertSame(
            AccountingCsv::DEFAULTS,
            AccountingCsv::settings(['separator' => ';', 'decimal' => ['x'], 'encoding' => 'UTF-16'])
        );
        $this->assertSame(
            ['separator' => 'tab', 'decimal' => 'point', 'encoding' => 'windows-1252'],
            AccountingCsv::settings(['separator' => 'tab', 'decimal' => 'point', 'encoding' => 'windows-1252'])
        );
        // Virgule à la fois séparateur de colonnes et décimal : point décimal.
        $this->assertSame('point', AccountingCsv::settings(['separator' => 'comma', 'decimal' => 'comma'])['decimal']);
    }

    public function testBuildDefaultFormat(): void
    {
        $csv = AccountingCsv::build(
            ['Month', 'Entity', 'Amount'],
            [
                ['2026-03', 'Racine > Filiale A', 1234.5],
                ['2026-03', '=1+1', -7.0],
                ['2026-03', 'Nom; avec "guillemets"', 3],
            ],
            []
        );
        $this->assertSame(
            "\u{FEFF}Month;Entity;Amount\r\n"
            . "2026-03;\"Racine > Filiale A\";1234,50\r\n"
            . "2026-03;'=1+1;-7,00\r\n"
            . "2026-03;\"Nom; avec \"\"guillemets\"\"\";3\r\n",
            $csv
        );
    }

    public function testBuildOtherSeparators(): void
    {
        $rows = [['CC 1', 12.5]];
        $this->assertSame(
            "a,b\r\n\"CC 1\",12.50\r\n",
            AccountingCsv::build(
                ['a', 'b'],
                $rows,
                ['separator' => 'comma', 'decimal' => 'comma', 'encoding' => 'utf-8']
            )
        );
        $this->assertSame(
            "a\tb\r\n\"CC 1\"\t12,50\r\n",
            AccountingCsv::build(['a', 'b'], $rows, ['separator' => 'tab', 'encoding' => 'utf-8'])
        );
        $this->assertSame(
            "a|b\r\n\"CC 1\"|12,50\r\n",
            AccountingCsv::build(['a', 'b'], $rows, ['separator' => 'pipe', 'encoding' => 'utf-8'])
        );
    }

    public function testHeaderCellsAreNeutralizedToo(): void
    {
        $this->assertStringStartsWith(
            "'-x;y\r\n",
            AccountingCsv::build(['-x', 'y'], [], ['encoding' => 'utf-8'])
        );
    }

    public function testEncodings(): void
    {
        $rows = [['Siège €', 1.0]];
        $utf8 = AccountingCsv::build(['Entité', 'n'], $rows, ['encoding' => 'utf-8']);
        $this->assertSame("Entité;n\r\n\"Siège €\";1,00\r\n", $utf8);
        $this->assertStringStartsWith("\xEF\xBB\xBF", AccountingCsv::build(['Entité'], [], []));

        $ansi = AccountingCsv::build(['Entité', 'n'], $rows, ['encoding' => 'windows-1252']);
        $this->assertSame("Entit\xE9;n\r\n\"Si\xE8ge \x80\";1,00\r\n", $ansi);

        $latin9 = AccountingCsv::build(['Entité', 'n'], $rows, ['encoding' => 'iso-8859-15']);
        $this->assertSame("Entit\xE9;n\r\n\"Si\xE8ge \xA4\";1,00\r\n", $latin9);

        // Caractère absent de l'encodage : remplacé, jamais une erreur.
        $this->assertSame("?\r\n", AccountingCsv::build(['語'], [], ['encoding' => 'windows-1252']));
    }
}
