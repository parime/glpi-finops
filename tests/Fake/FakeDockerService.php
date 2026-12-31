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

use CommonDBTM;
use GlpiPlugin\Finops\DockerBridge;

/**
 * Service of the Docker inventory (issue #13) for a GLPI where that plugin is not installed: same table, same
 * entity rules (CommonDBTM::can()) as GlpiPlugin\Dockerinventory\Service of parime/glpi-docker-inventory. Also
 * stands for ServiceDrift, whose environments() gives groups in the same shape.
 */
final class FakeDockerService extends CommonDBTM
{
    public static bool $view = true;

    /** @var array{groups?: list<array<string, mixed>>} */
    public static array $environments = [];

    /**
     * @param class-string<CommonDBTM>|null $classname
     */
    public static function getTable($classname = null)
    {
        return DockerBridge::SERVICES;
    }

    public static function canView(): bool
    {
        return self::$view;
    }

    /**
     * @return array{groups?: list<array<string, mixed>>}
     */
    public static function environments(int $serviceId = 0): array
    {
        return self::$environments;
    }
}
