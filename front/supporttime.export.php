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
use GlpiPlugin\Finops\SupportPdf;
use GlpiPlugin\Finops\SupportStatement;

// Fichiers du relevé du temps passé (issue #166), avec les droits de front/supporttime.php : relevé
// détaillé (GET, droit READ) et export comptable au format de la configuration, écrit au journal
// (POST, droit UPDATE, jeton CSRF vérifié par GLPI). format=pdf (issue #156) : relevé à remettre au
// client, avec les montants si amounts=1, pour qui lit tous les tickets et toutes les tâches.
Session::checkRight(Menu::RIGHTNAME, READ);

$accounting = isset($_POST['accounting']);
if ($accounting) {
    Session::checkRight(Menu::RIGHTNAME, UPDATE);
}
$filters = SupportStatement::filters($accounting ? $_POST : $_GET, (int) Session::getActiveEntity());
$statement = SupportStatement::build($filters['entity'], $filters['recursive'], $filters['month']);
if ($statement === null || $statement['level'] === SupportAccess::NONE) {
    throw new AccessDeniedHttpException();
}
if (!$accounting && ($_GET['format'] ?? '') === 'pdf') {
    $refusal = SupportPdf::refusal($statement);
    if ($refusal !== '') {
        Session::addMessageAfterRedirect(htmlescape($refusal), false, ERROR);
        Html::redirect(SupportStatement::url($filters));
    }
    $file = SupportPdf::file($statement, $filters, !empty($_GET['amounts']));
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $file['content'];

    return;
}
$file = $accounting
    ? SupportStatement::accountingFile($statement, $filters)
    : SupportStatement::file($statement, $filters);
if ($file === null) {
    // Un montant incomplet (droits partiels, tâche sans tarif) ne part pas en comptabilité.
    Session::addMessageAfterRedirect(htmlescape(
        __('Nothing exported: you must be able to read every task, and every task to bill needs a rate.', 'finops')
    ), false, ERROR);
    Html::redirect(SupportStatement::url($filters));
}
header('Content-Type: text/csv; charset=' . $file['charset']);
header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $file['content'];
