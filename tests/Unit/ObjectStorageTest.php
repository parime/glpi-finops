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

use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Files\AzureContainer;
use GlpiPlugin\Finops\Files\FileSourceException;
use GlpiPlugin\Finops\Files\FileStore;
use GlpiPlugin\Finops\Files\S3Bucket;
use GlpiPlugin\Finops\Files\StoredFile;
use GlpiPlugin\Finops\Tests\Fake\FakeObjectStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObjectStorageTest extends TestCase
{
    private FakeObjectStorage $storage;

    protected function setUp(): void
    {
        $this->storage = new FakeObjectStorage();
        $this->storage->objects = [
            'aws/juin 2026+é.csv' => 'abc', 'aws/mai.csv.gz' => 'de', 'aws/manifest.json' => '{}',
            'aws/' => '', 'autre/x.csv' => 'x',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    private function store(string $kind, array $settings = []): FileStore
    {
        $settings += ['url' => 'https://s3.example.org:9000', 'bucket' => FakeObjectStorage::BUCKET, 'prefix' => 'aws/',
            'secret' => FakeObjectStorage::secret(), 'key' => FakeObjectStorage::KEY_ID];

        return $kind === 's3'
            ? new S3Bucket(
                $this->storage,
                $settings['url'],
                FakeObjectStorage::REGION,
                $settings['bucket'],
                $settings['prefix'],
                $settings['key'],
                $settings['secret']
            )
            : new AzureContainer(
                $this->storage,
                FakeObjectStorage::ACCOUNT,
                $settings['bucket'],
                $settings['prefix'],
                FakeObjectStorage::TENANT,
                FakeObjectStorage::CLIENT,
                $settings['secret']
            );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function kinds(): array
    {
        return ['S3' => ['s3'], 'Azure' => ['azure']];
    }

    private function reason(callable $call): string
    {
        try {
            $call();
        } catch (FileSourceException $e) {
            $this->assertNotSame('', $e->label());
            $this->assertStringNotContainsString('finops-detail-24', $e->getMessage() . $e->label());

            return $e->reason;
        }

        return '';
    }

    #[DataProvider('kinds')]
    public function testListsPageByPageAndReads(string $kind): void
    {
        $this->storage->page = 1;
        $store = $this->store($kind);
        $found = $store->listing();
        $this->assertSame(1, $found['ignored']);
        $this->assertSame(0, $found['waiting']);
        $this->assertSame(['aws/juin 2026+é.csv', 'aws/mai.csv.gz'], array_column($found['files'], 'path'));
        $first = $found['files'][0];
        $this->assertSame(3, $first->size);
        $this->assertSame(strtotime('2026-06-01T10:00:00Z'), $first->modified);
        $this->assertStringContainsString(md5('abc'), $first->version);
        $this->assertSame('abc', $store->read($first, 100));
        $this->assertStringEndsWith('/aws/juin%202026%2B%C3%A9.csv', (string) end($this->storage->urls));
    }

    #[DataProvider('kinds')]
    public function testAChangedCutOrVanishedFileIsLeftForLater(string $kind): void
    {
        $store = $this->store($kind);
        $file = $store->listing()['files'][0];
        $this->storage->cut = 2;
        $this->assertNull($store->read($file, 100));
        $this->storage->cut = null;
        unset($this->storage->objects[$file->path]);
        $this->assertNull($store->read($file, 100));
    }

    #[DataProvider('kinds')]
    public function testAFileOverTheLimitIsCutJustAfterIt(string $kind): void
    {
        $store = $this->store($kind);
        $this->assertSame('abc', $store->read(new StoredFile('aws/juin 2026+é.csv', 2, 0, ''), 2));
    }

    #[DataProvider('kinds')]
    public function testStopsWhenThereAreTooManyFiles(string $kind): void
    {
        $this->storage->page = 1;
        $names = array_map(static fn (int $i): string => "aws/$i.csv", range(1, 12));
        $this->storage->objects = array_fill_keys($names, 'x');
        $this->assertSame(FileSourceException::R_TOO_MANY, $this->reason(fn () => $this->store($kind)->listing()));
        $this->assertLessThanOrEqual(12, count($this->storage->urls));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function errors(): array
    {
        return [
            'S3, droit absent'         => ['s3', 403, 'AccessDenied', FileSourceException::R_DENIED],
            'S3, autre région'         => ['s3', 301, 'PermanentRedirect', FileSourceException::R_REGION],
            'S3, région mal signée'    => ['s3', 400, 'AuthorizationHeaderMalformed', FileSourceException::R_REGION],
            'S3, horloge'              => ['s3', 403, 'RequestTimeTooSkewed', FileSourceException::R_CLOCK],
            'S3, trop d\'appels'       => ['s3', 503, 'SlowDown', FileSourceException::R_RATE],
            'S3, archive'              => ['s3', 403, 'InvalidObjectState', FileSourceException::R_FILE_ARCHIVED],
            'S3, panne'                => ['s3', 500, 'InternalError', FileSourceException::R_SERVER],
            'S3, code inconnu'         => ['s3', 400, 'Autre', FileSourceException::R_RESPONSE],
            'Azure, droit absent'      => [
                'azure', 403, 'AuthorizationPermissionMismatch', FileSourceException::R_DENIED,
            ],
            'Azure, archive'           => ['azure', 409, 'BlobArchived', FileSourceException::R_FILE_ARCHIVED],
            'Azure, trop d\'appels'    => ['azure', 503, 'ServerBusy', FileSourceException::R_RATE],
            'Azure, 401 sans code'     => ['azure', 401, '', FileSourceException::R_AUTH],
            'Azure, 404 sans code'     => ['azure', 404, '', FileSourceException::R_NOT_FOUND],
            'Azure, 429 sans code'     => ['azure', 429, '', FileSourceException::R_RATE],
            'Azure, 403 sans code'     => ['azure', 403, '', FileSourceException::R_DENIED],
        ];
    }

    #[DataProvider('errors')]
    public function testEachErrorHasAPlainReason(string $kind, int $status, string $code, string $reason): void
    {
        $store = $this->store($kind);
        $file = $store->listing()['files'][0];
        $this->storage->status = $status;
        $this->storage->code = $code;
        $this->assertSame($reason, $this->reason(fn () => $store->read($file, 100)));
        $this->assertSame($reason, $this->reason(fn () => $store->listing()));
    }

    #[DataProvider('kinds')]
    public function testWrongIdentifiersAndUnknownBucket(string $kind): void
    {
        $wrong = $this->store($kind, ['secret' => 'autre-' . 'secret-fictif']);
        $this->assertSame(FileSourceException::R_AUTH, $this->reason(fn () => $wrong->listing()));
        $unknown = $this->store($kind, ['bucket' => 'inconnu']);
        $this->assertSame(FileSourceException::R_NOT_FOUND, $this->reason(fn () => $unknown->listing()));
    }

    #[DataProvider('kinds')]
    public function testAnUnexpectedAnswerIsRefused(string $kind): void
    {
        foreach (['<html></html>', 'texte', '', '<!DOCTYPE a [<!ENTITY b "c">]><ListBucketResult/>'] as $body) {
            $this->storage->rawBody = $body;
            $store = $this->store($kind);
            $this->assertSame(FileSourceException::R_RESPONSE, $this->reason(fn () => $store->listing()), $body);
        }
    }

    public function testATruncatedListWithoutItsNextPageIsRefused(): void
    {
        $this->storage->rawBody = '<ListBucketResult><IsTruncated>true</IsTruncated></ListBucketResult>';
        $this->assertSame(FileSourceException::R_RESPONSE, $this->reason(fn () => $this->store('s3')->listing()));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function transportFailures(): array
    {
        return [
            'réseau'      => [AzureException::R_NETWORK, FileSourceException::R_NETWORK],
            'adresse'     => [AzureException::R_URL_NOT_ALLOWED, FileSourceException::R_URL_NOT_ALLOWED],
            'refus'       => [AzureException::R_AUTH, FileSourceException::R_AUTH],
            'droit'       => [AzureException::R_DENIED, FileSourceException::R_DENIED],
            'débit'       => [AzureException::R_RATE, FileSourceException::R_RATE],
            'panne'       => [AzureException::R_SERVER, FileSourceException::R_SERVER],
            'trop'        => [AzureException::R_TOO_MUCH, FileSourceException::R_TOO_MANY],
            'inattendu'   => [AzureException::R_FAILED, FileSourceException::R_RESPONSE],
        ];
    }

    #[DataProvider('transportFailures')]
    public function testTransportFailuresAreTranslated(string $transport, string $reason): void
    {
        $this->storage->networkReason = $transport;
        foreach (['s3', 'azure'] as $kind) {
            $this->assertSame($reason, $this->reason(fn () => $this->store($kind)->listing()));
        }
    }

    public function testAmazonIsTheDefaultAddress(): void
    {
        $store = $this->store('s3', ['url' => '']);
        $this->assertSame('https://s3.eu-west-3.amazonaws.com/' . FakeObjectStorage::BUCKET, $store->location());
        $this->assertCount(2, $store->listing()['files']);
        $this->assertStringStartsWith('https://s3.eu-west-3.amazonaws.com/', $this->storage->urls[0]);
    }

    public function testIncompleteSettingsAreRefusedBeforeAnyCall(): void
    {
        foreach (
            [
                ['s3', ['url' => 'http://s3.example.org']], ['s3', ['url' => 'https://s3.example.org/chemin']],
                ['s3', ['bucket' => 'a/b']], ['s3', ['key' => '']], ['s3', ['secret' => '']],
                ['azure', ['bucket' => 'a--b']], ['azure', ['secret' => '']],
            ] as [$kind, $settings]
        ) {
            $this->assertSame(
                FileSourceException::R_SETTINGS,
                $this->reason(fn () => $this->store($kind, $settings)),
                (string) json_encode($settings)
            );
        }
        $this->assertSame([], $this->storage->urls);
    }

    public function testAKeyThatTheHttpClientWouldRewriteIsIgnored(): void
    {
        $this->storage->objects = ['aws/../secret.csv' => 'x', 'aws/./a.csv' => 'y'];
        $this->assertSame(['files' => [], 'waiting' => 0, 'ignored' => 2], $this->store('s3')->listing());
    }

    public function testEveryReasonHasItsOwnMessage(): void
    {
        $labels = [];
        foreach ((new \ReflectionClass(FileSourceException::class))->getConstants() as $name => $reason) {
            if (is_string($reason)) {
                $labels[$name] = (new FileSourceException($reason, 'détail'))->label();
            }
        }
        $this->assertSame($labels, array_unique($labels));
    }

    public function testTheLabelOfAFileIsCleanAndShort(): void
    {
        $file = new StoredFile("dossier/\x01\xFF" . str_repeat('a', 300) . '.csv', 1, 1, '');
        $this->assertSame(255, mb_strlen($file->label()));
        $this->assertStringEndsWith('.csv', $file->label());
        $this->assertTrue(mb_check_encoding((new StoredFile("a\xFF\x02.csv", 1, 1, ''))->label(), 'UTF-8'));
    }
}
