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

namespace GlpiPlugin\Finops\Tests\Fake;

use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Ai\AiTransport;

/**
 * Fausse API Billing de Scaleway (GET /billing/v2beta1/consumptions). Champs et pages du SDK officiel :
 * https://github.com/scaleway/scaleway-sdk-go/blob/master/api/billing/v2beta1/billing_sdk.go
 * Données fictives : deux projets, renvoyés par pages de deux lignes.
 */
final class FakeScaleway implements AiTransport
{
    public const ORGANIZATION = '11111111-1111-4111-8111-111111111111';
    public const SECRET = '00000000-0000-4000-8000-00000000f1c7';
    public const PROJECT = '22222222-2222-4222-8222-222222222222';

    public int $status = 200;
    /** Code renvoyé à partir de la deuxième page. */
    public int $secondPageStatus = 200;
    public string $networkReason = '';
    public ?string $body = null;
    public ?string $updatedAt = '2026-09-03T22:00:00Z';
    /** Unités entières de la première ligne « Compute » du mois en cours (2026-09). */
    public int $units = 10;
    /** @var list<array<string, string>> Paramètres reçus. */
    public array $requests = [];

    public function get(string $url, array $headers): array
    {
        if ($this->networkReason !== '') {
            throw new AiException($this->networkReason);
        }
        [$address, $query] = explode('?', $url, 2);
        parse_str($query, $parameters);
        /** @var array<string, string> $parameters */
        $this->requests[] = $parameters;
        if (
            $address !== 'https://api.scaleway.com/billing/v2beta1/consumptions'
            || ($headers['X-Auth-Token'] ?? '') !== self::SECRET
        ) {
            return [401, '{"type":"denied_authentication"}'];
        }
        $page = (int) $parameters['page'];
        $status = $page > 1 && $this->secondPageStatus !== 200 ? $this->secondPageStatus : $this->status;
        if ($status !== 200 || $parameters['organization_id'] !== self::ORGANIZATION) {
            return [$status === 200 ? 403 : $status, '{"type":"permissions_denied"}'];
        }
        if ($this->body !== null) {
            return [200, $this->body];
        }
        $units = $parameters['billing_period'] === '2026-09' ? $this->units : 20;
        $lines = [
            self::line('Compute', $units, 250000000),
            self::line('Compute', 1, 0),
            self::line('Storage', 0, 0),
            ['value' => null] + self::line('Network', 1, 0),
            ['project_id' => '', 'project_name' => ''] + self::line('Subscription', -1, -750000000),
        ];

        return [200, (string) json_encode([
            'consumptions' => array_slice($lines, ($page - 1) * 2, 2),
            'total_count'  => count($lines),
            'total_discount_untaxed_value' => 3.5,
            'updated_at'   => $this->updatedAt,
        ])];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $category, int $units, int $nanos): array
    {
        return [
            'value'           => ['currency_code' => 'EUR', 'units' => $units, 'nanos' => $nanos],
            'product_name'    => 'Produit fictif',
            'resource_name'   => 'Ressource fictive',
            'sku'             => '/fictif',
            'project_id'      => self::PROJECT,
            'project_name'    => 'projet-fictif',
            'category_name'   => $category,
            'unit'            => 'minute',
            'billed_quantity' => '60',
            'consumer_id'     => self::ORGANIZATION,
        ];
    }
}
