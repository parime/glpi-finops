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

namespace GlpiPlugin\Finops\Gcp;

/**
 * Table d'export de Cloud Billing vers BigQuery, « projet.jeu.table ». Noms documentés :
 * - standard : gcp_billing_export_v1_<compte de facturation>
 * - détaillé (par ressource) : gcp_billing_export_resource_v1_<compte de facturation>
 * https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-tables
 *
 * Le nom est contrôlé strictement : il entre dans le texte de la requête.
 */
final class BillingTable
{
    /** 6 à 30 caractères : https://docs.cloud.google.com/resource-manager/docs/creating-managing-projects */
    public const PROJECT = '[a-z][a-z0-9-]{4,28}[a-z0-9]';
    private const PATTERN = '/^(' . self::PROJECT . ')[.:]([A-Za-z0-9_]{1,1024})\.'
        . '(gcp_billing_export(_resource)?_v1_[A-Za-z0-9]{6}(?:[_-][A-Za-z0-9]{6}){2})$/D';

    private function __construct(
        public readonly string $project,
        public readonly string $dataset,
        public readonly string $table,
        public readonly bool $detailed,
    ) {
    }

    /** Null si ce n'est pas le nom complet d'une table d'export standard ou détaillé. */
    public static function parse(string $name): ?self
    {
        if (preg_match(self::PATTERN, trim($name, " \t\r\n`"), $m) !== 1) {
            return null;
        }

        return new self($m[1], $m[2], $m[3], ($m[4] ?? '') !== '');
    }

    public function name(): string
    {
        return $this->project . '.' . $this->dataset . '.' . $this->table;
    }

    public function kind(): string
    {
        return $this->detailed ? BillingLines::KIND_DETAILED : BillingLines::KIND_STANDARD;
    }
}
