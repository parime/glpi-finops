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
use GlpiPlugin\Finops\AccountingCsv;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PurchaseOrder;
use GlpiPlugin\Finops\PurchaseReport;

// Export CSV des commandes (issue #140) : mêmes filtres, mêmes droits et mêmes commandes que
// front/purchaseorder.php, au format de l'export comptable.
Session::checkRight(Menu::RIGHTNAME, READ);
if (!PurchaseOrder::enabled()) {
    throw new AccessDeniedHttpException();
}

$kind = $_GET['kind'] ?? '';
$kind = in_array($kind, PurchaseReport::EXPORTS, true) ? $kind : PurchaseReport::EXPORT_ORDERS;
header('Content-Type: text/csv; charset=' . AccountingCsv::ENCODINGS[Config::csvSettings()['encoding']]);
header('Content-Disposition: attachment; filename="finops-purchase-' . $kind . '-' . date('Y-m-d') . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo PurchaseReport::csv(PurchaseReport::rows($_GET), $kind);
