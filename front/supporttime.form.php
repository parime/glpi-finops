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
use GlpiPlugin\Finops\SupportFees;
use GlpiPlugin\Finops\SupportStatement;

// Frais forfaitaires (issue #156) : droit UPDATE du plugin ; entité, ticket et mois ouvert vérifiés par
// SupportFees. Clôture et réouverture d'un relevé du temps passé (issue #166). Clore : droit UPDATE du plugin et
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
if (isset($_POST['add_fee']) || isset($_POST['delete_fee'])) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
    if (isset($_POST['add_fee'])) {
        $refusal = SupportFees::add($_POST);
        $message = $refusal === '' ? __('Flat fee saved.', 'finops') : $refusal;
    } elseif (SupportFees::delete((int) $_POST['delete_fee'])) {
        $refusal = '';
        $message = __('Flat fee deleted.', 'finops');
    } else {
        throw new AccessDeniedHttpException();
    }
    Session::addMessageAfterRedirect(htmlescape($message), false, $refusal === '' ? INFO : ERROR);
}
Html::redirect(SupportStatement::url($filters));
