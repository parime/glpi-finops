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

use GlpiPlugin\Finops\Import\CostImporter;

/**
 * Fin commune d'une lecture par API dont les montants peuvent être révisés (IA générative, Scaleway,
 * OUTSCALE, Google Cloud) : corrige les lignes déjà importées, importe les nouvelles et enregistre l'état du
 * compte. Les mois clos ne changent jamais. La classe qui l'utilise est un compte (entities_id, name,
 * last_*).
 */
trait RevisedCostImport
{
    /**
     * @param array{rows: list<array<string, string>>, rejected: int, ...} $parsed Coûts nuls compris :
     *     un montant corrigé peut devenir nul.
     * @return array{ok: true, message: string, created: int, known: int, corrected: int, rejected: int,
     *     frozen: int}
     */
    private function importRevised(array $parsed, string $source, string $now): array
    {
        $entity = (int) $this->fields['entities_id'];
        $importer = new CostImporter();
        $corrected = $importer->correct($parsed['rows'], $entity);
        $rows = array_values(array_filter(
            $parsed['rows'],
            static fn (array $row): bool => (float) $row['cost'] !== 0.0
        ));
        $import = $importer->import(
            ['rows' => $rows, 'rejected' => $parsed['rejected']],
            $entity,
            (string) $this->fields['name'],
            $source
        );
        $this->writeStatus([
            'last_read' => $now, 'last_success' => $now, 'last_status' => OvhAccount::STATUS_OK,
            'last_message' => '', 'plugin_finops_costimports_id' => $import['import'],
        ]);

        return ['ok' => true, 'message' => '', 'created' => $import['created'], 'known' => $import['known'],
            'corrected' => $corrected, 'rejected' => $parsed['rejected'], 'frozen' => $import['frozen']];
    }

    /** Échec : aucune ligne écrite, la date de la dernière lecture réussie est gardée. */
    private function readFailed(string $reason, string $now): void
    {
        $this->writeStatus([
            'last_read' => $now, 'last_status' => OvhAccount::STATUS_ERROR, 'last_message' => $reason,
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(array $values): void
    {
        global $DB;

        $DB->update(self::getTable(), $values, ['id' => (int) $this->getID()]);
        $this->fields = $values + $this->fields;
    }
}
