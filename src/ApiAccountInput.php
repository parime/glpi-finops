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

use GlpiPlugin\Finops\Import\CsvCostParser;
use Session;

/**
 * Saisie commune des comptes lus par une API (AWS, Azure, Microsoft 365) : droits, nom et entité,
 * refus expliqué. La classe qui l'utilise définit RIGHTNAME et validate().
 */
trait ApiAccountInput
{
    use ConfigManagedRights;

    /** Lancer une lecture : droit d'import du plugin. */
    public static function canLaunchRead(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->validate($input, true);

        return $input === false ? false : $input;
    }

    /**
     * Identifiant, entité et nom, contrôlés à la création ou quand ils sont envoyés.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validateIdentity(array $input, bool $creation, string $nameRequired): array|false
    {
        $clean = [];
        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }
        if ($creation || isset($input['entities_id'])) {
            $clean['entities_id'] = (int) ($input['entities_id'] ?? 0);
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse($nameRequired);
            }
        }

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }
}
