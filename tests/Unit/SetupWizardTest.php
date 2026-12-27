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

use CronTask;
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\SetupWizard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Issue #128: common setup assistant component (parime/glpi-plugin-template#37). The storage is
 * injected (no database): progress, skip and finish, refused actions, automatic opening once per
 * session, and the state of the automatic actions step. Assertions on codes, never on texts.
 */
final class SetupWizardTest extends TestCase
{
    /** @var array<string, string> */
    private array $stored = [];

    /** @var array<string, string> */
    private array $states = [];

    private function wizard(): SetupWizard
    {
        $wizard = new SetupWizard(
            'plugin:test',
            fn (string $context): array => $this->stored,
            function (string $context, array $values): void {
                $this->stored = $values + $this->stored;
            },
        );
        foreach (['first', 'second', 'third'] as $key) {
            $wizard->addStep(
                $key,
                'Title ' . $key,
                'Description ' . $key,
                fn (): string => $this->states[$key] ?? SetupWizard::STATE_TODO,
                '/plugins/finops/front/config.php?tab=general&wizard=1',
                'Path ' . $key,
            );
        }

        return $wizard;
    }

    public function testProgressCountsDoneAndRemainingSteps(): void
    {
        $this->states = ['first' => SetupWizard::STATE_DONE, 'third' => SetupWizard::STATE_OPTIONAL];
        $wizard = $this->wizard();

        $this->assertSame(['done' => 1, 'total' => 3, 'remaining' => 1], $wizard->progress());
        $this->assertSame(['first', 'second', 'third'], array_column($wizard->steps(), 'key'));
        $this->assertSame(
            [SetupWizard::STATE_DONE, SetupWizard::STATE_TODO, SetupWizard::STATE_OPTIONAL],
            array_column($wizard->steps(), 'state')
        );
    }

    public function testSkipAndUnskipAStep(): void
    {
        $wizard = $this->wizard();
        $wizard->handle('skip', 'second');

        $steps = array_column($wizard->steps(), 'skipped', 'key');
        $this->assertSame(['first' => false, 'second' => true, 'third' => false], $steps);
        $this->assertSame(2, $wizard->progress()['remaining']);

        // Une étape passée puis faite n'est plus marquée « passée ».
        $this->states['second'] = SetupWizard::STATE_DONE;
        $this->assertFalse(array_column($wizard->steps(), 'skipped', 'key')['second']);

        $this->states['second'] = SetupWizard::STATE_TODO;
        $wizard->handle('unskip', 'second');
        $this->assertFalse(array_column($wizard->steps(), 'skipped', 'key')['second']);
        $this->assertSame(3, $wizard->progress()['remaining']);
    }

    public function testFinishAndReopen(): void
    {
        $wizard = $this->wizard();
        $this->assertFalse($wizard->isFinished());
        $wizard->handle('finish');
        $this->assertTrue($wizard->isFinished());
        $wizard->handle('reopen');
        $this->assertFalse($wizard->isFinished());
    }

    public function testUnknownActionOrStepIsRefused(): void
    {
        $wizard = $this->wizard();
        foreach ([['skip', 'unknown'], ['unskip', ''], ['delete', 'first']] as [$action, $step]) {
            try {
                $wizard->handle($action, $step);
                $this->fail(sprintf('%s %s accepted', $action, $step));
            } catch (InvalidArgumentException) {
                $this->assertSame([], $this->stored);
            }
        }
    }

    public function testInvalidStepDeclarationIsRefused(): void
    {
        $wizard = $this->wizard();
        $cases = [
            ['first', '/plugins/finops/front/config.php'],
            ['Bad key', '/plugins/finops/front/config.php'],
            ['external', 'https://example.org/'],
            ['protocol_relative', '//example.org/'],
        ];
        foreach ($cases as [$key, $url]) {
            try {
                $wizard->addStep($key, 'T', 'D', static fn (): string => SetupWizard::STATE_DONE, $url, 'P');
                $this->fail(sprintf('step %s accepted', $key));
            } catch (InvalidArgumentException) {
                $this->assertCount(3, $wizard->steps());
            }
        }
    }

    public function testInvalidStateIsRefused(): void
    {
        $this->states['first'] = 'maybe';
        $this->expectException(InvalidArgumentException::class);
        $this->wizard()->steps();
    }

    public function testStepHiddenWithoutTheRight(): void
    {
        $wizard = $this->wizard();
        $wizard->addStep(
            'hidden',
            'T',
            'D',
            static fn (): string => SetupWizard::STATE_TODO,
            '/front/profile.php',
            'P',
            ['plugin_finops_no_such_right', READ],
        );
        $this->assertNotContains('hidden', array_column($wizard->steps(), 'key'));
    }

    public function testOpensAutomaticallyOncePerSessionWhileAStepRemains(): void
    {
        $wizard = $this->wizard();
        $session = [];
        $this->assertTrue($wizard->shouldOpenAutomatically($session));
        $this->assertFalse($wizard->shouldOpenAutomatically($session));

        // Nouvelle session : rouvert tant que rien n'est terminé.
        $session = [];
        $wizard->handle('finish');
        $this->assertFalse($wizard->shouldOpenAutomatically($session));

        // Installation déjà configurée : jamais interrompue.
        $wizard->handle('reopen');
        $this->states = array_fill_keys(['first', 'second', 'third'], SetupWizard::STATE_DONE);
        $this->assertFalse($wizard->shouldOpenAutomatically($session));

        // Étapes restantes toutes passées : rien d'indispensable, pas d'ouverture.
        $this->states = [];
        foreach (['first', 'second', 'third'] as $key) {
            $wizard->handle('skip', $key);
        }
        $this->assertFalse($wizard->shouldOpenAutomatically($session));
        $this->assertSame([], $session);
    }

    public function testAutomaticActionsStep(): void
    {
        $ran = ['state' => CronTask::STATE_WAITING, 'lastrun' => '2026-01-05 03:00:00'];
        $tasks = [BudgetMonitor::CRON_NAME => $ran, CostAnomaly::CRON_NAME => $ran];
        $this->assertSame(SetupWizard::STATE_DONE, SetupWizard::cronState($tasks, false, false));

        // Tâche indispensable désactivée, absente ou jamais lancée (cron de GLPI absent).
        $disabled = [CostAnomaly::CRON_NAME => ['state' => CronTask::STATE_DISABLE] + $ran] + $tasks;
        $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::cronState($disabled, false, false));
        $budgetOnly = [BudgetMonitor::CRON_NAME => $ran];
        $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::cronState($budgetOnly, false, false));
        $never = [BudgetMonitor::CRON_NAME => ['lastrun' => null] + $ran] + $tasks;
        $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::cronState($never, false, false));

        // Lecture planifiée demandée par un compte AWS ou Azure : sa tâche doit être activée.
        $off = ['state' => CronTask::STATE_DISABLE, 'lastrun' => null];
        $withReads = $tasks + [AwsAccount::CRON_NAME => $off, AzureSubscription::CRON_NAME => $off];
        $this->assertSame(SetupWizard::STATE_DONE, SetupWizard::cronState($withReads, false, false));
        $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::cronState($withReads, true, false));
        $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::cronState($withReads, false, true));
        $withReads[AwsAccount::CRON_NAME]['state'] = CronTask::STATE_WAITING;
        $this->assertSame(SetupWizard::STATE_DONE, SetupWizard::cronState($withReads, true, false));
    }
}
