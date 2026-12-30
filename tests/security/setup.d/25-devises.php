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

// Issue #25 : devise de référence, un coût en XTS (code réservé aux essais) dans l'entité A et son taux.
// Fragment de tests/security/setup.php ($DB, $ids, $a).

use GlpiPlugin\Finops\Config as FinopsConfig;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ExchangeRateTables;

FinopsConfig::save(['reference_currency' => 'EUR'] + FinopsConfig::load());
$month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
$DB->updateOrInsert(CostTables::LINES, [
    'provider'    => 'finops-securite-a', 'resource' => 'securite-25', 'cost' => 10, 'currency' => 'XTS',
    'usage_month' => $month, 'usage_date' => $month . '-01',
], ['entities_id' => $a, 'source_key' => 'securite-25']);
$rate = ['usage_month' => $month, 'currency' => 'XTS', 'reference_currency' => 'EUR'];
$DB->updateOrInsert(ExchangeRateTables::RATES, ['rate' => '2.0000000000'], $rate);
$ids['exchange_rate'] = (int) $DB->request(['FROM' => ExchangeRateTables::RATES, 'WHERE' => $rate])->current()['id'];
