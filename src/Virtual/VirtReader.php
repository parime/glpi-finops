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

namespace GlpiPlugin\Finops\Virtual;

/**
 * Lecture seule d'une plateforme de virtualisation : ses machines avec leurs allocations, sans les modèles.
 *
 * @phpstan-import-type Vm from Machines
 */
interface VirtReader
{
    /**
     * Toutes les machines visibles. Une machine dont le détail ne se lit pas est rendue avec
     * readable = false, jamais estimée.
     *
     * @return list<Vm>
     * @throws VirtException Rien n'est lu, ou aucune machine n'est visible.
     */
    public function machines(): array;

    /**
     * Test de la connexion : nombre de machines visibles, sans leur détail.
     *
     * @throws VirtException
     */
    public function count(): int;
}
