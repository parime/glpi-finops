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

// Issue #15 : un contrat et une licence avec un montant par entité, comptés ; la configuration les active.
// Le gestionnaire lit les contrats et les licences, le lecteur aucun des deux. Fragment de
// tests/security/setup.php ($DB, $ids, $a, $b, $add, $profileId).

use GlpiPlugin\Finops\Config as FinopsConfig;
use GlpiPlugin\Finops\Install\NativeCostTables;

FinopsConfig::saveNative(['native_contracts' => 1, 'native_licenses' => 1, 'native_currency' => 'EUR']);
$profileId('FinOps securite - gestionnaire A', ['contract' => READ, 'license' => READ, 'infocom' => READ]);
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $name = 'Contrat cout securite ' . $suffix;
    $contract = new Contract();
    if (!$contract->getFromDBByCrit(['name' => $name])) {
        $add($contract, ['name' => $name, 'entities_id' => $entity, 'begin_date' => date('Y-01-01'), 'duration' => 12]);
        $add(new ContractCost(), [
            'contracts_id' => $contract->getID(), 'name' => 'annee', 'entities_id' => $entity,
            'begin_date' => date('Y-01-01'), 'end_date' => date('Y-12-31'), 'cost' => 1200,
        ]);
    }
    $ids['native_contract_' . $suffix] = (int) $contract->getID();
    $license = new SoftwareLicense();
    if (!$license->getFromDBByCrit(['name' => 'Licence cout securite ' . $suffix])) {
        $software = $add(new Software(), ['name' => 'Logiciel cout securite ' . $suffix, 'entities_id' => $entity]);
        $add($license, [
            'name' => 'Licence cout securite ' . $suffix, 'softwares_id' => $software, 'entities_id' => $entity,
            'expire' => date('Y-12-31'),
        ]);
        // GLPI peut avoir déjà créé les informations financières avec la licence.
        $infocom = new Infocom();
        if (!$infocom->getFromDBforDevice(SoftwareLicense::class, $license->getID())) {
            $add($infocom, ['itemtype' => SoftwareLicense::class, 'items_id' => $license->getID()]);
        }
        $infocom->update(['id' => $infocom->getID(), 'buy_date' => date('Y-01-01'), 'value' => 600]);
    }
    $items = [Contract::class => (int) $contract->getID(), SoftwareLicense::class => (int) $license->getID()];
    foreach ($items as $itemtype => $id) {
        $DB->updateOrInsert(
            NativeCostTables::DECISIONS,
            ['decision' => 'count'],
            ['itemtype' => $itemtype, 'items_id' => $id]
        );
    }
}
