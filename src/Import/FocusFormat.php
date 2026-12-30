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
 * Export de coûts au format FOCUS (FinOps Open Cost and Usage Specification, version 1.0 et
 * suivantes), reconnu à ses colonnes obligatoires et ramené aux colonnes communes du CSV.
 *
 * Référence unique : la spécification officielle, https://focus.finops.org/focus-specification/
 * (dépôt https://github.com/FinOps-Open-Cost-and-Usage-Spec/FOCUS_Spec, étiquette v1.0, dossier
 * specification/columns). Aucune colonne n'est devinée : chaque colonne commune vient d'un
 * identifiant de colonne (« Column ID ») de la spécification.
 *
 * - date : ChargePeriodStart (section « Charge Period Start », borne inclusive, UTC) ;
 * - fournisseur : ServiceProviderName (FOCUS 1.3, « Service Provider Name »), sinon ProviderName
 *   (FOCUS 1.0 à 1.2, section « Provider », dépréciée en 1.3 mais toujours obligatoire) ;
 * - compte : SubAccountId (« Sub Account ID », nul quand la charge ne concerne aucun sous-compte),
 *   sinon BillingAccountId (« Billing Account ID », jamais nul) ;
 * - service : ServiceName (« Service Name ») ;
 * - ressource : ResourceId (« Resource ID »), sinon ResourceName (« Resource Name ») ;
 * - coût : BilledCost (« Billed Cost ») : coût facturé, base de la facture, sans amortissement des
 *   achats. EffectiveCost (coût amorti) n'est jamais lu ni ajouté : additionner les deux compterait
 *   deux fois les engagements ;
 * - devise : BillingCurrency (« Billing Currency »), la devise de BilledCost ;
 * - étiquettes : Tags (« Tags », objet JSON clé-valeur, section « Key-Value Format ») ;
 * - région : RegionId (« Region ID »), sinon RegionName (« Region Name »).
 *
 * Catégories de charge (section « Charge Category ») : les lignes Usage, Purchase, Tax, Credit et
 * Adjustment sont toutes gardées, avec leur signe. La section « Billed Cost » impose que la somme
 * de BilledCost d'une période de facturation égale la somme des factures du compte de facturation :
 * écarter une catégorie fausserait ce total. Les corrections (ChargeClass = Correction) sont
 * datées de leur période d'origine par ChargePeriodStart, comme le veut la spécification.
 *
 * Valeurs nulles (section « Null Handling ») : la spécification impose NULL et interdit les chaînes
 * vides ; une cellule « NULL » est donc lue comme vide. Montants (section « Numeric Format ») : la
 * notation scientifique « mEn » est admise et convertie en décimal.
 */
final class FocusFormat
{
    /** Colonnes en plus de celles du CSV commun : les exports FOCUS ont 40 à 60 colonnes, plus les x_*. */
    public const MAX_COLUMNS = 256;

    /** Colonnes obligatoires de FOCUS 1.0 qui signent le format (identifiants exacts de la spécification). */
    public const SIGNATURE = ['BilledCost', 'BillingCurrency', 'ChargeCategory', 'ChargePeriodStart'];

    /** Fournisseur : l'une de ces colonnes est obligatoire selon la version. */
    public const PROVIDER_COLUMNS = ['ServiceProviderName', 'ProviderName'];

    /**
     * Colonne commune => colonnes FOCUS lues dans l'ordre : la première non vide l'emporte.
     */
    public const COLUMNS = [
        'date'     => ['ChargePeriodStart'],
        'provider' => ['ServiceProviderName', 'ProviderName'],
        'account'  => ['SubAccountId', 'BillingAccountId'],
        'service'  => ['ServiceName'],
        'resource' => ['ResourceId', 'ResourceName'],
        'cost'     => ['BilledCost'],
        'currency' => ['BillingCurrency'],
        'tags'     => ['Tags'],
        'region'   => ['RegionId', 'RegionName'],
    ];

    /** Valeur nulle écrite par les exports CSV FOCUS. */
    public const NULL = 'NULL';

    /**
     * Vrai si l'en-tête porte les colonnes obligatoires de FOCUS (noms exacts, sensibles à la casse).
     *
     * @param list<string|null> $header
     */
    public static function detect(array $header): bool
    {
        $names = self::names($header);
        foreach (self::SIGNATURE as $column) {
            if (!isset($names[$column])) {
                return false;
            }
        }
        foreach (self::PROVIDER_COLUMNS as $column) {
            if (isset($names[$column])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string|null> $header
     * @return array<string, list<int>> Colonne commune => positions, par ordre de préférence.
     */
    public static function mapHeader(array $header): array
    {
        $names = self::names($header);
        $map = [];
        foreach (self::COLUMNS as $column => $focusColumns) {
            foreach ($focusColumns as $focusColumn) {
                if (isset($names[$focusColumn])) {
                    $map[$column][] = $names[$focusColumn];
                }
            }
        }

        return $map;
    }

    /** Cellule FOCUS : « NULL » vaut une valeur absente. */
    public static function value(string $cell): string
    {
        return trim($cell) === self::NULL ? '' : $cell;
    }

    /**
     * Montant FOCUS : décimal (précision libre, fixée par le fournisseur) ou notation scientifique
     * « mEn » (section « Numeric Format »), rendu en décimal à 12 chiffres après la virgule pour
     * CsvCostParser::parseAmount ; toute autre forme est rendue telle quelle (puis refusée).
     */
    public static function amount(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^-?\d{1,15}(\.\d{1,30})?([eE]-?\d{1,3})?$/', $value) !== 1) {
            return $value;
        }
        $number = (float) $value;
        if (!is_finite($number) || abs($number) > CsvCostParser::MAX_AMOUNT) {
            return $value;
        }

        return number_format($number, 12, '.', '');
    }

    /**
     * Nom du fournisseur ramené à la forme du CSV commun (minuscules, lettres, chiffres, espace,
     * point, tiret, souligné) : « Amazon Web Services, Inc. » devient « amazon web services inc ».
     */
    public static function provider(string $value): string
    {
        $value = strtolower(trim($value));
        $value = (string) preg_replace('/[^a-z0-9 ._-]+/', ' ', $value);
        $value = trim((string) preg_replace('/ {2,}/', ' ', $value), ' ._-');

        return substr($value, 0, 64);
    }

    /**
     * @param list<string|null> $header
     * @return array<string, int> Nom de colonne exact => position (première occurrence).
     */
    private static function names(array $header): array
    {
        $names = [];
        foreach ($header as $position => $name) {
            $name = trim((string) $name);
            if ($name !== '' && !isset($names[$name])) {
                $names[$name] = $position;
            }
        }

        return $names;
    }
}
