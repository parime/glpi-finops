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
 * Export AWS Cost and Usage Report (CUR) en CSV, reconnu à ses colonnes et ramené aux colonnes
 * communes du CSV. Issue #3.
 *
 * Deux formes, d'après la documentation officielle d'AWS ; aucune colonne n'est devinée :
 *
 * - CUR « historique » (legacy) : en-têtes « catégorie/Colonne », dictionnaire
 *   https://docs.aws.amazon.com/cur/latest/userguide/data-dictionary.html, colonnes de ligne
 *   https://docs.aws.amazon.com/cur/latest/userguide/Lineitem-columns.html, de produit
 *   https://docs.aws.amazon.com/cur/latest/userguide/product-columns.html et d'étiquettes
 *   https://docs.aws.amazon.com/cur/latest/userguide/resource-tags-columns.html ;
 * - CUR 2.0 (AWS Data Exports, table COST_AND_USAGE_REPORT, schéma fixe en snake_case) :
 *   https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2.html, colonnes de ligne
 *   https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2-line-item.html et de
 *   produit https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2-product.html.
 *
 * Correspondance :
 * - date : lineItem/UsageStartDate | line_item_usage_start_date (début de l'usage, UTC, inclus) ;
 * - fournisseur : toujours « aws » (le CUR est la facture AWS, il n'a pas de colonne fournisseur) ;
 * - compte : lineItem/UsageAccountId | line_item_usage_account_id (compte qui a consommé) ;
 * - service : product/ProductName puis lineItem/ProductCode | line_item_product_code puis
 *   product_servicecode ;
 * - ressource : lineItem/ResourceId | line_item_resource_id (vide pour les taxes et remises ; en
 *   CUR 2.0, présente seulement si l'export inclut les identifiants de ressource) ;
 * - coût : lineItem/UnblendedCost | line_item_unblended_cost (coût non mixé, celui de la facture) ;
 * - devise : lineItem/CurrencyCode | line_item_currency_code ;
 * - région : product/region puis product/regioncode | product_region_code ;
 * - étiquettes (CUR historique seulement) : une colonne par étiquette, resourceTags/user:<clé>
 *   pour les étiquettes définies par l'utilisateur (clé gardée sans « user: ») et
 *   resourceTags/aws:<clé> pour celles créées par AWS (clé gardée entière). Une cellule vide
 *   signifie que la ressource ne porte pas l'étiquette.
 *
 * Types de ligne (lineItem/LineItemType) : toutes les lignes sont gardées avec leur signe (usage,
 * taxes, remises, crédits, remboursements, frais, Savings Plans...). La ligne SavingsPlanNegation
 * annule le coût d'un usage couvert par un Savings Plan : l'écarter compterait cet usage deux fois.
 * La somme importée égale ainsi le coût non mixé de la facture.
 *
 * Limite : en CUR 2.0, les étiquettes sont dans la colonne « resource_tags » de type map, dont la
 * sérialisation en CSV n'est pas documentée par AWS ; elle n'est donc pas lue. Pour garder les
 * étiquettes, exporter le CUR historique, ou le format FOCUS d'AWS (déjà reconnu, voir FocusFormat).
 */
final class AwsCurFormat
{
    /** Le CUR historique a une colonne par étiquette et par attribut de produit : jusqu'à 512 colonnes. */
    public const MAX_COLUMNS = 512;

    /** Fournisseur de toutes les lignes. */
    public const PROVIDER = 'aws';

    /** Colonnes qui signent chaque forme (noms exacts de la documentation, sensibles à la casse). */
    public const SIGNATURES = [
        'legacy' => ['lineItem/UsageStartDate', 'lineItem/UnblendedCost', 'lineItem/LineItemType'],
        'cur2'   => ['line_item_usage_start_date', 'line_item_unblended_cost', 'line_item_line_item_type'],
    ];

    /**
     * Colonne commune => colonnes AWS lues dans l'ordre : la première non vide l'emporte. Les
     * colonnes des deux formes sont listées ensemble : un fichier n'en porte qu'une.
     */
    public const COLUMNS = [
        'date'     => ['lineItem/UsageStartDate', 'line_item_usage_start_date'],
        'account'  => ['lineItem/UsageAccountId', 'line_item_usage_account_id'],
        'service'  => ['product/ProductName', 'lineItem/ProductCode', 'line_item_product_code', 'product_servicecode'],
        'resource' => ['lineItem/ResourceId', 'line_item_resource_id'],
        'cost'     => ['lineItem/UnblendedCost', 'line_item_unblended_cost'],
        'currency' => ['lineItem/CurrencyCode', 'line_item_currency_code'],
        'region'   => ['product/region', 'product/regioncode', 'product_region_code'],
    ];

    /** Colonnes obligatoires une fois l'en-tête lu (le fournisseur est fixe). */
    public const REQUIRED = ['date', 'cost'];

    /** Préfixe des colonnes d'étiquettes du CUR historique. */
    public const TAG_PREFIX = 'resourceTags/';

    /** Préfixe des étiquettes définies par l'utilisateur, retiré de la clé. */
    public const USER_TAG_PREFIX = 'user:';

    /**
     * Vrai si l'en-tête porte les colonnes qui signent le CUR historique ou le CUR 2.0.
     *
     * @param list<string|null> $header
     */
    public static function detect(array $header): bool
    {
        $names = self::names($header);
        foreach (self::SIGNATURES as $signature) {
            if (array_diff($signature, array_keys($names)) === []) {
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
        foreach (self::COLUMNS as $column => $awsColumns) {
            foreach ($awsColumns as $awsColumn) {
                if (isset($names[$awsColumn])) {
                    $map[$column][] = $names[$awsColumn];
                }
            }
        }

        return $map;
    }

    /**
     * Colonnes d'étiquettes du CUR historique.
     *
     * @param list<string|null> $header
     * @return array<int, string> Position => clé de l'étiquette.
     */
    public static function tagColumns(array $header): array
    {
        $tags = [];
        foreach (self::names($header) as $name => $position) {
            if (!str_starts_with($name, self::TAG_PREFIX)) {
                continue;
            }
            $key = substr($name, strlen(self::TAG_PREFIX));
            if (str_starts_with($key, self::USER_TAG_PREFIX)) {
                $key = substr($key, strlen(self::USER_TAG_PREFIX));
            }
            if ($key !== '') {
                $tags[$position] = $key;
            }
        }

        return $tags;
    }

    /**
     * Étiquettes d'une ligne en objet JSON (lu ensuite par CsvCostParser::parseTags, qui borne le
     * nombre et la longueur) ; les cellules vides sont ignorées.
     *
     * @param list<string|null> $cells
     * @param array<int, string> $tagColumns
     */
    public static function tags(array $cells, array $tagColumns): string
    {
        $tags = [];
        foreach ($tagColumns as $position => $key) {
            $value = trim((string) ($cells[$position] ?? ''));
            if ($value !== '' && !isset($tags[$key])) {
                $tags[$key] = $value;
            }
        }

        return $tags === [] ? '' : (string) json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
