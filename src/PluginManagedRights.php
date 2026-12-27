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

use Session;

/**
 * Données de gestion du plugin (budgets, règles de refacturation, forfaits de temps) : le droit
 * UPDATE du plugin crée et modifie, le droit PURGE supprime. La classe déclare RIGHTNAME.
 */
trait PluginManagedRights
{
    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE);
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, PURGE);
    }
}
