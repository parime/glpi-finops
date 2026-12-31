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
use GlpiPlugin\Finops\OutscaleAccount;

// Comptes OUTSCALE (issue #28), formulaires seulement, sans écran propre : gestion et test de
// connexion depuis la configuration, lecture depuis la page d'import. Droit et entité du compte
// contrôlés pour chaque action par ApiAccountForm.
Session::checkLoginUser();

ApiAccountForm::handle(new OutscaleAccount(), $_POST, [
    'saved'       => __('OUTSCALE account saved.', 'finops'),
    'deleted'     => __('OUTSCALE account deleted; the costs already read are kept.', 'finops'),
    'works'       => __('Connection to OUTSCALE works: the key may read the consumption.', 'finops'),
    'test_failed' => __('Connection to OUTSCALE failed: %s', 'finops'),
    'read_failed' => __('OUTSCALE read failed, the costs already read are kept: %s', 'finops'),
]);
