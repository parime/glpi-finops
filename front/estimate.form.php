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

declare(strict_types=1);

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Estimate;
use GlpiPlugin\Finops\EstimateException;
use GlpiPlugin\Finops\EstimateStore;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Pricing\PriceException;

// Écritures de l'onglet « Estimation FinOps » (issue #170) : droit UPDATE de FinOps et droit de modifier le ticket,
// le changement ou le projet. CSRF contrôlé par GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous
// GLPI 12). Le seul appel vers l'extérieur est la lecture des prix publics d'Azure, sur un clic et si l'administrateur
// l'a activée.
Session::checkRight(Menu::RIGHTNAME, UPDATE);
$item = Estimate::item($_POST['itemtype'] ?? '', $_POST['items_id'] ?? 0, UPDATE);

$say = static function (string $message, int $level = INFO): void {
    Session::addMessageAfterRedirect(htmlescape($message), false, $level);
};

try {
    if (isset($_POST['save_line'])) {
        EstimateStore::saveLine($item, $_POST, (int) ($_POST['line'] ?? 0));
        $say(__('Line of the estimate saved.', 'finops'));
    } elseif (isset($_POST['delete_line'])) {
        EstimateStore::deleteLine($item, (int) $_POST['delete_line']);
        $say(__('Line of the estimate removed.', 'finops'));
    } elseif (isset($_POST['clear'])) {
        EstimateStore::forget($item);
        $say(__('Estimate deleted.', 'finops'));
    } elseif (isset($_POST['set_budget'])) {
        EstimateStore::setBudget($item, is_string($_POST['target'] ?? null) ? $_POST['target'] : '');
        $say(__('Budget of the estimate saved. The budget itself is not changed.', 'finops'));
    } elseif (isset($_POST['add_grid'])) {
        EstimateStore::addFromGrid($item, $_POST);
        $say(__('Line of the estimate saved.', 'finops'));
    } elseif (isset($_POST['import_infracost'])) {
        $file = $_FILES['infracost'] ?? null;
        if (
            !is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK
            || (int) $file['size'] > Config::maxUploadBytes() || !is_uploaded_file((string) $file['tmp_name'])
        ) {
            throw new EstimateException(__('The file could not be read, or it is too large.', 'finops'));
        }
        $result = EstimateStore::importInfracost(
            $item,
            (string) file_get_contents((string) $file['tmp_name']),
            is_string($_POST['mode'] ?? null) ? $_POST['mode'] : ''
        );
        $say(sprintf(
            _n('%d resource added to the estimate.', '%d resources added to the estimate.', $result['lines'], 'finops'),
            $result['lines']
        ) . ($result['free'] > 0 ? ' ' . sprintf(
            _n('%d resource at no cost left out.', '%d resources at no cost left out.', $result['free'], 'finops'),
            $result['free']
        ) : ''));
    } elseif (isset($_POST['search_azure']) || isset($_POST['add_azure'])) {
        if (!Estimate::azureEnabled()) {
            throw new AccessDeniedHttpException();
        }
        if (isset($_POST['add_azure'])) {
            EstimateStore::addFromAzure($item, $_POST);
            $say(__('Line of the estimate saved.', 'finops'));
        } else {
            $count = EstimateStore::searchAzure($item, $_POST);
            $count > 0
                ? $say(sprintf(_n('%d public price found.', '%d public prices found.', $count, 'finops'), $count))
                : $say(__('Azure publishes no price for this size in this region.', 'finops'), WARNING);
        }
    }
} catch (EstimateException $e) {
    $say($e->getMessage(), ERROR);
} catch (PriceException $e) {
    $say($e->label(), ERROR);
}
Html::redirect(Estimate::tabUrl($item));
