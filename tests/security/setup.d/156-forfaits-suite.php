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
 * Issue #156 : droit de la vue client des forfaits de temps, pour le seul profil lecteur. Fragment de
 * tests/security/setup.php (variables $DB, $ids, $a, $b, $add).
 */

$DB->updateOrInsert('glpi_profilerights', ['rights' => READ], [
    'profiles_id' => $profileId('FinOps securite - lecteur A', [
        'plugin_finops' => READ, 'computer' => READ, 'appliance' => READ, 'networking' => READ,
    ]),
    'name'        => 'plugin_finops_customer',
]);
