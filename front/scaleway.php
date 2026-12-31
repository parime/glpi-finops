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

use GlpiPlugin\Finops\ApiAccountForm;
use GlpiPlugin\Finops\ScalewayAccount;

// Organisations Scaleway (issue #27), formulaires seulement, sans écran propre : gestion et test de
// connexion depuis la configuration, lecture depuis la page d'import. Droit et entité du compte
// contrôlés pour chaque action par ApiAccountForm.
Session::checkLoginUser();

ApiAccountForm::handle(new ScalewayAccount(), $_POST, [
    'saved'       => __('Scaleway account saved.', 'finops'),
    'deleted'     => __('Scaleway account deleted; the costs already read are kept.', 'finops'),
    'works'       => __('Connection to Scaleway works: the key may read the billing.', 'finops'),
    'test_failed' => __('Connection to Scaleway failed: %s', 'finops'),
    'read_failed' => __('Scaleway read failed, the costs already read are kept: %s', 'finops'),
]);
