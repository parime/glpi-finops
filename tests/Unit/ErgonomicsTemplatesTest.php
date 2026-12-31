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

use GlpiPlugin\Finops\Source\CostSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Parcours d'une personne qui découvre le plugin : une source se règle depuis la liste, un lien vers son
 * réglage arrive au bon endroit, une sous-page ramène à la page d'où elle s'ouvre. Lecture de fichiers
 * seulement, ni GLPI ni base.
 */
final class ErgonomicsTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testEveryProviderReadByAnApiHasItsSettingsBlock(): void
    {
        $page = self::read('templates/config.html.twig');
        foreach (SourceRegistry::all() as $source) {
            if ($source->kind() === CostSource::KIND_API) {
                self::assertMatchesRegularExpression(
                    "/'" . preg_quote($source->key(), '/') . "': \['[a-z0-9]+', /",
                    $page,
                    $source->key() . ' : bloc de réglage à relier dans config.html.twig.'
                );
            }
        }
        preg_match_all("/^\s+'([a-z0-9-]+)': \['([a-z0-9]+)', /m", $page, $blocks, PREG_SET_ORDER);
        self::assertNotEmpty($blocks);
        foreach ($blocks as [, $key, $block]) {
            self::assertNotNull(SourceRegistry::get($key), $key);
            self::assertContains($block, self::blocks(), $key);
        }
    }

    public function testLinksToTheSettingsOfASourceReachAnExistingBlock(): void
    {
        $links = 0;
        foreach (self::files('front/*.php') as $path) {
            preg_match_all("/sourceUrl\('([^']+)'\)/", (string) file_get_contents($path), $found);
            foreach ($found[1] as $block) {
                self::assertContains($block, self::blocks(), basename($path));
                $links++;
            }
        }
        self::assertGreaterThan(10, $links);
    }

    public function testHyperVIsAnnouncedAsAFile(): void
    {
        self::assertSame(CostSource::KIND_FILE, SourceRegistry::get('hyperv')?->kind());
    }

    public function testBackLinksOpenAnExistingPage(): void
    {
        $links = 0;
        foreach (self::files('templates/*.twig') as $path) {
            $uses = "#_back\.html\.twig' with \{\s*page: '([a-z0-9]+)'#";
            preg_match_all($uses, (string) file_get_contents($path), $found);
            foreach ($found[1] as $page) {
                self::assertFileExists(self::ROOT . '/front/' . $page . '.php', basename($path));
                $links++;
            }
        }
        self::assertGreaterThan(10, $links);
    }

    /**
     * Un nombre à l'écran suit les préférences de la personne : seul le contenu d'un ticket, enregistré, garde une
     * écriture fixe.
     */
    public function testNumbersOnScreenFollowThePreferences(): void
    {
        foreach (self::files('templates/*.twig') as $path) {
            if (str_starts_with(basename($path), 'ticket_')) {
                continue;
            }
            $content = (string) file_get_contents($path);
            self::assertDoesNotMatchRegularExpression(
                "/number_format\\((?:[^()]|\\([^()]*\\))*'[.,]', ' '\\)/",
                $content,
                basename($path) . ' : fmt.number() ou fmt.short() de _format.html.twig.'
            );
            if (str_contains($content, 'fmt.')) {
                self::assertStringContainsString("{% import '@finops/_format.html.twig' as fmt", $content);
            }
        }
    }

    /**
     * @return list<string> Clés des blocs de réglage présents dans les gabarits.
     */
    private static function blocks(): array
    {
        $blocks = [];
        foreach (self::files('templates/*.twig') as $path) {
            if (preg_match('/<details[^>]* id="finops-source-([a-z0-9]+)"/', (string) file_get_contents($path), $m)) {
                $blocks[] = $m[1];
            }
        }

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private static function files(string $pattern): array
    {
        return glob(self::ROOT . '/' . $pattern) ?: [];
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }
}
