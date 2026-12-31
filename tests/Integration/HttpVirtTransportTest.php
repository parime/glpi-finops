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

use GlpiPlugin\Finops\Virtual\HttpVirtTransport;
use GlpiPlugin\Finops\Virtual\VirtException;
use PHPUnit\Framework\TestCase;

/** Transport réel, sans serveur : les erreurs du client HTTP deviennent des motifs traduits. */
final class HttpVirtTransportTest extends TestCase
{
    public function testUnreachablePlatformIsExplained(): void
    {
        try {
            (new HttpVirtTransport())->request('GET', 'https://127.0.0.1:1/api2/json/nodes', []);
            $this->fail('No server listens on this port.');
        } catch (VirtException $e) {
            // GLPI 11 refuse d'abord une adresse hors de sa liste autorisée.
            $this->assertContains($e->reason, [VirtException::R_NETWORK, VirtException::R_URL_NOT_ALLOWED]);
            $this->assertNotSame('', $e->label());
        }
    }

    public function testEveryReasonHasItsOwnMessage(): void
    {
        $labels = [];
        foreach ((new \ReflectionClass(VirtException::class))->getConstants() as $name => $reason) {
            if (str_starts_with($name, 'R_')) {
                $labels[] = (new VirtException($reason))->label();
            }
        }
        $this->assertCount(11, array_unique($labels));
    }
}
