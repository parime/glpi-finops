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
 * Requête unique sur l'export standard ou détaillé de Cloud Billing, pour l'API et pour le fichier CSV :
 * un export imbriqué ne s'enregistre pas en CSV
 * (https://docs.cloud.google.com/bigquery/docs/exporting-data#export_limitations), l'utilisateur lance donc
 * la même requête dans la console et dépose son résultat. Champs lus, d'après les schémas officiels :
 * - https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-tables/standard-usage
 * - https://docs.cloud.google.com/billing/docs/how-to/export-data-bigquery-tables/detailed-usage
 *
 * Choix :
 * - crédits : « cost » est avant remise ; chaque type de crédit (credits.type) donne sa propre ligne, de
 *   montant négatif. Coût et crédits additionnés donnent le total de la facture (exemples de Google) ;
 * - mois : les mois entiers de facturation (invoice.month) sont relus, jamais des jours isolés. L'export
 *   ne fait qu'ajouter des lignes : la somme relue tient compte de celles arrivées en retard ;
 * - jour : celui de l'usage à l'heure du Pacifique, comme les exemples de Google ;
 * - partition : _PARTITIONTIME, la date d'arrivée
 *   (https://docs.cloud.google.com/bigquery/docs/querying-partitioned-tables), filtrée depuis quelques jours
 *   avant le premier mois lu : un usage de fin de mois peut être facturé le mois suivant ;
 * - une somme nulle est gardée si des montants non nuls la composent : elle annule un coût déjà importé.
 */
final class BillingQuery
{
    private const MARGIN_DAYS = 7;

    /** Premier mois de facturation lu (AAAA-MM), le mois en cours compris dans $months. */
    public static function firstMonth(string $today, int $months): string
    {
        return gmdate(
            'Y-m',
            (int) strtotime(substr($today, 0, 7) . '-01T00:00:00Z -' . max(0, $months - 1) . ' months')
        );
    }

    /**
     * @param string $firstMonth AAAA-MM
     */
    public static function sql(BillingTable $table, string $firstMonth): string
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $firstMonth) !== 1) {
            throw new \InvalidArgumentException('month');
        }
        $since = gmdate('Y-m-d', (int) strtotime($firstMonth . '-01T00:00:00Z') - self::MARGIN_DAYS * 86400);
        $columns = [
            "FORMAT_DATE('%Y-%m-%d', DATE(usage_start_time, 'US/Pacific')) AS usage_date",
            'invoice.month AS invoice_month',
            'billing_account_id',
            "IFNULL(project.id, '') AS project_id",
            "IFNULL(project.name, '') AS project_name",
            "IFNULL(service.id, '') AS service_id",
            "IFNULL(service.description, '') AS service_description",
            "IFNULL(IFNULL(location.region, location.location), '') AS region",
            "IFNULL(cost_type, '') AS cost_type",
            "IFNULL(adjustment_info.type, '') AS adjustment_type",
            'part.credit_type AS credit_type',
            'currency',
            'TO_JSON_STRING(labels) AS labels',
        ];
        if ($table->detailed) {
            $columns[] = "IFNULL(resource.name, '') AS resource_name";
            $columns[] = "IFNULL(resource.global_name, '') AS resource_global_name";
        }
        $group = implode(', ', range(1, count($columns)));
        $columns[] = 'CAST(ROUND(CAST(SUM(part.amount) AS NUMERIC), 6) AS STRING) AS amount';

        return implode("\n", [
            'SELECT',
            '  ' . implode(",\n  ", $columns),
            'FROM `' . $table->name() . '`',
            'CROSS JOIN UNNEST(ARRAY_CONCAT(',
            "  [STRUCT('' AS credit_type, cost AS amount)],",
            "  ARRAY(SELECT AS STRUCT IFNULL(c.type, 'UNSPECIFIED') AS credit_type, c.amount AS amount",
            '        FROM UNNEST(credits) AS c)',
            ')) AS part',
            "WHERE _PARTITIONTIME >= TIMESTAMP('" . $since . "')",
            "  AND invoice.month >= '" . str_replace('-', '', $firstMonth) . "'",
            'GROUP BY ' . $group,
            'HAVING LOGICAL_OR(part.amount != 0)',
            'ORDER BY ' . $group,
        ]);
    }
}
