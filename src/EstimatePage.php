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

use CommonDBTM;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Pricing\AzureRetailPrices;
use Project;

/**
 * Onglet « Estimation FinOps » et son export (issue #170). Droits vérifiés par l'appelant (Estimate::item()).
 *
 * @phpstan-import-type Line from EstimateStore
 * @phpstan-type Total array{total: float, uncounted: list<array{currency: string, amount: float}>}
 */
final class EstimatePage
{
    public static function show(CommonDBTM $item): void
    {
        $canEdit = Estimate::canEdit($item);
        $estimate = EstimateStore::find($item);
        $lines = EstimateStore::lines((int) ($estimate['id'] ?? 0));
        $summary = self::summary($lines);
        $budget = self::budget($estimate, $lines);
        $azure = $canEdit && Estimate::azureEnabled();
        TemplateRenderer::getInstance()->display('@finops/estimate_tab.html.twig', [
            'target'      => ['itemtype' => $item::getType(), 'items_id' => (int) $item->getID()],
            'lines'       => array_map(
                static fn (array $line): array => ['monthly' => EstimateMath::monthly($line)] + $line,
                $lines
            ),
            'summary'     => $summary,
            'project'     => $item instanceof Project ? EstimateProject::of($item) : null,
            'is_project'  => $item instanceof Project,
            'unpriced'    => (int) ($estimate['unpriced'] ?? 0),
            'author'      => $estimate === null ? '' : getUserName((int) $estimate['users_id']),
            'date'        => (string) ($estimate['date_mod'] ?? ''),
            'budget'      => $budget,
            'choices'     => $canEdit ? self::choices($item, $budget) : [],
            'actual'      => $lines === [] ? null : EstimateActual::of($item, $summary['currency']),
            'sources'     => self::sources(),
            'can_edit'    => $canEdit,
            'form_url'    => Menu::url('estimate.form'),
            'export_url'  => Menu::url('estimate.export', [
                'itemtype' => $item::getType(), 'items_id' => (int) $item->getID(),
            ]),
            'hours'       => EstimateMath::HOURS,
            'max_hours'   => EstimateMath::MAX_HOURS,
            'max_months'  => EstimateMath::MAX_MONTHS,
            'grids'       => $canEdit ? EstimateStore::grids() : [],
            'azure'       => $azure,
            'azure_host'  => (string) parse_url(AzureRetailPrices::ENDPOINT, PHP_URL_HOST),
            'search'      => $azure ? EstimateStore::lastSearch($item) : null,
        ]);
    }

    /**
     * Provenance d'un prix : libellé et icône.
     *
     * @return array<string, array{label: string, icon: string}>
     */
    public static function sources(): array
    {
        return [
            EstimateStore::SOURCE_MANUAL    => ['label' => __('Entered by hand', 'finops'), 'icon' => 'ti-pencil'],
            EstimateStore::SOURCE_INFRACOST => ['label' => __('Infracost file', 'finops'), 'icon' => 'ti-file-code'],
            EstimateStore::SOURCE_AZURE     => [
                'label' => __('Azure public price', 'finops'), 'icon' => 'ti-brand-azure',
            ],
            EstimateStore::SOURCE_GRID      => [
                'label' => __('Your on-premises price list', 'finops'), 'icon' => 'ti-server-2',
            ],
        ];
    }

    /**
     * Totaux du premier mois et des douze premiers mois, convertis avec les taux du mois en cours.
     *
     * @param list<Line> $lines
     * @param string|null $currency Devise des totaux ; choisie d'après les lignes par défaut.
     * @return array{currency: string, month: Total, year: Total, unknown: int, partial: int}
     */
    public static function summary(array $lines, ?string $currency = null): array
    {
        $currency ??= EstimateMath::currency($lines, ExchangeRate::reference(), Config::defaultCurrency());

        return [
            'currency' => $currency,
            'month'    => self::total($lines, 1, $currency),
            'year'     => self::total($lines, EstimateMath::YEAR, $currency),
            'unknown'  => EstimateMath::unknown($lines),
            'partial'  => count(array_filter($lines, static fn (array $line): bool => $line['is_partial'])),
        ];
    }

