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

namespace GlpiPlugin\Finops;

use CommonDBTM;

/**
 * Élément de GLPI lié à une ligne du plugin (actif, ticket, contrat, budget), présenté pour les
 * gabarits : nom et lien si l'utilisateur peut lire l'élément, sinon son seul numéro.
 */
final class LinkedItem
{
    /**
     * @param CommonDBTM $item Élément déjà chargé.
     * @return array{name: string, url: string}
     */
    public static function present(CommonDBTM $item): array
    {
        $id = (int) $item->getID();
        if (!$item->can($id, READ)) {
            return ['name' => '#' . $id, 'url' => ''];
        }

        return ['name' => (string) $item->getName(), 'url' => (string) $item->getLinkURL()];
    }
}
