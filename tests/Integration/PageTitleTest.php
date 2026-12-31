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

use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use PHPUnit\Framework\TestCase;

/**
 * Titre propre à chaque page du plugin (issue #272, WCAG 2.4.2). Aucun texte traduit comparé.
 */
final class PageTitleTest extends TestCase
{
    public function testEveryPageHasItsOwnTitle(): void
    {
        $titles = [];
        foreach ((array) glob(dirname(__DIR__, 2) . '/front/*.php') as $file) {
            $source = (string) file_get_contents((string) $file);
            self::assertStringNotContainsString('Html::header(Menu::getTypeName()', $source, basename((string) $file));
            if (preg_match("/Html::header\(PageTitle::of\('([a-z0-9]+)'\)/", $source, $match) === 1) {
                $title = PageTitle::of($match[1]);
                self::assertStringEndsWith(' - ' . Menu::getTypeName(), $title, $match[1]);
                $titles[$match[1]] = $title;
            }
        }

        self::assertGreaterThan(25, count($titles));
        self::assertSame($titles, array_unique($titles));
    }

    public function testUnknownPageKeepsThePluginName(): void
    {
        self::assertSame(Menu::getTypeName(), PageTitle::of('unknown'));
    }
}
