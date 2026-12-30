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

// Issue #20 : engagement au nom, à l'identifiant, au type et au service piégés, dans l'entité A. Fragment de
// tests/security/setup.php xss ($DB, $canary, $ids).

use GlpiPlugin\Finops\Install\CommitmentTables;

$DB->insert(CommitmentTables::USAGES, [
    'entities_id'   => $ids['a'],
    'usage_month'   => (new DateTimeImmutable('first day of last month'))->format('Y-m'),
    'provider'      => 'aws',
    'service'       => $canary,
    'currency'      => 'USD',
    'is_commitment' => 1,
    'commitment'    => $canary,
    'name'          => $canary,
    'type'          => mb_substr($canary, 0, 100),
    'end_date'      => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
    'list_cost'     => 10,
    'list_lines'    => 1,
]);
