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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Accessibilité des gabarits (issue #272) : ce qui a été corrigé ne revient pas. Lecture de fichiers
 * seulement, ni GLPI ni base. Le parcours axe-core des pages est fait par les contrôles communs
 * (glpi-plugin-security), les limites connues sont dans docs/ACCESSIBILITY.md.
 */
final class AccessibilityTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** Balise ouvrante, expressions Twig et valeurs entre guillemets comprises. */
    private const ATTRIBUTES = '(?:\{%.*?%\}|\{\{.*?\}\}|"[^"]*"|[^>"])*+';

    public function testIconOnlyControlsHaveAName(): void
    {
        self::assertSame([], self::offenders(
            '#<(a|button|summary)\b' . self::ATTRIBUTES . '>\s*(?:<i\b[^>]*></i>\s*)+</\1>#s',
            static fn (string $control): bool => !str_contains($control, 'aria-label=')
        ), 'Bouton ou lien réduit à une icône : ajouter aria-label.');
    }

    public function testTableHeadersAreNotEmpty(): void
    {
        self::assertSame(
            [],
            self::offenders('#<th\b' . self::ATTRIBUTES . '>\s*</th>#s'),
            'En-tête de colonne vide : texte en visually-hidden, ou td dans un pied de tableau.'
        );
    }

    public function testWideTablesScrollInTheirOwnFrame(): void
    {
        $missing = [];
        foreach (self::screens() as $path => $source) {
            if (preg_match('/<table\b/', $source) === 1 && !str_contains($source, 'table-responsive')) {
                $missing[] = basename($path);
            }
        }

        self::assertSame([], $missing, 'Tableau à placer dans un bloc table-responsive (écran de 320 px).');
    }

    public function testProgressBarsHaveANameAndAValidValue(): void
    {
        $bars = '#<div\b' . self::ATTRIBUTES . '>#s';
        self::assertSame([], self::offenders(
            $bars,
            static fn (string $bar): bool => preg_match('/class="progress"/', $bar) === 1
                && (!str_contains($bar, 'aria-label=') || preg_match('/role="(?:progressbar|img)"/', $bar) !== 1)
        ), 'Barre de progression sans rôle ni nom.');
        self::assertSame(
            [],
            self::offenders('#aria-valuenow="\{\{ row\.ratio \}\}"#'),
            'Un dépassement donne plus de 100 : borner aria-valuenow, et dire la valeur dans aria-valuetext.'
        );
    }

    public function testImagesHaveATextAlternative(): void
    {
        self::assertSame([], self::offenders(
            '#<(?:img|svg|canvas)\b' . self::ATTRIBUTES . '>#s',
            static fn (string $tag): bool => preg_match('/\b(?:alt|aria-label|aria-hidden)=/', $tag) !== 1
        ), 'Image ou graphique sans texte de remplacement.');
    }

    public function testNoPositiveTabindex(): void
    {
        self::assertSame([], self::offenders('#tabindex="[1-9]#'), 'L\'ordre du clavier suit celui de la page.');
    }

    public function testCommonFilesAreLoaded(): void
    {
        $setup = self::read('setup.php');

        self::assertStringContainsString("[Hooks::ADD_CSS]['finops'][] = 'css/finops-a11y.css'", $setup);
        self::assertStringContainsString("[Hooks::ADD_JAVASCRIPT]['finops'][] = 'js/finops-a11y.js'", $setup);
    }

    /** @return array<string, array{string}> */
    public static function scriptFeatures(): array
    {
        return [
            'erreur sous le champ' => ["setAttribute('aria-invalid', 'true')"],
            'aide du champ'        => ["setAttribute('aria-describedby', ids.join(' '))"],
            'tableau au clavier'   => ["box.setAttribute('tabindex', '0')"],
            'infobulle au clavier' => ["event.key === 'Escape'"],
            'onglets du plugin'    => ['[id^="tab-GlpiPlugin_Finops_"]'],
        ];
    }

    #[DataProvider('scriptFeatures')]
    public function testCommonScriptKeepsItsFeatures(string $code): void
    {
        self::assertStringContainsString($code, self::read('public/js/finops-a11y.js'));
    }

    public function testCommonSheetHasNoFixedColor(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', self::read('public/css/finops-a11y.css'));

        self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/', $css);
        self::assertStringContainsString(':focus-visible', $css);
        self::assertStringContainsString('min-height: 24px', $css);
    }

    /** Une suppression ou un retrait demande toujours confirmation : sur le bouton ou sur son formulaire. */
    public function testDeletionsAskForConfirmation(): void
    {
        $attributes = '(?:\{%.*?%\}|\{\{.*?\}\}|"[^"]*"|\'[^\']*\'|[^>"\'])*?';
        $verbs = 'purge|delete|remove|unlink|detach|clear|reset|erase';
        $silent = [];
        $found = 0;
        foreach (self::screens() as $path => $source) {
            preg_match_all('#<button\b' . $attributes . '>#s', $source, $buttons, PREG_OFFSET_CAPTURE);
            foreach ($buttons[0] as [$button, $offset]) {
                if (preg_match('/\bname="[^"]*(?:' . $verbs . ')/', $button) !== 1) {
                    continue;
                }
                $found++;
                $before = substr($source, 0, $offset);
                $start = strrpos($before, '<form');
                $form = '';
                if ($start !== false && strpos($before, '</form>', $start) === false) {
                    preg_match('#<form\b' . $attributes . '>#s', $source, $match, 0, $start);
                    $form = $match[0] ?? '';
                }
                if (!str_contains($button . $form, 'return confirm(')) {
                    $silent[] = basename($path) . ' : ' . $button;
                }
            }
        }

        self::assertGreaterThan(30, $found);
        self::assertSame([], $silent);
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    /**
     * Extraits en défaut : ceux du motif, que le filtre éventuel retient.
     *
     * @param (callable(string): bool)|null $isWrong
     * @return list<string>
     */
    private static function offenders(string $pattern, ?callable $isWrong = null): array
    {
        $found = [];
        foreach (self::screens() as $path => $source) {
            preg_match_all($pattern, $source, $matches);
            foreach ($matches[0] as $extract) {
                if ($isWrong === null || $isWrong($extract)) {
                    $found[] = basename($path) . ' : ' . $extract;
                }
            }
        }

        return $found;
    }

    /**
     * Gabarits affichés à l'écran, sans les commentaires Twig.
     *
     * @return array<string, string>
     */
    private static function screens(): array
    {
        $files = [];
        $directory = new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            $path = str_replace('\\', '/', (string) $file);
            if (str_ends_with($path, '.twig') && !str_contains($path, '/pdf/')) {
                $files[$path] = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($path));
            }
        }

        return $files;
    }
}
