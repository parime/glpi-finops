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
use PHPUnit\Framework\TestCase;

/**
 * Proxy de GLPI repris par les transports OVHcloud et Sangfor SCP (#85) : même adresse que le cœur
 * GLPI, identifiants encodés, mot de passe déchiffré seulement s'il y a un utilisateur.
 */
final class HttpProxyTest extends TestCase
{
    public function testNoProxyConfigured(): void
    {
        $decrypt = static fn (string $secret): string => throw new \LogicException('jamais appelé');

        $this->assertSame([], Http::proxyOption([], $decrypt));
        $this->assertSame([], Http::proxyOption(['proxy_name' => '', 'proxy_port' => 3128], $decrypt));
    }

    public function testProxyWithoutCredentials(): void
    {
        $decrypt = static fn (string $secret): string => throw new \LogicException('jamais appelé');

        $this->assertSame(
            ['proxy' => 'http://proxy.exemple.test:3128'],
            Http::proxyOption(['proxy_name' => 'proxy.exemple.test', 'proxy_port' => '3128'], $decrypt)
        );
    }

    public function testCredentialsAreDecryptedAndEncoded(): void
    {
        $option = Http::proxyOption([
            'proxy_name'   => 'proxy.exemple.test',
            'proxy_port'   => 8080,
            'proxy_user'   => 'compte proxy',
            'proxy_passwd' => 'chiffré',
        ], static fn (string $secret): string => $secret === 'chiffré' ? 'p@ss:/word' : '');

        $this->assertSame(['proxy' => 'http://compte%20proxy:p%40ss%3A%2Fword@proxy.exemple.test:8080'], $option);
    }
}
