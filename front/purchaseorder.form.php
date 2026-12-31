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
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\PurchaseAssets;
use GlpiPlugin\Finops\PurchaseEntries;
use GlpiPlugin\Finops\PurchaseException;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\PurchaseRequest;

// Fiche d'une commande (issue #140). Lecture : droit READ du plugin et entité de la commande ; créer, modifier,
// recevoir, facturer : droit UPDATE ; supprimer, retirer une réception ou une facture : droit PURGE. Matériels et
// ticket : créés sur un clic, avec les droits GLPI de la personne. CSRF contrôlé par GLPI sur chaque POST (jeton
// sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, READ);
if (!PurchaseOrder::enabled()) {
    throw new AccessDeniedHttpException();
}

$order = new PurchaseOrder();
$say = static function (string $message, int $level = INFO): void {
    Session::addMessageAfterRedirect(htmlescape($message), false, $level);
};

if (isset($_POST['add'])) {
    $entity = (int) ($_POST['entities_id'] ?? -1);
    if (!Session::haveAccessToEntity($entity)) {
        throw new AccessDeniedHttpException();
    }
    $input = $_POST;
    $order->check(-1, CREATE, $input);
    $id = (int) $order->add($_POST);
    if ($id > 0) {
        $say(__('Order saved. Now add its lines.', 'finops'));
        Html::redirect(PurchaseOrder::getFormURLWithID($id));
    }
    Html::redirect(Menu::url('purchaseorder.form', ['entities_id' => $entity]));
}

$id = (int) ($_POST['id'] ?? 0);
$url = PurchaseOrder::getFormURLWithID($id);
if (isset($_POST['purge'])) {
    $order->check($id, PURGE);
    $order->delete(['id' => $id], true);
    $say(__('Order deleted.', 'finops'));
    Html::redirect(Menu::url(Menu::TAB_PURCHASES));
}
if ($_POST !== []) {
    $order->check($id, UPDATE);
    if (isset($_POST['delete_receipt']) || isset($_POST['delete_invoice'])) {
        Session::checkRight(Menu::RIGHTNAME, PURGE);
    }
    try {
        if (isset($_POST['update'])) {
            if ($order->update(['id' => $id] + $_POST)) {
                $say(__('Order saved.', 'finops'));
            }
        } elseif (isset($_POST['action'])) {
            $order->apply(is_string($_POST['action']) ? $_POST['action'] : '');
            $say(sprintf(
                __('New status: %s', 'finops'),
                PurchaseOrder::statuses()[$order->fields['state']]['label']
            ));
        } elseif (isset($_POST['save_line'])) {
            PurchaseEntries::saveLine($order, $_POST, (int) ($_POST['line'] ?? 0));
        } elseif (isset($_POST['delete_line'])) {
            PurchaseEntries::deleteLine($order, (int) $_POST['delete_line']);
        } elseif (isset($_POST['request'])) {
            Html::redirect(Ticket::getFormURLWithID(PurchaseRequest::create($order)));
        } elseif (isset($_POST['receive'])) {
            $units = PurchaseEntries::receive($order, $_POST);
            $say(sprintf(_n('%d unit received.', '%d units received.', $units, 'finops'), $units));
        } elseif (isset($_POST['delete_receipt'])) {
            PurchaseEntries::deleteReceipt($order, (int) $_POST['delete_receipt']);
            $say(__('Receipt removed.', 'finops'));
        } elseif (isset($_POST['create_assets'])) {
            $result = PurchaseAssets::create($order, $_POST);
            $created = $result['created'];
            $say(
                sprintf(_n('%d asset created.', '%d assets created.', $created, 'finops'), $created),
                $created > 0 ? INFO : ERROR
            );
            if ($created > 0 && !$result['financial']) {
                $message = __('Your profile cannot write the financial information: supplier, price and order '
                    . 'number were not filled in.', 'finops');
                $say($message, WARNING);
            }
        } elseif (isset($_POST['invoice'])) {
            PurchaseEntries::invoice($order, $_POST);
            $say(__('Invoice recorded.', 'finops'));
        } elseif (isset($_POST['delete_invoice'])) {
            PurchaseEntries::deleteInvoice($order, (int) $_POST['delete_invoice']);
            $say(__('Invoice removed.', 'finops'));
        }
    } catch (PurchaseException $e) {
        $say($e->getMessage(), ERROR);
    }
    // GLPI rouvre l'onglet d'où vient le formulaire.
    Html::redirect($url);
}

$id = (int) ($_GET['id'] ?? 0);
if ($id > 0) {
    $order->check($id, READ);
} elseif (!PurchaseOrder::canCreate()) {
    throw new AccessDeniedHttpException();
}
$entity = (int) ($_GET['entities_id'] ?? Session::getActiveEntity());
if (!Session::haveAccessToEntity($entity)) {
    $entity = (int) Session::getActiveEntity();
}
Html::header(PageTitle::of('purchaseorder'), '', 'management', Menu::class, Menu::TAB_BUDGETS);
$order->display([
    'id'           => $id,
    'entities_id'  => $entity,
    'suppliers_id' => (int) ($_GET['suppliers_id'] ?? 0),
]);
Html::footer();
