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

use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Compat\Http;
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\Outscale\OutscaleException;
use GlpiPlugin\Finops\Ovh\OvhException;
use GlpiPlugin\Finops\Sangfor\ScpException;
use GlpiPlugin\Finops\Scaleway\ScalewayException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Échecs de lecture chez un fournisseur : chaque motif a son propre message traduit, qui ne reprend
 * jamais le détail technique (identifiants, texte renvoyé par le fournisseur) ; un échec réseau
 * remonte en exception, jamais en faux code HTTP. Données fictives. Aucun texte traduit comparé à un
 * texte écrit dans le test.
 *
 * @phpstan-type CloudException OvhException|AwsException|ScalewayException|OutscaleException|GcpException
 * @phpstan-type OtherException ScpException|AiException
 */
final class ProviderErrorTest extends TestCase
{
    /**
     * @return array<string, array{class-string<\RuntimeException>}>
     */
    public static function exceptions(): array
    {
        return [
            'Sangfor SCP' => [ScpException::class],
            'OVHcloud'    => [OvhException::class],
            'AWS'         => [AwsException::class],
            'IA'          => [AiException::class],
            'Scaleway'    => [ScalewayException::class],
            'OUTSCALE'    => [OutscaleException::class],
            'Google'      => [GcpException::class],
        ];
    }

    /**
     * @param class-string<CloudException|OtherException> $class
     * @return list<string>
     */
    private static function reasons(string $class): array
    {
        $reasons = [];
        foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'R_')) {
                $reasons[] = (string) $value;
            }
        }

        return $reasons;
    }

    /**
     * @param class-string<CloudException|OtherException> $class
     */
    #[DataProvider('exceptions')]
    public function testEachReasonHasItsOwnLabelWithoutTheDetail(string $class): void
    {
        $detail = 'user=finops-demo password=Demo#2026 body=<b>secret-7f3a</b>';
        $labels = [];
        foreach (self::reasons($class) as $reason) {
            $error = new $class($reason, $detail);
            $this->assertSame($reason, $error->reason);
            $this->assertSame($reason . ': ' . $detail, $error->getMessage());
            $label = $error->label();
            $this->assertNotSame('', trim($label), $reason);
            foreach (['finops-demo', 'Demo#2026', 'secret-7f3a', $reason . ':'] as $leak) {
                $this->assertStringNotContainsString($leak, $label, $reason);
            }
            $labels[$reason] = $label;
        }
        $this->assertGreaterThanOrEqual(8, count($labels));
        $this->assertSame(array_values(array_unique($labels)), array_values($labels), 'un message par motif');

        // Sans détail, le message technique est le motif seul ; motif inconnu : message générique
        // de la réponse inattendue.
        $this->assertSame('network', (new $class('network'))->getMessage());
        $this->assertSame($labels['response'], (new $class('finops-unknown-reason'))->label());
    }

    public function testNetworkFailureIsAnExceptionNotAStatus(): void
    {
        // Nom réservé (RFC 2606) : jamais résolu, aucune requête ne quitte le serveur.
        $this->expectException(\Throwable::class);
        Http::get('https://finops-demo.invalid/api', ['Accept' => 'application/json'], 3);
    }
}
