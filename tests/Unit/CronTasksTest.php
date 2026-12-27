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

use GlpiPlugin\Finops\Install\CronTasks;
use PHPUnit\Framework\TestCase;

/**
 * Automatic actions of the plugin (#46): registered on install, registered again when the
 * uninstall is refused (GLPI removes them before calling the plugin), declarations checked.
 */
final class CronTasksTest extends TestCase
{
    private const ITEM = 'GlpiPlugin\\Finops\\Item';

    private const TASKS = [
        ['itemtype' => self::ITEM, 'name' => 'finopspurge', 'frequency' => 86400, 'options' => ['state' => 1]],
        ['itemtype' => self::ITEM, 'name' => 'finopssync', 'frequency' => 3600],
    ];

    public function testRegisterPassesEachDeclarationToTheCore(): void
    {
        $calls = [];
        $registrar = static function (
            string $itemtype,
            string $name,
            int $frequency,
            array $options,
        ) use (&$calls): mixed {
            $calls[] = [$itemtype, $name, $frequency, $options];

            // Second task already present: the core returns false and keeps it as it is.
            return $name === 'finopssync' ? false : 12;
        };

        $this->assertSame(1, CronTasks::register(self::TASKS, $registrar));
        $this->assertSame([
            ['GlpiPlugin\\Finops\\Item', 'finopspurge', 86400, ['state' => 1]],
            ['GlpiPlugin\\Finops\\Item', 'finopssync', 3600, []],
        ], $calls);
    }

    public function testRestoreAfterRefusedUninstallRegistersTheTasksAgain(): void
    {
        $registered = [];
        $registrar = static function (string $itemtype, string $name) use (&$registered): bool {
            $registered[] = $name;

            return true;
        };

        $this->assertSame(2, CronTasks::restoreAfterRefusedUninstall(self::TASKS, $registrar));
        $this->assertSame(['finopspurge', 'finopssync'], $registered);
    }

    public function testRestoreAfterRefusedUninstallNeverHidesTheRefusal(): void
    {
        $failing = static function (): never {
            throw new \RuntimeException('database unavailable');
        };
        $this->assertSame(0, CronTasks::restoreAfterRefusedUninstall(self::TASKS, $failing));

        $never = static function (): never {
            throw new \LogicException('must not be called');
        };
        $invalid = [['itemtype' => 'Computer', 'name' => 'x', 'frequency' => 60]];
        $this->assertSame(0, CronTasks::restoreAfterRefusedUninstall($invalid, $never));
        $this->assertSame(0, CronTasks::restoreAfterRefusedUninstall([], $never));
    }

    public function testInvalidDeclarationsAreRefused(): void
    {
        foreach (
            [
                'core itemtype'     => ['itemtype' => 'Computer', 'name' => 'purge', 'frequency' => 60],
                'other plugin'      => ['itemtype' => 'GlpiPlugin\\Other\\Item', 'name' => 'purge', 'frequency' => 60],
                'name with space'   => ['itemtype' => self::ITEM, 'name' => 'my purge', 'frequency' => 60],
                'empty name'        => ['itemtype' => self::ITEM, 'name' => '', 'frequency' => 60],
                'zero frequency'    => ['itemtype' => self::ITEM, 'name' => 'purge', 'frequency' => 0],
                'string frequency'  => ['itemtype' => self::ITEM, 'name' => 'purge', 'frequency' => '60'],
                'options not array' => [
                    'itemtype'  => self::ITEM,
                    'name'      => 'purge',
                    'frequency' => 60,
                    'options'   => 'x',
                ],
                'missing keys'      => [],
            ] as $case => $task
        ) {
            try {
                CronTasks::check($task);
                $this->fail("Declaration accepted: $case");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDeclaredTasksAreValid(): void
    {
        foreach (CronTasks::TASKS as $task) {
            CronTasks::check($task);
        }
        $this->assertSame(count(CronTasks::TASKS), count(array_unique(array_column(CronTasks::TASKS, 'name'))));
    }
}
