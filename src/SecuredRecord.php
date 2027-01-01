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
 * Colonnes chiffrées par GLPIKey (constante SECURED_FIELDS d'un objet) : l'API de GLPI ne les rend pas, et elles ne
 * font pas partie de la saisie que GLPI remet dans le formulaire après un refus. Elles sont donc à saisir de
 * nouveau. Utilisé par RecordBase : un objet qui déclare SECURED_FIELDS n'a rien d'autre à faire.
 */
abstract class SecuredRecord extends CommonDBTM
{
    /** @return list<string> noms des colonnes, sans la table */
    public static function securedColumns(): array
    {
        $constant = static::class . '::SECURED_FIELDS';
        $columns = [];
        foreach (defined($constant) ? (array) constant($constant) : [] as $field) {
            $columns[] = substr((string) $field, (int) strrpos((string) $field, '.') + 1);
        }

        return $columns;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function unsetUndisclosedFields(&$fields)
    {
        parent::unsetUndisclosedFields($fields);
        $fields = array_diff_key($fields, array_flip(self::securedColumns()));
    }

    protected function saveInput()
    {
        $input = $this->input;
        if (is_array($input)) {
            $this->input = array_diff_key($input, array_flip(self::securedColumns()));
        }
        parent::saveInput();
        $this->input = $input;
    }
}
