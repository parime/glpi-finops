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

use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\Gcp\RecommendationPlaces;
use GlpiPlugin\Finops\Gcp\RecommendationReader;
use GlpiPlugin\Finops\Gcp\RecommenderClient;
use GlpiPlugin\Finops\Gcp\ServiceAccountKey;
use GlpiPlugin\Finops\RecommendationMath;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use GlpiPlugin\Finops\Tests\Fake\FakeRecommender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Recommandations de VM de Google Cloud (issue #263), contre la fausse API bâtie sur la documentation.
 */
final class GcpRecommendationReaderTest extends TestCase
{
    private const PLACE = ['project' => FakeRecommender::PROJECT, 'zone' => FakeRecommender::ZONE];

    private static function client(FakeRecommender $api, int $maxCalls = 20): RecommenderClient
    {
        return new RecommenderClient($api, ServiceAccountKey::fromJson(FakeBigQuery::key()), time(), $maxCalls);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, rejected: int}
     */
    private static function read(FakeRecommender $api, int $maxCalls = 20): array
    {
        return (new RecommendationReader(self::client($api, $maxCalls)))->read([self::PLACE]);
    }

    private function assertReason(string $reason, callable $call): GcpException
    {
        try {
            $call();
        } catch (GcpException $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }
        $this->fail('exception attendue : ' . $reason);
    }

    public function testEveryPageOfBothRecommendersIsRead(): void
    {
        $api = new FakeRecommender();
        $result = self::read($api);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(4, $api->requests);
        // La recommandation de performances (agrandir une machine) n'est pas une économie.
        $this->assertCount(3, $result['rows']);
        $rows = array_column($result['rows'], null, 'external_id');

        $idle = $rows[FakeRecommender::name(FakeRecommender::IDLE, 'vm-web')];
        $this->assertSame('gcp', $idle['provider']);
        $this->assertSame(FakeRecommender::PROJECT, $idle['account']);
        $this->assertSame(FakeRecommender::ZONE, $idle['region']);
        $this->assertSame(FakeRecommender::VM_PREFIX . 'vm-web', $idle['resource']);
        $this->assertSame('STOP_VM', $idle['action']);
        $this->assertSame('262.0915', $idle['monthly_savings']);
        $this->assertSame('USD', $idle['currency']);
        $this->assertSame('ACTIVE', $idle['provider_status']);
        $this->assertSame('2026-12-20 07:56:40', $idle['refreshed']);
        $this->assertSame('', $idle['target']);

        $resize = $rows[FakeRecommender::name(FakeRecommender::RESIZE, 'vm-web')];
        $this->assertSame('custom-2-5120', $resize['target']);
        $this->assertSame('50.0000', $resize['monthly_savings']);
    }

    public function testAnEmptyZoneIsNotAnError(): void
    {
        $api = new FakeRecommender();
        $api->items = [];
        $this->assertSame(['rows' => [], 'rejected' => 0], self::read($api));
    }

    public function testIncompleteRecommendationsAreLeftOut(): void
    {
        $api = new FakeRecommender();
        $api->pageSize = 10;
        $api->items = [FakeRecommender::PROJECT . '/' . FakeRecommender::ZONE . '/' . FakeRecommender::IDLE => [
            FakeRecommender::idle('a', ['name' => '']),
            FakeRecommender::idle('b', ['content' => []]),
            FakeRecommender::idle('c', ['content' => ['operationGroups' => ['x', ['operations' => ['y']]]]]),
            FakeRecommender::idle('d', ['primaryImpact' => null]),
            FakeRecommender::idle('e', ['stateInfo' => null, 'priority' => 3, 'lastRefreshTime' => 'hier']),
        ]];
        $result = self::read($api);
        $this->assertSame(4, $result['rejected']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame(['', '', ''], [
            $result['rows'][0]['provider_status'], $result['rows'][0]['effort'], $result['rows'][0]['refreshed'],
        ]);
    }

    /**
     * @return array<string, array{0: mixed, 1: list<string>}>
     */
    public static function projections(): array
    {
        $cost = static fn (array $money, mixed $duration = '2592000s'): array => [
            'cost' => $money + ['currencyCode' => 'EUR'], 'duration' => $duration,
        ];

        return [
            'économie'             => [$cost(['units' => '-10', 'nanos' => -500000000]), ['10.5000', 'EUR']],
            'moins d\'une unité'   => [$cost(['nanos' => -250000000]), ['0.2500', 'EUR']],
            'sur 15 jours'         => [$cost(['units' => '-10'], '1296000s'), ['20.0000', 'EUR']],
            'hausse'               => [$cost(['units' => '10']), ['', '']],
            'sans durée'           => [$cost(['units' => '-10'], null), ['', '']],
            'durée nulle'          => [$cost(['units' => '-10'], '0s'), ['', '']],
            'montant illisible'    => [$cost(['units' => 'dix']), ['', '']],
            'sans devise'          => [['cost' => ['units' => '-1'], 'duration' => '2592000s'], ['', '']],
            'sans projection'      => [null, ['', '']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('projections')]
    public function testSavings(mixed $projection, array $expected): void
    {
        $this->assertSame($expected, RecommendationReader::savings($projection));
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function errors(): array
    {
        return [
            'rôle manquant'      => [403, 'IAM_PERMISSION_DENIED', GcpException::R_RECO_FORBIDDEN],
            'refus sans détail'  => [403, '', GcpException::R_RECO_FORBIDDEN],
            'API non activée'    => [403, 'SERVICE_DISABLED', GcpException::R_RECO_DISABLED],
            'zone inconnue'      => [400, '', GcpException::R_RECO_LOCATION],
            'projet inconnu'     => [404, '', GcpException::R_RECO_LOCATION],
            'quota atteint'      => [429, '', GcpException::R_RECO_QUOTA],
            'jeton refusé'       => [401, '', GcpException::R_AUTH],
            'panne'              => [503, '', GcpException::R_SERVER],
        ];
    }

    #[DataProvider('errors')]
    public function testErrorsSayWhatToDoWithoutGoogleText(int $status, string $detail, string $reason): void
    {
        $api = new FakeRecommender();
        $api->status = $status;
        $api->reason = $detail;
        $error = $this->assertReason($reason, static fn () => self::read($api));
        $place = FakeRecommender::PROJECT . ', ' . FakeRecommender::ZONE;
        $this->assertSame($place, $error->place);
        $this->assertStringContainsString($place, $error->label());
        $this->assertStringNotContainsString('Message de Google', $error->label() . $error->getMessage());
        $saved = GcpException::fromSaved($error->saved());
        $this->assertSame([$reason, $error->label()], [$saved->reason, $saved->label()]);
    }

    public function testUnreadableAnswersNetworkAndLimits(): void
    {
        $api = new FakeRecommender();
        foreach (['<html>', '{"recommendations": {"a": 1}}', '{"nextPageToken": 4}'] as $body) {
            $api->rawBody = $body;
            $this->assertReason(GcpException::R_RESPONSE, static fn () => self::read($api));
        }
        $api = new FakeRecommender();
        $api->sameToken = true;
        $this->assertReason(GcpException::R_RESPONSE, static fn () => self::read($api));
        $this->assertReason(GcpException::R_RECO_TOO_MANY, static fn () => self::read(new FakeRecommender(), 3));
        $api = new FakeRecommender();
        $api->google->networkReason = GcpException::R_NETWORK;
        $this->assertReason(GcpException::R_NETWORK, static fn () => self::read($api));
        $api = new FakeRecommender();
        $api->google->tokenStatus = 401;
        $this->assertReason(GcpException::R_AUTH, static fn () => self::read($api));
        $this->assertSame([], $api->requests);
        foreach ([GcpException::R_RECO_NO_ZONE, GcpException::R_RECO_TOO_MANY] as $reason) {
            $this->assertNotSame('', (new GcpException($reason))->label());
        }
        $this->assertSame('network', (new GcpException('network'))->saved());
    }

    public function testPlacesAreCleanedAndCombined(): void
    {
        $typed = " Europe-West1-b,\nus-west4-ai2b ; europe-west1-b";
        $clean = RecommendationPlaces::clean($typed, RecommendationPlaces::ZONE);
        $this->assertSame('europe-west1-b, us-west4-ai2b', $clean);
        $this->assertSame('', RecommendationPlaces::clean(' ', RecommendationPlaces::ZONE));
        foreach (['europe-west1', 'europe-west1-b/../x', '*'] as $bad) {
            $this->assertNull(RecommendationPlaces::clean($bad, RecommendationPlaces::ZONE), $bad);
        }
        $this->assertNull(RecommendationPlaces::clean('Mon/Projet', RecommendationPlaces::projectPattern()));

        $seen = [
            ['project' => 'projet-un', 'zone' => 'us-east1-b'],
            ['project' => 'projet-deux', 'zone' => 'us-east1-c'],
        ];
        $this->assertSame($seen, RecommendationPlaces::build('', '', 'projet-cle', $seen));
        $this->assertSame([$seen[1]], RecommendationPlaces::build('projet-deux', '', 'projet-cle', $seen));
        $this->assertSame(
            [['project' => 'projet-cle', 'zone' => 'us-east1-d']],
            RecommendationPlaces::build('', 'us-east1-d', 'projet-cle', $seen)
        );
        $this->assertCount(4, RecommendationPlaces::build('projet-a, projet-b', 'us-east1-b, us-east1-c', 'x', []));
        $this->assertReason(
            GcpException::R_RECO_NO_ZONE,
            static fn () => RecommendationPlaces::build('projet-trois', '', 'projet-cle', $seen)
        );
        $many = array_map(static fn (int $n): string => 'projet-n' . $n, range(1, RecommendationPlaces::MAX + 1));
        $this->assertReason(
            GcpException::R_RECO_TOO_MANY,
            static fn () => RecommendationPlaces::build(implode(',', $many), 'us-east1-b', 'x', [])
        );
    }

    public function testTheSameMachineIsNotSavedTwice(): void
    {
        $row = static fn (string $savings, string $key, string $state = RecommendationMath::STATUS_REVIEW): array => [
            'state' => $state, 'monthly_savings' => $savings, 'currency' => 'USD', 'exclusive' => $key,
        ];
        $totals = RecommendationMath::totals([
            $row('50', '1|vm-web'), $row('262', '1|vm-web'), $row('10', '1|vm-old'), $row('5', ''), $row('5', ''),
            $row('7', '1|vm-web', RecommendationMath::STATE_ACHIEVED),
        ]);
        $this->assertSame(['USD' => 282.0], $totals['identified']);
        $this->assertSame(['USD' => 7.0], $totals['achieved']);
        $this->assertSame(
            RecommendationMath::STATE_ACHIEVED,
            RecommendationMath::state(RecommendationMath::STATUS_ACCEPTED, true, RecommendationMath::PROVIDER_SUCCEEDED)
        );
    }
}
