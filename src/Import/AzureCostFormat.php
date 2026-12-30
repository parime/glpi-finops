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

namespace GlpiPlugin\Finops\Import;

/**
 * Export Azure Cost Management « Cost and usage details » en CSV (coût réel, « actual », ou coût
 * amorti, « amortized »), reconnu à ses colonnes et ramené aux colonnes communes du CSV. Issue #4.
 *
 * Références (documentation officielle de Microsoft, adresses relatives à
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/), aucune colonne n'est devinée :
 * - champs du fichier : automate/understand-usage-details-fields
 *   (« Some fields might differ in casing and spacing between account types » : les noms sont
 *   donc comparés sans tenir compte de la casse ni des espaces) ;
 * - schéma Enterprise Agreement : dataset-schema/cost-usage-details-ea ;
 * - schéma Microsoft Customer Agreement : dataset-schema/cost-usage-details-mca ;
 * - coût réel et coût amorti : reservations/understand-reserved-instance-usage-ea et
 *   savings-plan/utilization-cost-reports.
 *
 * L'export au format FOCUS d'Azure (« Cost and usage details (FOCUS) ») porte les colonnes FOCUS :
 * il est lu par FocusFormat, pas ici.
 *
 * Correspondance :
 * - date : Date (« usage or purchase date ») ; vide sur les lignes d'arrondi (RoundingAdjustment),
 *   qui ne portent que la période : BillingPeriodStartDate est alors lue ;
 * - fournisseur : Provider (MCA, « Azure », « Microsoft 365 »...), sinon « azure » ;
 * - compte : SubscriptionId, sinon BillingProfileId puis BillingAccountId (lignes d'arrondi) ;
 * - service : MeterCategory (« blank or unassigned » pour les achats : alors ignoré), puis ProductName ;
 * - ressource : ResourceId, sinon InstanceId (ancien nom), puis ResourceName ;
 * - coût : CostInBillingCurrency (« before credits or taxes ») ;
 * - devise : BillingCurrencyCode, BillingCurrency ou Currency (même sens d'après la documentation) ;
 * - région : ResourceLocation, sinon ResourceLocationNormalized (EA) ou Location (MCA) ;
 * - étiquettes : Tags, lues seulement si la cellule est un objet JSON (la forme CSV des étiquettes
 *   n'est pas documentée pour ces exports ; une autre forme est ignorée plutôt que mal lue).
 *
 * Coût réel ou amorti : les deux exports ont les mêmes colonnes. Le coût réel contient les achats
 * de réservations et de plans d'économies (ChargeType Purchase, PricingModel Reservation ou
 * SavingsPlan) ; le coût amorti n'en contient pas mais a les heures inutilisées (ChargeType
 * UnusedReservation ou UnusedSavingsPlan). Le type d'export est déduit de ces lignes quand il y en
 * a. Importer les deux pour la même période compterait deux fois les engagements.
 *
 * Dates : la documentation ne fixe pas leur forme dans le CSV. AAAA-MM-JJ est lue directement ;
 * pour JJ/MM/AAAA ou MM/JJ/AAAA, l'ordre est déduit du fichier entier (une valeur supérieure à 12
 * désigne le jour) ; s'il reste indécidable, les lignes sont rejetées plutôt que mal datées.
 */
final class AzureCostFormat
{
    /** EA : 59 colonnes, MCA : 67 (version 2026-10-01), plus les colonnes ajoutées ensuite. */
    public const MAX_COLUMNS = 128;

    /** Fournisseur par défaut (pas de colonne Provider en EA). */
    public const PROVIDER = 'azure';

    /** Colonnes qui signent l'export (noms normalisés : minuscules, sans espace). */
    public const SIGNATURE = ['date', 'costinbillingcurrency', 'chargetype'];

    /** Colonne commune => colonnes Azure (normalisées) lues dans l'ordre. */
    public const COLUMNS = [
        'date'     => ['date', 'billingperiodstartdate'],
        'provider' => ['provider'],
        'account'  => ['subscriptionid', 'billingprofileid', 'billingaccountid'],
        'service'  => ['metercategory', 'productname'],
        'resource' => ['resourceid', 'instanceid', 'resourcename'],
        'cost'     => ['costinbillingcurrency'],
        'currency' => ['billingcurrencycode', 'billingcurrency', 'currency'],
        'tags'     => ['tags'],
        'region'   => ['resourcelocation', 'resourcelocationnormalized', 'location'],
    ];

    /** Colonnes obligatoires une fois l'en-tête lu. */
    public const REQUIRED = ['date', 'cost'];

    /** Valeur documentée de MeterCategory pour les achats : sans information de service. */
    public const UNASSIGNED = 'unassigned';

    public const VARIANT_ACTUAL = 'actual';
    public const VARIANT_AMORTIZED = 'amortized';

    /** ChargeType propres au coût amorti (la documentation écrit aussi « UnusedSavingPlan »). */
    public const AMORTIZED_CHARGE_TYPES = ['unusedreservation', 'unusedsavingsplan', 'unusedsavingplan'];

    /** Achats d'engagements, présents seulement dans le coût réel. */
    public const COMMITMENT_PRICING_MODELS = ['reservation', 'savingsplan'];

    public const ORDER_DMY = 'dmy';
    public const ORDER_MDY = 'mdy';

