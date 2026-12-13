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
 * chaque appel sortant du plugin, comme aux webhooks et flux RSS du cœur : une adresse refusée par
 * Toolbox::isUrlSafe() n'est jamais appelée. La liste par défaut refuse un port explicite et des
 * identifiants dans l'adresse. Le motif (et non un échec réseau) prouve que rien n'a été appelé.
 * GLPI 12 a retiré cette liste : test ignoré.
 */
final class UrlAllowlistTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'port explicite' => ['https://allowlist.example.test:8443/x'],
            'identifiants'   => ['https://compte:secret@allowlist.example.test/x'],
            'schéma ftp'     => ['ftp://allowlist.example.test/x'],
        ];
    }

    private function requireAllowlist(string $url): void
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            $this->markTestSkipped('GLPI 12 : GLPI_SERVERSIDE_URL_ALLOWLIST n\'existe plus.');
        }
        if (\Toolbox::isUrlSafe($url)) {
            $this->markTestSkipped('Liste GLPI_SERVERSIDE_URL_ALLOWLIST personnalisée : adresse acceptée.');
        }
    }

    #[DataProvider('refusedProvider')]
    public function testCompatHttpRefusesWithoutCalling(string $url): void
    {
        $this->requireAllowlist($url);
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
        $this->requireAllowlist($url);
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
        $this->requireAllowlist($url);
        try {
            (new GuzzleScpTransport())->request('POST', $url, [], '{}');
            $this->fail('Adresse appelée malgré la liste de GLPI.');
        } catch (ScpException $e) {
            $this->assertSame(ScpException::R_URL_NOT_ALLOWED, $e->reason);
            $this->assertNotSame('', $e->label());
        }
    }

    public function testDefaultListAcceptsAPlainHttpsAddress(): void
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            $this->markTestSkipped('GLPI 12 : GLPI_SERVERSIDE_URL_ALLOWLIST n\'existe plus.');
        }
        // Adresse de forme ordinaire (API OVHcloud, GitHub) : rien ne change pour elle.
        $this->assertTrue(\Toolbox::isUrlSafe('https://eu.api.ovh.com/1.0/me/bill?date.from=2026-01-01'));
    }
}
