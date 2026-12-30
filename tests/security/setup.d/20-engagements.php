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

// Issue #20 : un engagement par entité, qui se termine dans un an. Fragment de tests/security/setup.php
// ($DB, $a, $b).

use GlpiPlugin\Finops\Install\CommitmentTables;

foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $DB->updateOrInsert(CommitmentTables::USAGES, [
        'usage_month'   => (new DateTimeImmutable('first day of last month'))->format('Y-m'),
        'service'       => 'AmazonEC2',
        'currency'      => 'USD',
        'is_commitment' => 1,
        'type'          => 'Reserved Instance',
        'end_date'      => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
        'used'          => 75,
        'unused'        => 25,
    ], ['entities_id' => $entity, 'provider' => 'aws', 'commitment' => 'engagement-securite-' . $suffix]);
}
