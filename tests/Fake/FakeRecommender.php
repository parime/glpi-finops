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

use GlpiPlugin\Finops\Azure\AzureTransport;

/**
 * Fausse API Recommender de Google Cloud, en lecture seule (issue #263). Adresses, champs et erreurs de la
 * documentation officielle :
 * - https://docs.cloud.google.com/recommender/docs/reference/rest/v1/projects.locations.recommenders.recommendations
 *   (méthode « list ») ;
 * - exemple de réponse : https://docs.cloud.google.com/recommender/docs/using-api#list_recommendations
 * - machine inactive :
 *   https://docs.cloud.google.com/compute/docs/instances/viewing-and-applying-idle-vm-recommendations
 * - erreurs : https://google.aip.dev/193 et
 *   https://github.com/googleapis/googleapis/blob/master/google/api/error_reason.proto
 *
 * Le jeton est délivré par FakeBigQuery, qui vérifie l'assertion et la portée. Données fictives.
 */
final class FakeRecommender implements AzureTransport
{
    public const PROJECT = 'projet-fictif';
    public const ZONE = 'europe-west1-b';
    public const IDLE = 'google.compute.instance.IdleResourceRecommender';
    public const RESIZE = 'google.compute.instance.MachineTypeRecommender';
    public const VM_PREFIX = '//compute.googleapis.com/projects/' . self::PROJECT . '/zones/' . self::ZONE
        . '/instances/';
    private const URL = '#^https://recommender\.googleapis\.com/v1/projects/([^/]+)/locations/([^/]+)'
        . '/recommenders/([^/?]+)/recommendations(?:\?(.*))?$#D';

    public FakeBigQuery $google;
    public int $status = 200;
    /** Motif (« details[].reason ») de l'erreur. */
    public string $reason = '';
    public ?string $rawBody = null;
    public int $pageSize = 1;
    public bool $sameToken = false;
    /** @var array<string, list<array<string, mixed>>> « projet/zone/recommandeur » => recommandations. */
    public array $items = [];
    /** @var list<string> « projet/zone/recommandeur » de chaque appel. */
    public array $requests = [];

    public function __construct()
    {
        $this->google = new FakeBigQuery();
        $this->google->scope = 'https://www.googleapis.com/auth/cloud-platform';
        $this->items = [
            self::PROJECT . '/' . self::ZONE . '/' . self::IDLE   => [self::idle('vm-web'), self::idle('vm-old')],
            self::PROJECT . '/' . self::ZONE . '/' . self::RESIZE => [self::resize('vm-web'), self::grow('vm-db')],
        ];
    }

    /**
     * Machine inactive : exemple de la documentation, économie de 262,09 USD sur 30 jours.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function idle(string $vm, array $changes = []): array
    {
        $operation = ['path' => '/status', 'resource' => self::VM_PREFIX . $vm,
            'resourceType' => 'compute.googleapis.com/Instance'];

        return $changes + [
            'name'               => self::name(self::IDLE, $vm),
            'description'        => "Save cost by stopping Idle VM '" . $vm . "'.",
            'recommenderSubtype' => 'STOP_VM',
            'priority'           => 'P1',
            'lastRefreshTime'    => '2026-12-20T07:56:40Z',
            'etag'               => '"83da314c23f634e1"',
            'stateInfo'          => ['state' => 'ACTIVE'],
            'primaryImpact'      => self::impact('-262', -91533961),
            'content'            => ['operationGroups' => [['operations' => [
                ['action' => 'test', 'value' => 'RUNNING'] + $operation,
                ['action' => 'replace', 'value' => 'TERMINATED'] + $operation,
            ]]]],
        ];
    }

    /**
     * Machine surdimensionnée.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function resize(string $vm, array $changes = []): array
    {
        $operation = ['path' => '/machineType', 'resource' => self::VM_PREFIX . $vm,
            'resourceType' => 'compute.googleapis.com/Instance'];

        return $changes + [
            'name'               => self::name(self::RESIZE, $vm),
            'description'        => 'Save cost by changing machine type from n1-standard-4 to custom-2-5120.',
            'recommenderSubtype' => 'CHANGE_MACHINE_TYPE',
            'priority'           => 'P2',
            'lastRefreshTime'    => '2026-12-20T06:49:21Z',
            'etag'               => '"280b34810bba8a1a"',
            'stateInfo'          => ['state' => 'ACTIVE'],
            'primaryImpact'      => self::impact('-50', 0),
            'content'            => ['operationGroups' => [['operations' => [
                ['action' => 'test', 'valueMatcher' => [
                    'matchesPattern' => '.*zones/' . self::ZONE . '/machineTypes/n1-standard-4',
                ]] + $operation,
                ['action' => 'replace', 'value' => 'zones/' . self::ZONE . '/machineTypes/custom-2-5120'] + $operation,
            ]]]],
        ];
    }

    /**
     * Machine trop petite : Google vise les performances et le coût augmente.
     *
     * @return array<string, mixed>
     */
    public static function grow(string $vm): array
    {
        return self::resize($vm, ['primaryImpact' => ['category' => 'PERFORMANCE'] + self::impact('30', 0)]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function impact(string $units, int $nanos): array
    {
        return ['category' => 'COST', 'costProjection' => [
            'cost'     => ['currencyCode' => 'USD', 'units' => $units, 'nanos' => $nanos],
            'duration' => '2592000s',
        ]];
    }

    public static function name(string $recommender, string $vm): string
    {
        return 'projects/1000000000/locations/' . self::ZONE . '/recommenders/' . $recommender
            . '/recommendations/fictive-' . $vm;
    }

    public function send(string $method, string $url, array $headers, string $body, int $maxBytes): array
    {
        if ($this->google->networkReason !== '' || $url === 'https://oauth2.googleapis.com/token') {
            return $this->google->send($method, $url, $headers, $body, $maxBytes);
        }
        // Lecture seule : toute autre méthode ou adresse est une faute du plugin.
        if ($method !== 'GET' || $body !== '' || preg_match(self::URL, $url, $m) !== 1) {
            throw new \LogicException($method . ' ' . $url);
        }
        $key = $m[1] . '/' . $m[2] . '/' . $m[3];
        $this->requests[] = $key;
        if (($headers['Authorization'] ?? '') !== 'Bearer jeton-fictif') {
            return self::error(401, 'UNAUTHENTICATED', '');
        }
        if ($this->status !== 200) {
            return self::error($this->status, 'FICTIF', $this->reason);
        }
        if ($this->rawBody !== null) {
            return [200, [], $this->rawBody];
        }
        parse_str($m[4] ?? '', $query);
        $from = (int) ($query['pageToken'] ?? 0);
        $items = $this->items[$key] ?? [];
        // Google omet les champs vides : sans recommandation, l'objet est vide.
        $answer = array_filter([
            'recommendations' => array_slice($items, $from, $this->pageSize),
            'nextPageToken'   => $this->sameToken
                ? '1'
                : ($from + $this->pageSize < count($items) ? (string) ($from + $this->pageSize) : ''),
        ]);

        return [200, ['content-type' => 'application/json'], (string) json_encode((object) $answer)];
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function error(int $status, string $code, string $reason): array
    {
        return [$status, [], (string) json_encode(['error' => [
            'code'    => $status,
            'message' => 'Message de Google à ne jamais afficher',
            'status'  => $code,
            'details' => $reason === '' ? [] : [[
                '@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
                'reason'   => $reason,
                'domain'   => 'googleapis.com',
                'metadata' => ['consumer' => 'projects/1000000000', 'service' => 'recommender.googleapis.com'],
            ]],
        ]])];
    }
}
