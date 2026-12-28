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

use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CohRecommendationReader;
use GlpiPlugin\Finops\Aws\CostOptimizationHubClient;
use GlpiPlugin\Finops\Tests\Fake\FakeCostOptimizationHub;
use PHPUnit\Framework\TestCase;

/**
 * Lecture d'AWS Cost Optimization Hub contre le faux serveur bâti sur la documentation officielle
 * (tests/Fake/FakeCostOptimizationHub.php, sources citées dans le fichier) :
 * https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_CostOptimizationHub_ListRecommendations.html
 */
final class CohRecommendationReaderTest extends TestCase
{
    private function client(
        FakeCostOptimizationHub $fake,
        string $key = FakeCostOptimizationHub::ACCESS_KEY,
        int $maxCalls = 10
    ): CostOptimizationHubClient {
        return new CostOptimizationHubClient(
            $fake,
            $key,
            FakeCostOptimizationHub::SECRET,
            $maxCalls,
            static fn (): int => 1797724800
        );
    }

    private function reason(callable $call): string
    {
        try {
            $call();
        } catch (AwsException $e) {
            return $e->reason;
        }
        $this->fail('AwsException attendue');
    }

    public function testReadsAllPagesAndNormalisesEachRecommendation(): void
    {
        $fake = new FakeCostOptimizationHub();
        $client = $this->client($fake);
        $result = (new CohRecommendationReader($client))->read();

        // Trois recommandations, deux par page : deux appels, le second avec le jeton reçu.
        $this->assertSame(2, $client->calls());
        $this->assertSame(1000, $fake->requests[0]['maxResults']);
        $this->assertFalse($fake->requests[0]['includeAllRecommendations']);
        $this->assertArrayNotHasKey('nextToken', $fake->requests[0]);
        $this->assertSame('fake-next-2', $fake->requests[1]['nextToken']);
        $this->assertSame(0, $result['rejected']);
        $this->assertCount(3, $result['rows']);

        $ec2 = $result['rows'][0];
        $this->assertSame('fake-reco-ec2-rightsize', $ec2['external_id']);
        $this->assertSame('aws', $ec2['provider']);
        $this->assertSame(FakeCostOptimizationHub::ACCOUNT, $ec2['account']);
        $this->assertSame(FakeCostOptimizationHub::INSTANCE, $ec2['resource']);
        $this->assertCount(2, $ec2['resources']);
        $this->assertSame('Rightsize', $ec2['action']);
        $this->assertSame('m5.xlarge', $ec2['summary']);
        $this->assertSame('m5.large', $ec2['target']);
        $this->assertSame('41.5000', $ec2['monthly_savings']);
        $this->assertSame('USD', $ec2['currency']);
        $this->assertSame('Medium', $ec2['effort']);
        $this->assertSame('2026-12-20 00:00:00', $ec2['refreshed']);
        $this->assertSame('8.0000', $result['rows'][1]['monthly_savings']);
        $this->assertSame(
            [FakeCostOptimizationHub::VOLUME, FakeCostOptimizationHub::VOLUME_ARN],
            $result['rows'][1]['resources']
        );
    }

    public function testRecommendationWithoutIdentifierIsLeftOut(): void
    {
        $fake = new FakeCostOptimizationHub();
        $fake->items[] = ['accountId' => FakeCostOptimizationHub::ACCOUNT, 'estimatedMonthlySavings' => 3];
        $fake->items[] = 'not an object';
        $result = (new CohRecommendationReader($this->client($fake)))->read();
        $this->assertCount(3, $result['rows']);
        $this->assertSame(2, $result['rejected']);
    }

    public function testErrorsGiveTheDocumentedReasons(): void
    {
        $fake = new FakeCostOptimizationHub();
        $this->assertSame(AwsException::R_COH_DENIED, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake, FakeCostOptimizationHub::DENIED_KEY)))->read()
        ));
        $this->assertSame(AwsException::R_AUTH, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake, 'AKIAUNKNOWNKEY000001')))->read()
        ));
        $fake->forced = FakeCostOptimizationHub::error(400, 'ThrottlingException');
        $this->assertSame(AwsException::R_RATE, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake)))->read()
        ));
        $fake->forced = FakeCostOptimizationHub::error(500, 'InternalServerException');
        $this->assertSame(AwsException::R_SERVER, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake)))->read()
        ));
        $fake->forced = [200, '[1, 2]'];
        $this->assertSame(AwsException::R_RESPONSE, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake)))->read()
        ));
        // Un nextToken déjà reçu (boucle) est refusé.
        $fake->forced = [200, '{"items": [], "nextToken": "again"}'];
        $client = $this->client($fake);
        $loop = $this->reason(fn () => (new CohRecommendationReader($client))->read());
        $this->assertSame(AwsException::R_RESPONSE, $loop);
    }

    public function testCallsAreBoundedAndKeysChecked(): void
    {
        $fake = new FakeCostOptimizationHub();
        $fake->pageSize = 1;
        $this->assertSame(AwsException::R_TOO_MUCH, $this->reason(
            fn () => (new CohRecommendationReader($this->client($fake, FakeCostOptimizationHub::ACCESS_KEY, 2)))->read()
        ));
        $this->assertCount(2, $fake->requests);
        $this->assertSame(AwsException::R_KEYS, $this->reason(
            fn () => new CostOptimizationHubClient($fake, 'bad key', FakeCostOptimizationHub::SECRET, 10)
        ));
    }
}