    /**
     * @param list<Line> $lines
     * @return Total
     */
    private static function total(array $lines, int $period, string $currency): array
    {
        $month = date('Y-m');

        return PurchaseBudget::converted(array_map(
            static fn (float $amount): array => [$month => $amount],
            EstimateMath::totals($lines, $period)
        ), $currency);
    }

    /**
     * Budget visé, et ce qui resterait disponible sur sa période : un mois, un trimestre ou un an pour un budget
     * FinOps, les douze premiers mois pour un budget de GLPI. Rien n'est écrit dans le budget.
     *
     * @param array<string, mixed>|null $estimate
     * @param list<Line> $lines
     * @return array<string, mixed>|null
     */
    private static function budget(?array $estimate, array $lines): ?array
    {
        $budget = $estimate === null ? null : PurchaseBudget::ofOrder($estimate);
        $figures = $budget['figures'] ?? null;
        if ($budget === null || $figures === null) {
            return $budget;
        }
        $period = EstimateMath::YEAR;
        $finops = new CostBudget();
        $id = (int) $estimate['budgets_id'] === 0 ? (int) $estimate['plugin_finops_costbudgets_id'] : 0;
        if ($id > 0 && $finops->getFromDB($id)) {
            $period = match ((string) $finops->fields['period']) {
                BudgetMath::PERIOD_MONTH   => 1,
                BudgetMath::PERIOD_QUARTER => 3,
                default                    => EstimateMath::YEAR,
            };
        }
        $planned = self::total($lines, $period, (string) $figures['currency']);

        return $budget + [
            'months'  => $period,
            'planned' => $planned,
            'left'    => round($figures['available'] - $planned['total'], 2),
        ];
    }

    /**
     * @param array<string, mixed>|null $budget
     * @return array<string, string|array<string, string>>
     */
    private static function choices(CommonDBTM $item, ?array $budget): array
    {
        $choices = PurchaseBudget::choices((int) $item->fields['entities_id']);
        foreach ($choices as $group) {
            if ($budget === null || (is_array($group) && isset($group[$budget['key']]))) {
                return $choices;
            }
        }

        // Budget déjà choisi, que cette personne ne peut pas lire : il reste dans la liste, sans son nom.
        return $choices + [$budget['key'] => $budget['name']];
    }

    /** Export CSV des lignes, au format de l'export comptable (cellules texte neutralisées). */
    public static function csv(CommonDBTM $item): string
    {
        $lines = EstimateStore::lines((int) (EstimateStore::find($item)['id'] ?? 0));
        $settings = Config::csvSettings();
        $number = static fn (float $value, int $decimals): string => str_replace(
            '.',
            AccountingCsv::DECIMALS[$settings['decimal']],
            ConversionMath::format(number_format($value, $decimals, '.', ''))
        );
        $sources = self::sources();

        return AccountingCsv::build([
            __('Type', 'finops'), __('Resource', 'finops'), __('Details', 'finops'), __('Quantity', 'finops'),
            __('Unit price', 'finops'), __('Price per', 'finops'), __('Hours per month', 'finops'),
            __('Duration (months)', 'finops'), __('Estimated cost per month', 'finops'),
            __('Estimated cost over 12 months', 'finops'), __('Currency', 'finops'),
            __('Origin of the price', 'finops'), __('Date of the price', 'finops'), __('Incomplete price', 'finops'),
        ], array_map(static function (array $line) use ($number, $sources): array {
            $hourly = $line['price_unit'] === EstimateMath::UNIT_HOUR;

            return [
                __('Estimate only', 'finops'), $line['name'], $line['detail'], $number($line['quantity'], 4),
                $line['unit_price'] === null ? '' : $number($line['unit_price'], 8),
                $hourly ? __('Hour', 'finops') : __('Month', 'finops'),
                $hourly ? $number($line['hours'], 2) : '', $line['months'],
                EstimateMath::monthly($line) ?? __('Unknown price', 'finops'),
                EstimateMath::over($line, EstimateMath::YEAR) ?? __('Unknown price', 'finops'),
                $line['currency'], $sources[$line['source']]['label'] ?? $line['source'], $line['price_date'],
                $line['is_partial'] ? __('Yes') : __('No'),
            ];
        }, $lines), $settings);
    }
}
