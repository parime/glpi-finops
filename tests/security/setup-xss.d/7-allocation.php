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

/**
 * Issue #7 : règle de refacturation piégée dans l'entité A (nom, étiquette, valeur partagée, clé
 * manuelle et commentaire écrits sans passer par la validation), et ligne de coût dont le centre de
 * coût est piégé (relevé de showback). Fragment de tests/security/setup.php xss ($insert, $canary,
 * $ids, $out).
 */

$out['rule'] = $insert('chargebackrules', [
    'entities_id' => $ids['a'], 'name' => $canary, 'dimension' => 'tag', 'tag_key' => $canary,
    'shared_scope' => 'tag', 'shared_value' => $canary, 'method' => 'fixed',
    'allocation_keys' => $canary . '=100', 'is_active' => 1, 'comment' => $canary,
    'date_creation' => date('Y-m-d H:i:s'),
]);
$insert('costlines', [
    'entities_id' => $ids['a'], 'plugin_finops_costimports_id' => 0, 'usage_date' => '2026-08-15',
    'usage_month' => '2026-08', 'provider' => 'finops-xss-alloc', 'account' => $canary, 'service' => $canary,
    'resource' => 'xss-alloc', 'cost' => '3.000000', 'currency' => 'EUR',
    'tags' => json_encode(['cost-center' => $canary, $canary => $canary]),
    'source_key' => hash('sha256', 'xss-alloc-' . microtime()), 'date_creation' => date('Y-m-d H:i:s'),
]);
