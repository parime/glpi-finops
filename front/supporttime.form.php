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

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\SupportAccess;
use GlpiPlugin\Finops\SupportStatement;

// Clôture et réouverture d'un relevé du temps passé (issue #166). Clore : droit UPDATE du plugin et
// lecture de tous les tickets et de toutes les tâches ; rouvrir : droit PURGE et la même lecture.
// Entité de la session seulement. POST, jeton CSRF vérifié par GLPI.
Session::checkRight(Menu::RIGHTNAME, READ);

$filters = SupportStatement::filters($_POST, (int) Session::getActiveEntity());
if (isset($_POST['close']) || isset($_POST['reopen'])) {
    Session::checkRight(Menu::RIGHTNAME, isset($_POST['close']) ? UPDATE : PURGE);
    if (
        SupportAccess::scope($filters['entity'], $filters['recursive']) === null
        || SupportAccess::level(Ticket::class, 'task') !== SupportAccess::FULL
    ) {
        throw new AccessDeniedHttpException();
    }
    $result = isset($_POST['close'])
        ? SupportStatement::requestClose($filters)
        : SupportStatement::requestReopen($filters);
    Session::addMessageAfterRedirect(htmlescape($result['message']), false, $result['done'] ? INFO : WARNING);
}
Html::redirect(SupportStatement::url($filters));
