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

use GlpiPlugin\Finops\Compat\Http;
use GlpiPlugin\Finops\Ovh\GuzzleTransport;
use GlpiPlugin\Finops\Ovh\OvhException;
use GlpiPlugin\Finops\Sangfor\GuzzleScpTransport;
use GlpiPlugin\Finops\Sangfor\ScpException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Liste d'adresses autorisées côté serveur de GLPI 11 (GLPI_SERVERSIDE_URL_ALLOWLIST) appliquée à
 * chaque appel sortant du plugin, comme aux webhooks et flux RSS du cœur : protocole et hôte
 * contrôlés, port et identifiants ignorés (un connecteur sur un port explicite reste accepté).
 * Une adresse refusée n'est jamais appelée : le motif (et non un échec réseau) le prouve. Aucun
 * accès réseau. GLPI 12 a retiré cette liste : tests ignorés.
 */
final class UrlAllowlistTest extends TestCase
{
    private const ONLY = ['#^https://only\.example\.test/#'];

    private function requireGlpi11(): void
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            $this->markTestSkipped('GLPI 12 : GLPI_SERVERSIDE_URL_ALLOWLIST n\'existe plus.');
        }
    }

    /** Copie contrôlée par la liste : fonction pure, la même en GLPI 11 et 12. */
    public function testAllowlistUrlDropsPortAndCredentialsOnly(): void
    {
        $this->assertSame(
            'https://allowlist.example.test/api/v1?a=1&b=2',
            Http::allowlistUrl('https://compte:secret@allowlist.example.test:8443/api/v1?a=1&b=2#frag')
        );
        $this->assertSame('https://[2001:db8::1]/x', Http::allowlistUrl('HTTPS://[2001:db8::1]:4430/x'));
        $this->assertSame('https://allowlist.example.test', Http::allowlistUrl('https://allowlist.example.test'));
        $this->assertSame('pas une adresse', Http::allowlistUrl('pas une adresse'));
    }

    public function testExplicitPortOnAnAllowedHostPassesTheDefaultList(): void
    {
        $this->requireGlpi11();
        $this->assertTrue(Http::isAllowedByGlpi('https://allowlist.example.test:8443/x'));
        $this->assertTrue(Http::isAllowedByGlpi('https://allowlist.example.test/x'));
        $this->assertTrue(Http::isAllowedByGlpi('https://compte:secret@allowlist.example.test:4430/x'));
        $this->assertFalse(Http::isAllowedByGlpi('ftp://allowlist.example.test/x'));
    }

    public function testCustomListRefusesOtherHostsWithAndWithoutPort(): void
    {
        $this->requireGlpi11();
        $this->assertTrue(Http::isAllowedByGlpi('https://only.example.test/x', self::ONLY));
        $this->assertTrue(Http::isAllowedByGlpi('https://only.example.test:8443/x', self::ONLY));
        $this->assertFalse(Http::isAllowedByGlpi('https://other.example.test/x', self::ONLY));
        $this->assertFalse(Http::isAllowedByGlpi('https://other.example.test:8443/x', self::ONLY));
        $this->assertFalse(Http::isAllowedByGlpi('http://only.example.test/x', self::ONLY));
    }

    /**
     * Adresses refusées par la liste par défaut (protocole), port ou non.
     *
     * @return array<string, array{string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'schéma ftp'          => ['ftp://allowlist.example.test/x'],
            'schéma ftp et port'  => ['ftp://allowlist.example.test:2121/x'],
            'schéma file'         => ['file:///etc/hostname'],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testCompatHttpRefusesWithoutCalling(string $url): void
    {
        $this->requireGlpi11();
        try {
            Http::get($url);
            $this->fail('Adresse appelée malgré la liste de GLPI.');
        } catch (\RuntimeException $e) {
            $this->assertSame(Http::ERROR_URL_NOT_ALLOWED, $e->getMessage());
        }
    }

    #[DataProvider('refusedProvider')]
    public function testOvhTransportRefusesWithoutCalling(string $url): void
    {
        $this->requireGlpi11();
        try {
            (new GuzzleTransport())->get($url, []);
            $this->fail('Adresse appelée malgré la liste de GLPI.');
        } catch (OvhException $e) {
            $this->assertSame(OvhException::R_URL_NOT_ALLOWED, $e->reason);
            $this->assertNotSame('', $e->label());
        }
    }

    #[DataProvider('refusedProvider')]
    public function testScpTransportRefusesWithoutCalling(string $url): void
    {
        $this->requireGlpi11();
        try {
            (new GuzzleScpTransport())->request('POST', $url, [], '{}');
            $this->fail('Adresse appelée malgré la liste de GLPI.');
        } catch (ScpException $e) {
            $this->assertSame(ScpException::R_URL_NOT_ALLOWED, $e->reason);
            $this->assertNotSame('', $e->label());
        }
    }

    /** GLPI 12 (ou tests sans GLPI) : plus de liste côté serveur, rien n'est refusé à ce niveau. */
    public function testWithoutTheGlpi11ListNothingIsRefusedHere(): void
    {
        if (method_exists(\Toolbox::class, 'isUrlSafe')) {
            $this->markTestSkipped('GLPI 11 : la liste s\'applique (tests ci-dessus).');
        }
        $this->assertTrue(Http::isAllowedByGlpi('ftp://allowlist.example.test/x'));
        $this->assertTrue(Http::isAllowedByGlpi('https://other.example.test:8443/x', self::ONLY));
    }

    /** Le refus a le même message explicite partout où il est affiché, jamais le code brut. */
    public function testRefusalHasTheSameMessageForEverySource(): void
    {
        if (!function_exists('__')) {
            $this->markTestSkipped('Sans GLPI : fonctions de traduction absentes.');
        }
        $message = Http::urlNotAllowedMessage();
        $this->assertStringContainsString('GLPI_SERVERSIDE_URL_ALLOWLIST', $message);
        $this->assertNotSame(Http::ERROR_URL_NOT_ALLOWED, $message);
        $this->assertSame($message, (new OvhException(OvhException::R_URL_NOT_ALLOWED))->label());
        $this->assertSame($message, (new ScpException(ScpException::R_URL_NOT_ALLOWED))->label());
    }
}