    /**
     * @param list<string|null> $header
     */
    public static function detect(array $header): bool
    {
        return array_diff(self::SIGNATURE, array_keys(self::names($header))) === [];
    }

    /**
     * @param list<string|null> $header
     * @return array<string, list<int>> Colonne commune => positions, par ordre de préférence.
     */
    public static function mapHeader(array $header): array
    {
        $names = self::names($header);
        $map = [];
        foreach (self::COLUMNS as $column => $azureColumns) {
            foreach ($azureColumns as $azureColumn) {
                if (isset($names[$azureColumn])) {
                    $map[$column][] = $names[$azureColumn];
                }
            }
        }

        return $map;
    }

    /**
     * Position d'une colonne (nom normalisé), ou null.
     *
     * @param list<string|null> $header
     */
    public static function position(array $header, string $name): ?int
    {
        return self::names($header)[$name] ?? null;
    }

    /** Valeur d'une cellule : « unassigned » ne désigne aucun service. */
    public static function value(string $column, string $cell): string
    {
        return $column === 'service' && strtolower(trim($cell)) === self::UNASSIGNED ? '' : $cell;
    }

    /** Étiquettes : seulement un objet JSON, sinon rien (forme non documentée). */
    public static function tags(string $cell): string
    {
        $cell = trim($cell);

        return str_starts_with($cell, '{') ? $cell : '';
    }

    /**
     * Type d'export d'après une ligne : amorti (heures inutilisées), réel (achat d'engagement), sinon ''.
     */
    public static function variantOf(string $chargeType, string $pricingModel): string
    {
        $chargeType = strtolower(trim($chargeType));
        if (in_array($chargeType, self::AMORTIZED_CHARGE_TYPES, true)) {
            return self::VARIANT_AMORTIZED;
        }
        $pricingModel = strtolower(trim($pricingModel));
        if ($chargeType === 'purchase' && in_array($pricingModel, self::COMMITMENT_PRICING_MODELS, true)) {
            return self::VARIANT_ACTUAL;
        }

        return '';
    }

    /**
     * Ordre jour/mois des dates JJ/MM/AAAA ou MM/JJ/AAAA d'un fichier : une valeur supérieure à 12
     * en première position désigne le jour (dmy), en deuxième position le jour aussi (mdy). Null si
     * aucune date ne tranche ou si le fichier se contredit.
     *
     * Mois connu ($month, AAAA-MM : rapport de l'API Cost Details demandé pour un seul mois) : quand
     * aucune valeur ne dépasse 12, l'ordre est celui où toutes les dates tombent dans ce mois (si
     * les deux ordres conviennent, chaque date a le même jour et le même mois : dmy est rendu, sans
     * effet sur la date lue).
     *
     * @param iterable<string> $dates
     */
    public static function dateOrder(iterable $dates, ?string $month = null): ?string
    {
        $dmy = $mdy = false;
        $inMonthDmy = $inMonthMdy = true;
        $wanted = $month !== null && preg_match('/^\d{4}-(\d{2})$/', $month, $mm) === 1 ? (int) $mm[1] : 0;
        foreach ($dates as $date) {
            if (preg_match('#^(\d{1,2})/(\d{1,2})/\d{4}\b#', trim($date), $m) !== 1) {
                continue;
            }
            $dmy = $dmy || (int) $m[1] > 12;
            $mdy = $mdy || (int) $m[2] > 12;
            $inMonthDmy = $inMonthDmy && (int) $m[2] === $wanted;
            $inMonthMdy = $inMonthMdy && (int) $m[1] === $wanted;
        }
        if ($dmy !== $mdy) {
            return $dmy ? self::ORDER_DMY : self::ORDER_MDY;
        }
        if ($wanted === 0 || $dmy) {
            return null;
        }
        if ($inMonthDmy) {
            return self::ORDER_DMY;
        }

        return $inMonthMdy ? self::ORDER_MDY : null;
    }

    /** Vrai si la date est de la forme JJ/MM/AAAA ou MM/JJ/AAAA (avec ou sans heure). */
    public static function isSlashDate(string $date): bool
    {
        return preg_match('#^\d{1,2}/\d{1,2}/\d{4}\b#', trim($date)) === 1;
    }

    /**
     * Date ramenée à AAAA-MM-JJ selon l'ordre du fichier ; une date ISO est rendue telle quelle,
     * une date à barres sans ordre connu est rendue vide (ligne rejetée).
     */
    public static function date(string $date, ?string $order): string
    {
        $date = trim($date);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})\b#', $date, $m) !== 1) {
            return $date;
        }
        if ($order === null) {
            return '';
        }
        [$day, $month] = $order === self::ORDER_DMY ? [$m[1], $m[2]] : [$m[2], $m[1]];

        return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $month, (int) $day);
    }

    /**
     * @param list<string|null> $header
     * @return array<string, int> Nom normalisé (minuscules, sans espace) => position (première occurrence).
     */
    private static function names(array $header): array
    {
        $names = [];
        foreach ($header as $position => $name) {
            $name = strtolower((string) preg_replace('/\s+/', '', (string) $name));
            if ($name !== '' && !isset($names[$name])) {
                $names[$name] = $position;
            }
        }

        return $names;
    }
}
