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

use GlpiPlugin\Finops\Carbon\FactorSets;

/**
 * Réglages du plugin, enregistrés dans la configuration de GLPI (contexte plugin:finops) et
 * modifiés seulement depuis la page de configuration du plugin (front/config.php).
 */
final class Config
{
    private const CONTEXT = 'plugin:finops';

    public const MIN_UPLOAD_MB = 1;
    public const MAX_UPLOAD_MB = 50;

    /** @var array<string, string> */
    public const DEFAULTS = [
        'default_currency' => 'EUR',
        // Devise de référence (issue #25) : vide, aucune conversion.
        'reference_currency' => '',
        'max_upload_mb'    => '5',
        // Composant « Version du plugin » (charte section 9 bis) : désactivable pour une instance
        // sans accès à Internet.
        'version_check'    => '1',
        // Étiquettes obligatoires des ressources et étiquette du propriétaire (issue #19).
        'mandatory_tags'   => 'owner, cost-center, env',
        'owner_tag'        => 'owner',
        // Règles de rattachement assisté, dans l'ordre (issue #6) ; vide : aucune proposition.
        'match_rules'      => 'instance_id, vm_uuid, serial, name, glpi_id_tag',
        // Budgets (issue #9) : seuils d'alerte proposés à la création d'un budget (en % du montant)
        // et étiquette qui porte le centre de coût d'une ressource.
        'budget_warning'   => '80',
        'budget_critical'  => '100',
        'cost_center_tag'  => 'cost-center',
        // Répartition (issue #7) : règle proposée pour les coûts partagés d'une nouvelle règle de
        // refacturation (AllocationMath::METHODS).
        'allocation_method' => 'proportional',
        // Coûts unitaires (issue #167) : hausse signalée par défaut, en % du mois précédent (0 : aucune).
        'unitcost_increase' => '0',
        // Relevé du temps passé (issue #166) : tarif horaire par défaut dans la devise par défaut (vide :
        // aucun, à ne pas confondre avec 0, gratuit) et catégories de tâches non facturables.
        'support_rate'            => '',
        'support_free_categories' => '',
        // Coûts de ticket écrits à partir des forfaits de temps (issue #156) : désactivés.
        'credit_ticket_costs'     => '0',
        // Coûts des contrats et des licences de GLPI (issue #15) : désactivés, et monnaie des montants
        // saisis dans GLPI, qui n'en porte aucune (vide : devise par défaut).
        'native_contracts' => '0',
        'native_licenses'  => '0',
        'native_currency'  => '',
        // Empreinte carbone (issue #21) : désactivée, et aucun jeu de facteurs, donc aucune estimation.
        'carbon_enabled'    => '0',
        'carbon_factor_set' => '',
        // Commandes imputées aux budgets (issue #140) : désactivées, montants comparés hors taxe (net) ou taxe
        // comprise (gross), et demande d'achat validée exigée avant de valider une commande.
        'purchase_orders'  => '0',
        'purchase_basis'   => PurchaseMath::BASIS_NET,
        'purchase_request' => '0',
        // Estimations avant déploiement (issue #170) : désactivées, et lecture des prix publics d'Azure à part.
        'estimates'        => '0',
        'estimates_azure'  => '0',
        // Ressources sous-utilisées (issue #8) : seuil CPU (%), fenêtre d'observation (jours) et
        // économie estimée d'un redimensionnement (% du coût mensuel).
        'underused_cpu'         => '5',
        'underused_days'        => '14',
        'underused_rightsizing' => '50',
        // Alerte par notification GLPI (issue #262) : désactivée.
        'underused_notify'      => '0',
        // Anomalies de coût (issue #18) : facteur de l'écart habituel, fenêtre de la référence
        // (jours), hausse minimale (montant dans la devise de la série) et notification GLPI.
        'anomaly_factor'     => '3',
        'anomaly_window'     => '28',
        'anomaly_min_amount' => '10',
        'anomaly_notify'     => '0',
        // Export comptable (issue #22) : séparateur de colonnes, séparateur décimal et encodage du
        // fichier (AccountingCsv).
        'csv_separator' => AccountingCsv::DEFAULTS['separator'],
        'csv_decimal'   => AccountingCsv::DEFAULTS['decimal'],
        'csv_encoding'  => AccountingCsv::DEFAULTS['encoding'],
    ];

    /**
     * @return array<string, string>
     */
    public static function load(): array
    {
        $values = \Config::getConfigurationValues(self::CONTEXT, array_keys(self::DEFAULTS));

        return array_intersect_key($values, self::DEFAULTS) + self::DEFAULTS;
    }

