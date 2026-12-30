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

use GlpiPlugin\Finops\OpenCost\OpenCostTransport;

/**
 * Faux OpenCost : GET /allocation d'après la documentation et le code officiels v1.122.0 (liens dans
 * OpenCostClient). Contrôle les paramètres comme ComputeAllocationHandler (window et aggregate
 * obligatoires ici, step), rend un ensemble par jour et les champs utiles de l'exemple publié
 * (allocation-example-output.json). Données fictives. Note chaque appel.
 */
final class FakeOpenCost implements OpenCostTransport
{
    public const BASE = 'https://opencost.example.test';
    public const TOKEN = 'fictive-token-131';
    public const CLUSTER = 'default-cluster';

    /**
     * Coût par jour : namespace, nature du contrôleur, contrôleur, coût.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: float}>
     */
    public array $workloads = [
        ['shop', 'deployment', 'web', 3.0],
        ['shop', 'statefulset', 'db', 1.0],
        ['blog', 'deployment', 'web', 2.0],
    ];

    /** Coût inutilisé par jour ; 0 : aucun __idle__. */
    public float $idle = 4.0;

    /** Code HTTP imposé à partir de l'appel de ce rang (1 pour le premier). */
    public int $failFrom = 0;
    public int $failStatus = 500;

    /** Jeton exigé par le serveur mandataire ; vide : aucun. */
    public string $token = '';

    /** Corps de réponse imposé. */
    public ?string $body = null;

    /** Premier jour connu de Prometheus ; avant, l'ensemble du jour est vide. */
    public string $since = '2000-01-01';

    /** @var list<array<string, string>> Paramètres de chaque appel. */
    public array $calls = [];

    /** @var (callable(): void)|null Exécuté pendant un appel. */
    public $during = null;

    public function get(string $url, array $headers): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        $this->calls[] = $query;
        if (!str_starts_with($url, self::BASE . '/allocation?')) {
            return [404, '404 page not found'];
        }
        if ($this->token !== '' && ($headers['Authorization'] ?? '') !== 'Bearer ' . $this->token) {
            return [401, '<h1>401 Authorization Required</h1>'];
        }
        if ($this->failFrom > 0 && count($this->calls) >= $this->failFrom) {
            return [$this->failStatus, '{"code":' . $this->failStatus . ',"message":"<b>fake failure</b>"}'];
        }
        if ($this->during !== null) {
            ($this->during)();
        }
        if ($this->body !== null) {
            return [200, $this->body];
        }
        $window = explode(',', $query['window'] ?? '');
        if (count($window) !== 2 || ($query['step'] ?? '') !== '1d') {
            return [400, "Invalid 'window' parameter"];
        }
        $sets = [];
        $day = new \DateTimeImmutable($window[0]);
        for ($end = new \DateTimeImmutable($window[1]); $day < $end; $day = $day->modify('+1 day')) {
            $sets[] = $day->format('Y-m-d') < $this->since ? new \stdClass() : $this->set($day, $query);
        }

        return [200, (string) json_encode(['code' => 200, 'data' => $sets])];
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function set(\DateTimeImmutable $day, array $query): array
    {
        $set = [];
        foreach ($this->workloads as [$namespace, $kind, $controller, $cost]) {
            $name = implode('/', [self::CLUSTER, $namespace, $kind, $kind . ':' . $controller]);
            $set[$name] = self::allocation($name, $day, $cost, [
                'cluster' => self::CLUSTER, 'namespace' => $namespace, 'controllerKind' => $kind,
                'controller' => $controller,
            ]);
        }
        if ($this->idle > 0 && ($query['includeIdle'] ?? '') === 'true') {
            $set['__idle__'] = self::allocation('__idle__', $day, $this->idle, ['cluster' => self::CLUSTER]);
        }

        return $set;
    }

    /**
     * @param array<string, string> $properties
     * @return array<string, mixed>
     */
    public static function allocation(string $name, \DateTimeImmutable $day, ?float $cost, array $properties): array
    {
        $window = [
            'start' => $day->format('Y-m-d\TH:i:s\Z'),
            'end'   => $day->modify('+1 day')->format('Y-m-d\TH:i:s\Z'),
        ];

        return [
            'name' => $name, 'properties' => $properties, 'window' => $window, 'minutes' => 1440,
            'cpuCost' => $cost, 'ramCost' => 0, 'sharedCost' => 0, 'totalCost' => $cost,
        ] + $window;
    }
}
