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

use CronTask;
use Entity;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\RecommendationTables;
use GlpiPlugin\Finops\Install\UnderusedTables;
use GlpiPlugin\Finops\NotificationTargetUnderusedAlert;
use GlpiPlugin\Finops\RecommendationMath;
use GlpiPlugin\Finops\UnderusedAlert;
use GlpiPlugin\Finops\UnderusedReview;
use PHPUnit\Framework\TestCase;
use Session;

/**
 * Alerte sur les ressources sous-utilisées (issue #262) : désactivée par défaut, un constat signalé une
 * seule fois, constats justifiés et achats d'engagements exclus, contenu du message. Données fictives,
 * supprimées à la fin. Aucun texte traduit comparé.
 */
final class UnderusedAlertTest extends TestCase
{
    private const PROVIDER = 'finops-test-alert';
    private const TODAY = '2026-03-20';
    private const VM = '/subscriptions/s1/resourceGroups/rg/providers/Microsoft.Compute/virtualMachines/vm-reco';

    private const GCP_VM = '//compute.googleapis.com/projects/projet-fictif/zones/europe-west1-b/instances/vm-idle';

    private int $entity = 0;
    private int $import = 0;
    private mixed $notifications = null;
    private string $notify = '0';

    protected function setUp(): void
    {
        global $CFG_GLPI, $DB;

        $this->notifications = $CFG_GLPI['use_notifications'];
        $CFG_GLPI['use_notifications'] = 1;
        $this->notify = Config::load()['underused_notify'];
        $this->turn('1');
        Session::changeActiveEntities(0, true);
        $this->entity = (int) (new Entity())->add([
            'name' => 'FinOps alert ' . bin2hex(random_bytes(3)), 'entities_id' => 0,
        ]);
        Session::changeActiveEntities(0, true);
        $p = self::PROVIDER;
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency,tags\n"
            . "2026-03-10,$p,acct,Compute,alert-stopped,30,EUR,power=off\n"
            . "2026-03-10,$p,acct,Compute,alert-busy,30,EUR,power=on\n"
        );
        $this->import = (int) (new CostImporter())->import($parsed, $this->entity, 'alert.csv')['import'];
        foreach (
            [
                ['azure_advisor', 'vm', self::VM, 'type-1', RecommendationMath::STATUS_REVIEW, 12.5],
                ['azure_advisor', 'reservation', '/subscriptions/s1', 'type-2', RecommendationMath::STATUS_REVIEW, 90],
                ['aws_coh', 'stop', 'i-0abc123456789de01', 'Stop', RecommendationMath::STATUS_REVIEW, null],
                ['aws_coh', 'plan', '', 'PurchaseSavingsPlans', RecommendationMath::STATUS_REVIEW, 80],
                ['aws_coh', 'dismissed', 'i-0abc123456789de02', 'Stop', RecommendationMath::STATUS_DISMISSED, 7],
                ['gcp_recommender', 'idle', self::GCP_VM, 'STOP_VM', RecommendationMath::STATUS_REVIEW, 40, 'ACTIVE'],
                ['gcp_recommender', 'refused', self::GCP_VM, 'STOP_VM', RecommendationMath::STATUS_REVIEW, 9,
                    'DISMISSED'],
            ] as $row
        ) {
            [$source, $key, $resource, $action, $status, $savings] = $row;
            $DB->insert(RecommendationTables::RECOMMENDATIONS, [
                'provider_status' => $row[6] ?? '',
                'entities_id' => $this->entity, 'source' => $source, 'source_id' => 987654, 'external_key' => $key,
                'provider' => self::PROVIDER, 'resource' => $resource, 'action' => $action, 'status' => $status,
                'monthly_savings' => $savings, 'currency' => 'USD',
            ]);
        }
    }

    protected function tearDown(): void
    {
        global $CFG_GLPI, $DB;

        $CFG_GLPI['use_notifications'] = $this->notifications;
        $this->turn($this->notify);
        $DB->delete('glpi_queuednotifications', ['itemtype' => UnderusedAlert::class]);
        $DB->delete(UnderusedTables::ALERTS, [new \Glpi\DBAL\QueryExpression('true')]);
        $DB->delete(UnderusedTables::REVIEWS, ['entities_id' => $this->entity]);
        $DB->delete(RecommendationTables::RECOMMENDATIONS, ['provider' => self::PROVIDER]);
        (new CostImport())->delete(['id' => $this->import], true);
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        (new Entity())->delete(['id' => $this->entity], true);
    }

    private function turn(string $value): void
    {
        \Config::setConfigurationValues('plugin:finops', ['underused_notify' => $value]);
    }

    /**
     * Constats signalés pour l'entité du test.
     *
     * @return list<string>
     */
    private function alerted(): array
    {
        global $DB;

        $detections = [];
        $iterator = $DB->request(['FROM' => UnderusedTables::ALERTS, 'WHERE' => ['entities_id' => $this->entity]]);
        foreach ($iterator as $row) {
            $detections[] = (string) $row['detection'];
        }
        sort($detections);

        return $detections;
    }

    private function resourceId(string $resource): int
    {
        global $DB;

        return (int) $DB->request([
            'FROM'  => CostTables::RESOURCES,
            'WHERE' => ['provider' => self::PROVIDER, 'resource' => $resource],
        ])->current()['id'];
    }

    public function testNothingIsSentUnlessTurnedOn(): void
    {
        $this->assertSame('0', Config::DEFAULTS['underused_notify']);
        $this->turn('0');
        $this->assertSame(['found' => 0, 'added' => 0, 'notified' => 0], UnderusedAlert::send(self::TODAY));
        $this->assertSame([], $this->alerted());
    }

    public function testEachFindingIsReportedOnceAndAgainWhenItComesBack(): void
    {
        global $DB;

        // La session d'une autre entité n'y change rien : la tâche automatique voit tout.
        UnderusedAlert::send(self::TODAY);
        $this->assertSame(['recommendation', 'recommendation', 'recommendation', 'stopped'], $this->alerted());
        $this->assertSame(0, UnderusedAlert::send(self::TODAY)['added']);

        $where = ['source_id' => 987654, 'external_key' => 'stop'];
        $DB->update(RecommendationTables::RECOMMENDATIONS, ['is_active' => 0], $where);
        $this->assertSame(0, UnderusedAlert::send(self::TODAY)['added']);
        $this->assertSame(['recommendation', 'recommendation', 'stopped'], $this->alerted());
        $DB->update(RecommendationTables::RECOMMENDATIONS, ['is_active' => 1], $where);
        $this->assertSame(1, UnderusedAlert::send(self::TODAY)['added']);
    }

    public function testAJustifiedFindingWaitsForItsReviewDate(): void
    {
        $error = UnderusedReview::justify(
            $this->resourceId('alert-stopped'),
            'stopped',
            'Secours',
            '2026-03-25',
            self::TODAY
        );
        $this->assertSame('', $error);
        UnderusedAlert::send(self::TODAY);
        $this->assertNotContains('stopped', $this->alerted());
        UnderusedAlert::send('2026-03-26');
        $this->assertContains('stopped', $this->alerted());
    }

    public function testMessageGivesTheFindingsAndNeverAddsCurrencies(): void
    {
        global $DB;

        UnderusedAlert::send(self::TODAY);
        $alert = new UnderusedAlert();
        $this->assertTrue($alert->getFromDBByCrit(['entities_id' => $this->entity, 'detection' => 'stopped']));
        $target = new NotificationTargetUnderusedAlert($this->entity, UnderusedAlert::EVENT, $alert);
        $target->addDataForTemplate(UnderusedAlert::EVENT, ['findings' => [
            ['resource' => 'a', 'provider' => 'p', 'detection' => 'stopped', 'saving' => 30.0, 'currency' => 'EUR'],
            ['resource' => 'b', 'provider' => 'p', 'detection' => 'recommendation', 'saving' => 12.5,
                'currency' => 'USD'],
            ['resource' => 'c', 'provider' => 'p', 'detection' => 'recommendation', 'saving' => null,
                'currency' => ''],
        ]]);
        $this->assertSame('3', $target->data['##underused.count##']);
        $this->assertSame('30.00 EUR + 12.50 USD', $target->data['##underused.saving##']);
        /** @var list<array<string, string>> $rows */
        $rows = $target->data['findings'];
        $this->assertSame(['30.00 EUR', '12.50 USD', '-'], array_column($rows, '##finding.saving##'));
        $this->assertNotContains('', array_column($rows, '##finding.label##'));
        $this->assertFalse($target->canNotificationContentBeDisclosed(UnderusedAlert::EVENT));
    }

    public function testDeclarations(): void
    {
        $this->assertNotSame([], UnderusedAlert::cronInfo(UnderusedAlert::CRON_NAME));
        $this->assertSame([], UnderusedAlert::cronInfo('other'));
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(UnderusedAlert::class, UnderusedAlert::CRON_NAME));
        // Date du jour : les coûts du test sont trop anciens, les recommandations restent.
        $this->assertSame(1, UnderusedAlert::cronUnderusedalerts($task));
        $this->assertContains(UnderusedAlert::RECOMMENDATION, $this->alerted());
        $this->assertSame(1, countElementsInTable('glpi_notifications', ['itemtype' => UnderusedAlert::class]));
        $saved = Config::save(['underused_notify' => '0'] + Config::load());
        $this->assertSame('0', $saved['underused_notify']);
        $this->assertFalse(UnderusedAlert::isOn());
    }
}
