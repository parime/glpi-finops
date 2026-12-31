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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Display;
use GlpiPlugin\Finops\ScopeValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Nombres et mois à l'écran selon les préférences de la personne, et gabarits qui les utilisent. Aucun texte
 * traduit comparé : seuls les nombres et les mois, écrits par PHP, dépendent de la langue choisie ici.
 */
final class DisplayTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION;
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        Session::loadLanguage((string) $_SESSION['glpilanguage']);
    }

    /**
     * @return array<string, array{string, int, string, string, string}>
     */
    public static function people(): array
    {
        return [
            'French'  => ['fr_FR', 2, '-1 234,50', '1 234,5', 'décembre 2026'],
            'English' => ['en_GB', 1, '-1,234.50', '1,234.5', 'December 2026'],
            'German'  => ['de_DE', 4, '-1234,50', '1234,5', 'Dezember 2026'],
            'default' => ['en_US', 0, '-1 234.50', '1 234.5', 'December 2026'],
        ];
    }

    #[DataProvider('people')]
    public function testFollowsThePreferences(string $lang, int $format, string $amount, string $short, string $m): void
    {
        // Espaces insécables : rien ne se coupe dans une colonne étroite.
        [$amount, $short, $m] = str_replace(' ', "\u{A0}", [$amount, $short, $m]);
        $_SESSION['glpilanguage'] = $lang;
        $_SESSION['glpinumber_format'] = $format;

        $this->assertSame($amount, Display::number('-1234.5'));
        $this->assertSame($short, Display::short(1234.5));
        $this->assertSame('12', Display::short('12.000'));
        $this->assertSame($m, Display::month('2026-12'));

        // Mêmes textes dans un gabarit, y compris repris par un autre filtre.
        $template = "{% import '@finops/_format.html.twig' as fmt %}"
            . "{{ fmt.number(-1234.5) }}|{{ '%s EUR'|format(fmt.short(1234.5)) }}|"
            . "{{ fmt.months(['2026-12', '2026']) }}";
        $this->assertSame(
            "$amount|$short EUR|$m, 2026",
            TemplateRenderer::getInstance()->renderFromStringTemplate($template)
        );
    }

    public function testUnusualValues(): void
    {
        unset($_SESSION['glpinumber_format']);
        $this->assertStringContainsString('00', Display::number(null), 'sans préférence, celle de GLPI');
        $_SESSION['glpinumber_format'] = 0;
        $this->assertSame('0', Display::short(''));
        $this->assertSame('0.0000570001', Display::short('0.0000570001', 10));
        $this->assertSame('2', Display::short(1.999));
        $this->assertSame('20', Display::short('20.000', 3));
        foreach (['2026-Q4', '2026', '2026-13', '2026-12-01', '', '<b>'] as $text) {
            $this->assertSame($text, Display::month($text));
        }
    }

    /** L'aide n'invite à importer que qui peut le faire ; sous-pages en trois groupes, sans lien vide. */
    public function testTheCostPageSuitsTheRights(): void
    {
        $render = static fn (string $import, array $more = []): string => TemplateRenderer::getInstance()->render(
            '@finops/overview.html.twig',
            $more + ['tabs' => [], 'tables' => [], 'month' => '2026-12', 'summary' => [], 'unit_costs' => [],
                'import_url' => $import, 'config_url' => '', 'forecast_url' => '/forecast', 'unitcost_url' => '/unit',
                'services_url' => '/services', 'dependency_url' => '/dependency', 'containers_url' => '']
        );
        $reader = $render('');
        $manager = $render('/import');
        $expected = static function (string $html): string {
            preg_match('#ti-checklist.*?</p>#s', $html, $found);

            return $found[0] ?? '';
        };
        $this->assertNotSame('', $expected($reader));
        $this->assertNotSame($expected($manager), $expected($reader));
        $this->assertStringNotContainsString('href="/import"', $reader);
        $this->assertStringContainsString('href="/import"', $manager);
        $this->assertSame(3, substr_count($reader, '<h3 class="subheader'));
        $this->assertStringContainsString('href="/services"', $reader);
        $this->assertStringNotContainsString('href="/forecast"', $reader, 'pas de prévision sans coût');
        $this->assertStringNotContainsString('href=""', $reader);
    }

    public function testFormsOfferKnownValuesAndKeepFreeText(): void
    {
        $html = TemplateRenderer::getInstance()->render('@finops/_scope_fields.html.twig', [
            'type' => 'account', 'value' => 'autre', 'scopes' => ['entity' => 'E', 'account' => 'A'],
            'known' => ['account' => ['<b>42</b>'], 'tag' => ['env=prod']],
            'label' => 'L', 'hint' => 'H', 'value_hint' => 'V',
        ]);
        $this->assertMatchesRegularExpression('/<input type="text"[^>]*name="scope_value" value="autre"/', $html);
        $this->assertSame(1, preg_match('/list="([^"]+)"/', $html, $list));
        $this->assertStringContainsString('<datalist id="' . $list[1] . '"', $html);
        $this->assertStringContainsString('value="env=prod"', $html);
        $this->assertStringNotContainsString('<b>42</b>', $html);
    }

    public function testKnownValuesAreGroupedByScope(): void
    {
        $known = ScopeValues::known();
        $this->assertSame(['provider', 'account', 'cost_center', 'tag'], array_keys($known));
        foreach ($known['tag'] as $tag) {
            $this->assertStringContainsString('=', $tag);
        }
    }
}