    /**
     * Valeurs validées : devise ISO 4217 (trois lettres), taille maximale bornée, vérification des
     * nouvelles versions activée ou non, étiquettes obligatoires et étiquette du propriétaire
     * nettoyées (TagPolicy::parseList ; vide : aucune).
     *
     * @param array<string, mixed> $input
     * @return array<string, string> Valeurs enregistrées.
     */
    public static function save(array $input): array
    {
        $currency = strtoupper(trim((string) ($input['default_currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $currency = self::DEFAULTS['default_currency'];
        }
        $size = max(self::MIN_UPLOAD_MB, min(self::MAX_UPLOAD_MB, (int) ($input['max_upload_mb'] ?? 0)));
        $values = [
            'default_currency' => $currency,
            'max_upload_mb'    => (string) $size,
            'version_check'    => empty($input['version_check']) ? '0' : '1',
        ];
        // Étiquettes (issue #19) : un champ absent du formulaire garde sa valeur.
        $current = self::load();
        // Devise de référence (issue #25) : vidée, plus de conversion ; illisible, elle garde sa valeur.
        $reference = $input['reference_currency'] ?? $current['reference_currency'];
        $values['reference_currency'] = is_string($reference) && trim($reference) === ''
            ? ''
            : (RecommendationMath::currency($reference) ?: $current['reference_currency']);
        $values['mandatory_tags'] = array_key_exists('mandatory_tags', $input)
            ? implode(', ', TagPolicy::parseList((string) $input['mandatory_tags']))
            : $current['mandatory_tags'];
        $values['owner_tag'] = array_key_exists('owner_tag', $input)
            ? (TagPolicy::parseList((string) $input['owner_tag'])[0] ?? '')
            : $current['owner_tag'];
        // Rattachement assisté (issue #6) : règles connues seulement, dans l'ordre saisi.
        $values['match_rules'] = array_key_exists('match_rules', $input)
            ? implode(', ', AssetMatcher::parseRules((string) $input['match_rules']))
            : $current['match_rules'];
        // Budgets (issue #9) : seuils bornés, étiquette du centre de coût nettoyée (vide : par défaut).
        foreach (['budget_warning', 'budget_critical'] as $key) {
            $values[$key] = array_key_exists($key, $input)
                ? (string) BudgetMath::threshold($input[$key], (int) self::DEFAULTS[$key])
                : $current[$key];
        }
        $values['cost_center_tag'] = array_key_exists('cost_center_tag', $input)
            ? (TagPolicy::parseList((string) $input['cost_center_tag'])[0] ?? self::DEFAULTS['cost_center_tag'])
            : $current['cost_center_tag'];
        // Coûts unitaires (issue #167).
        $values['unitcost_increase'] = array_key_exists('unitcost_increase', $input)
            ? (string) max(0, min(10000, (int) $input['unitcost_increase']))
            : $current['unitcost_increase'];
        // Répartition (issue #7) : règle connue seulement.
        $method = (string) ($input['allocation_method'] ?? $current['allocation_method']);
        $values['allocation_method'] = in_array($method, AllocationMath::METHODS, true)
            ? $method
            : self::DEFAULTS['allocation_method'];
        // Ressources sous-utilisées (issue #8) : valeurs bornées par UnderusedMath::settings().
        $underused = UnderusedMath::settings(array_intersect_key($input, array_flip([
            'underused_cpu', 'underused_days', 'underused_rightsizing',
        ])) + $current);
        $values['underused_cpu'] = (string) $underused['cpu_threshold'];
        $values['underused_days'] = (string) $underused['days'];
        $values['underused_rightsizing'] = (string) $underused['rightsizing'];
        $values['underused_notify'] = empty($input['underused_notify'] ?? $current['underused_notify']) ? '0' : '1';
        // Anomalies de coût (issue #18) : valeurs bornées par AnomalyMath::settings() ; la case de
        // notification absente du formulaire garde sa valeur.
        $anomaly = AnomalyMath::settings(array_intersect_key($input, array_flip([
            'anomaly_factor', 'anomaly_window', 'anomaly_min_amount', 'anomaly_notify',
        ])) + $current);
        $values['anomaly_factor'] = (string) $anomaly['factor'];
        $values['anomaly_window'] = (string) $anomaly['window'];
        $values['anomaly_min_amount'] = (string) $anomaly['min_amount'];
        $values['anomaly_notify'] = $anomaly['notify'] ? '1' : '0';
        // Export comptable (issue #22) : valeurs connues seulement (AccountingCsv::settings()).
        $csv = AccountingCsv::settings([
            'separator' => $input['csv_separator'] ?? $current['csv_separator'],
            'decimal'   => $input['csv_decimal'] ?? $current['csv_decimal'],
            'encoding'  => $input['csv_encoding'] ?? $current['csv_encoding'],
        ]);
        $values['csv_separator'] = $csv['separator'];
        $values['csv_decimal'] = $csv['decimal'];
        $values['csv_encoding'] = $csv['encoding'];
        \Config::setConfigurationValues(self::CONTEXT, $values);

        return $values;
    }

    /**
     * Réglages du relevé du temps passé (issue #166), onglet Support : tarif illisible ou vide : aucun ;
     * catégories de tâches existantes seulement.
     *
     * @param array<string, mixed> $input
     * @return array<string, string> Valeurs enregistrées.
     */
    public static function saveSupport(array $input): array
    {
        $rate = SupportMath::rate($input['support_rate'] ?? '');
        $categories = SupportRates::ids($input['support_free_categories'] ?? []);
        $values = [
            'support_rate'            => $rate === null ? '' : (string) $rate,
            'support_free_categories' => implode(',', array_filter(
                $categories,
                static fn (int $id): bool => countElementsInTable('glpi_taskcategories', ['id' => $id]) > 0
            )),
            'credit_ticket_costs'     => empty($input['credit_ticket_costs']) ? '0' : '1',
        ];
        \Config::setConfigurationValues(self::CONTEXT, $values);

        return $values;
    }

    /**
     * Coûts des contrats et des licences de GLPI (issue #15) : types lus et monnaie de leurs montants.
     *
     * @param array<string, mixed> $input
     * @return bool Faux si la monnaie n'est pas un code de trois lettres : rien n'est enregistré.
     */
    public static function saveNative(array $input): bool
    {
        $currency = RecommendationMath::currency($input['native_currency'] ?? '');
        if ($currency === '') {
            return false;
        }
        \Config::setConfigurationValues(self::CONTEXT, [
            'native_contracts' => empty($input['native_contracts']) ? '0' : '1',
            'native_licenses'  => empty($input['native_licenses']) ? '0' : '1',
            'native_currency'  => $currency,
        ]);

        return true;
    }

    /**
     * Empreinte carbone (issue #21), onglet Général : activation et jeu de facteurs des estimations.
     *
     * @param array<string, mixed> $input
     * @return bool Faux si le jeu est inconnu : rien n'est enregistré.
     */
    public static function saveCarbon(array $input): bool
    {
        $set = is_string($input['carbon_factor_set'] ?? null) ? $input['carbon_factor_set'] : '';
        if ($set !== '' && !isset(FactorSets::all()[$set])) {
            return false;
        }
        \Config::setConfigurationValues(self::CONTEXT, [
            'carbon_enabled' => empty($input['carbon_enabled']) ? '0' : '1', 'carbon_factor_set' => $set,
        ]);

        return true;
    }

    /**
     * Commandes imputées aux budgets (issue #140).
     *
     * @param array<string, mixed> $input
     */
    public static function savePurchases(array $input): void
    {
        $gross = ($input['purchase_basis'] ?? '') === PurchaseMath::BASIS_GROSS;
        \Config::setConfigurationValues(self::CONTEXT, [
            'purchase_orders'  => empty($input['purchase_orders']) ? '0' : '1',
            'purchase_basis'   => $gross ? PurchaseMath::BASIS_GROSS : PurchaseMath::BASIS_NET,
            'purchase_request' => empty($input['purchase_request']) ? '0' : '1',
        ]);
    }

    /**
     * Estimations avant déploiement (issue #170), onglet Commandes et estimations.
     *
     * @param array<string, mixed> $input
     */
    public static function saveEstimates(array $input): void
    {
        \Config::setConfigurationValues(self::CONTEXT, [
            'estimates'       => empty($input['estimates']) ? '0' : '1',
            'estimates_azure' => empty($input['estimates_azure']) ? '0' : '1',
        ]);
    }

    public static function nativeCurrency(): string
    {
        $values = self::load();

        return $values['native_currency'] !== '' ? $values['native_currency'] : $values['default_currency'];
    }

    public static function defaultCurrency(): string
    {
        return self::load()['default_currency'];
    }

    /**
     * Format du fichier de l'export comptable (issue #22).
     *
     * @return array{separator: string, decimal: string, encoding: string}
     */
    public static function csvSettings(): array
    {
        $values = self::load();

        return AccountingCsv::settings([
            'separator' => $values['csv_separator'],
            'decimal'   => $values['csv_decimal'],
            'encoding'  => $values['csv_encoding'],
        ]);
    }

    public static function maxUploadBytes(): int
    {
        $size = max(self::MIN_UPLOAD_MB, min(self::MAX_UPLOAD_MB, (int) self::load()['max_upload_mb']));

        return $size * 1024 * 1024;
    }

    public static function uninstall(): void
    {
        \Config::deleteConfigurationValues(self::CONTEXT, array_keys(self::DEFAULTS));
    }
}
