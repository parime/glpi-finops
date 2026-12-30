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

use GlpiPlugin\Finops\Gcp\BigQueryClient;
use GlpiPlugin\Finops\Gcp\BillingTable;
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\Gcp\ServiceAccountKey;
use GlpiPlugin\Finops\Tests\Fake\FakeBigQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BigQueryClientTest extends TestCase
{
    private const LIMIT = 1073741824;

    private static function client(FakeBigQuery $api): BigQueryClient
    {
        return new BigQueryClient($api, ServiceAccountKey::fromJson(FakeBigQuery::key()), 'projet-requetes', time());
    }

    /**
     * @return list<array<string, string>>
     */
    private static function read(FakeBigQuery $api): array
    {
        $rows = [];
        self::client($api)->readRows('SELECT 1', 'EU', self::LIMIT, static function (array $row) use (&$rows): void {
            $rows[] = $row;
        });

        return $rows;
    }

    private function assertReason(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail('Attendu : ' . $reason);
        } catch (GcpException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('Google à ne jamais', $e->getMessage() . $e->label());
        }
    }

    public function testEveryPageIsReadWithOneTokenOnTheTwoGoogleHosts(): void
    {
        $api = new FakeBigQuery();
        $api->rows = [...FakeBigQuery::month(), FakeBigQuery::row(['region' => null])];
        $rows = self::read($api);

        $this->assertCount(5, $rows);
        $this->assertSame('12.5', $rows[0]['amount']);
        $this->assertSame('', $rows[4]['region']);
        $this->assertSame('token run page page', $api->steps());
        $run = $api->requests[1];
        $this->assertSame((string) self::LIMIT, $run['body']['maximumBytesBilled']);
        $this->assertFalse($run['body']['useLegacySql']);
        $this->assertSame('EU', $run['body']['location']);
        $this->assertStringContainsString('/projects/projet-requetes/queries', $run['url']);
        $this->assertStringContainsString('/queries/job_Fictif-1?location=EU', $api->requests[2]['url']);
        $hosts = array_map(static fn (array $r): string => (string) parse_url($r['url'], PHP_URL_HOST), $api->requests);
        $this->assertSame(
            ['oauth2.googleapis.com', 'bigquery.googleapis.com'],
            array_values(array_unique($hosts))
        );
    }

    public function testAnEstimateIsADryRun(): void
    {
        $api = new FakeBigQuery();
        $this->assertSame($api->volume, self::client($api)->estimate('SELECT 1', 'EU'));
        $this->assertSame('token dry', $api->steps());
    }

    public function testASlowQueryIsWaitedForThenGivenUp(): void
    {
        $api = new FakeBigQuery();
        $api->rows = [FakeBigQuery::row()];
        $api->waits = 2;
        $this->assertCount(1, self::read($api));

        $api->waits = 99;
        $this->assertReason(GcpException::R_TIMEOUT, static fn () => self::read($api));
    }

    public function testAnIncompleteOrTooLongResultIsRefused(): void
    {
        $api = new FakeBigQuery();
        $this->assertSame([], self::read($api));
        $api->rows = FakeBigQuery::month();
        $api->announced = 7;
        $this->assertReason(GcpException::R_RESPONSE, static fn () => self::read($api));
        $api->announced = BigQueryClient::MAX_ROWS + 1;
        $this->assertReason(GcpException::R_TOO_MUCH, static fn () => self::read($api));
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function errors(): array
    {
        return [
            'droit manquant'     => [403, 'accessDenied', GcpException::R_FORBIDDEN],
            'quota épuisé'       => [403, 'quotaExceeded', GcpException::R_QUOTA],
            'trop d\'appels'     => [403, 'rateLimitExceeded', GcpException::R_RATE],
            'plafond de volume'  => [400, 'bytesBilledLimitExceeded', GcpException::R_VOLUME],
            'facturation'        => [403, 'billingNotEnabled', GcpException::R_BILLING],
            'table inconnue'     => [404, 'notFound', GcpException::R_NOT_FOUND],
            'requête refusée'    => [400, 'invalidQuery', GcpException::R_REFUSED],
            'jeton refusé'       => [401, 'unauthenticated', GcpException::R_AUTH],
            'réponse trop large' => [403, 'responseTooLarge', GcpException::R_TOO_MUCH],
            'panne'              => [503, 'backendError', GcpException::R_SERVER],
            'panne sans motif'   => [502, '', GcpException::R_SERVER],
            'code inattendu'     => [302, '', GcpException::R_RESPONSE],
        ];
    }

    #[DataProvider('errors')]
    public function testApiErrorsGiveTheirReason(int $status, string $code, string $reason): void
    {
        $api = new FakeBigQuery();
        $api->status = $status;
        $api->reason = $code;
        $this->assertReason($reason, static fn () => self::read($api));
    }

    public function testAnErrorOnALaterPageStopsTheRead(): void
    {
        $api = new FakeBigQuery();
        $api->rows = FakeBigQuery::month();
        $api->status = 503;
        $api->failingStep = 'page';
        $this->assertReason(GcpException::R_SERVER, static fn () => self::read($api));
    }

    public function testTokenAndNetworkFailures(): void
    {
        $api = new FakeBigQuery();
        foreach ([400 => 'auth', 401 => 'auth', 429 => 'rate', 500 => 'server'] as $status => $reason) {
            $api->tokenStatus = $status;
            $this->assertReason($reason, static fn () => self::read($api));
        }
        $api->networkReason = 'network';
        $this->assertReason(GcpException::R_NETWORK, static fn () => self::read($api));
        $api->networkReason = 'url_not_allowed';
        $this->assertReason(GcpException::R_URL_NOT_ALLOWED, static fn () => self::read($api));
    }

    public function testUnexpectedAnswersAreRefused(): void
    {
        $job = '"jobReference":{"jobId":"j"}';
        $bodies = ['', 'pas du JSON', '{"jobComplete":true}', '{"jobReference":{"jobId":"../x"},"jobComplete":true}',
            '{' . $job . '}', '{' . $job . ',"jobComplete":true}',
            '{' . $job . ',"jobComplete":true,"totalRows":"1"}',
            '{' . $job . ',"jobComplete":true,"totalRows":"1","schema":{"fields":[{"name":"a"}]},"rows":[{"f":[]}]}',
        ];
        foreach ($bodies as $body) {
            $api = new FakeBigQuery();
            $api->rawBody = $body;
            $this->assertReason(GcpException::R_RESPONSE, static fn () => self::read($api));
        }
        $api = new FakeBigQuery();
        $api->rawBody = '{"jobComplete":true}';
        $this->assertReason(GcpException::R_RESPONSE, static fn () => self::client($api)->estimate('SELECT 1', 'EU'));
    }

    public function testOnlyAServiceAccountKeyIsAccepted(): void
    {
        $key = ServiceAccountKey::fromJson(FakeBigQuery::key());
        $this->assertSame([FakeBigQuery::EMAIL, 'projet-fictif'], [$key->email, $key->project]);
        $this->assertStringNotContainsString('example.test', $key->toJson());
        $this->assertSame($key->toJson(), ServiceAccountKey::fromJson($key->toJson())->toJson());

        $small = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($small);
        openssl_pkey_export($small, $short);
        $bad = ['', 'x', '[]', FakeBigQuery::key(['type' => 'authorized_user']),
            FakeBigQuery::key(['client_email' => 'personne@example.test']),
            FakeBigQuery::key(['private_key' => 'file:///etc/passwd']),
            FakeBigQuery::key(['private_key' => ['x']]),
            FakeBigQuery::key(['private_key' => $short]),
            FakeBigQuery::key(['x' => str_repeat('a', 20000)])];
        foreach ($bad as $json) {
            $this->assertReason(GcpException::R_KEY, static fn () => ServiceAccountKey::fromJson($json));
        }
    }

    public function testOnlyBillingExportTablesAreAccepted(): void
    {
        $table = BillingTable::parse(' `' . FakeBigQuery::TABLE . '` ');
        $this->assertNotNull($table);
        $this->assertSame([FakeBigQuery::TABLE, false], [$table->name(), $table->detailed]);
        $this->assertTrue(BillingTable::parse(FakeBigQuery::DETAILED)?->detailed);
        $end = 'gcp_billing_export_v1_0A1B2C_3D4E5F_6A7B8C';
        $refused = ['', 'facturation.' . $end, 'projet-fictif.facturation.clients', 'Projet.facturation.' . $end,
            FakeBigQuery::TABLE . '` WHERE true --', 'projet-fictif.jeu-x.' . $end];
        foreach ($refused as $bad) {
            $this->assertNull(BillingTable::parse($bad), $bad);
        }
    }
}
