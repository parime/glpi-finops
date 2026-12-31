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

use Budget;
use CommonDBTM;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\EstimateTables;
use GlpiPlugin\Finops\Pricing\AzureRetailPrices;
use GlpiPlugin\Finops\Pricing\InfracostFile;
use GlpiPlugin\Finops\Pricing\PriceException;
use GlpiPlugin\Finops\Virtual\PriceGrid;
use Session;

/**
 * Estimation d'un ticket, d'un changement ou d'un projet (issue #170) : lignes, budget visé, prix publics déjà lus.
 * L'appelant a vérifié les droits (Estimate::item()). Rien n'est écrit dans l'élément, les coûts ou les budgets.
 *
 * @phpstan-import-type Offer from AzureRetailPrices
 * @phpstan-type Line array{id: int, source: string, name: string, detail: string, quantity: float,
 *     price_unit: string, unit_price: float|null, currency: string, hours: float, months: int, is_partial: bool,
 *     price_date: string}
 */
final class EstimateStore
{
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_INFRACOST = 'infracost';
    public const SOURCE_AZURE = 'azure';
    public const SOURCE_GRID = 'grid';

    public const MAX_LINES = 1500;
    public const MAX_QUANTITY = 1000000;
    /** Un prix public déjà lu sert pendant un jour ; il est effacé après un mois. */
    public const PRICE_HOURS = 24;
    private const KEEP_DAYS = 30;
    private const SESSION_KEY = 'plugin_finops_estimate';

    /**
     * @return array<string, mixed>|null
     */
    public static function find(CommonDBTM $item): ?array
    {
        global $DB;

        $row = $DB->request(['FROM' => EstimateTables::ESTIMATES, 'WHERE' => self::target($item)])->current();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array{itemtype: string, items_id: int}
     */
    private static function target(CommonDBTM $item): array
    {
        return ['itemtype' => $item::getType(), 'items_id' => (int) $item->getID()];
    }

    /**
     * Estimations de plusieurs éléments d'un même type, avec leurs lignes. L'appelant a vérifié qu'ils sont lisibles.
     *
     * @param list<int> $ids
     * @return array<int, array{unpriced: int, lines: list<Line>}> Par identifiant de l'élément.
     */
    public static function ofItems(string $itemtype, array $ids): array
    {
        global $DB;

        $estimates = $ids === [] ? [] : iterator_to_array($DB->request([
            'SELECT' => ['id', 'items_id', 'unpriced'],
            'FROM'   => EstimateTables::ESTIMATES,
            'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $ids],
        ]), false);
        $lines = [];
        $rows = $estimates === [] ? [] : $DB->request([
            'FROM'  => EstimateTables::LINES,
            'WHERE' => [EstimateTables::FOREIGN_KEY => array_column($estimates, 'id')],
            'ORDER' => 'id',
        ]);
        foreach ($rows as $row) {
            $lines[(int) $row[EstimateTables::FOREIGN_KEY]][] = self::present($row);
        }
        $found = [];
        foreach ($estimates as $row) {
            $found[(int) $row['items_id']] = [
                'unpriced' => (int) $row['unpriced'], 'lines' => $lines[(int) $row['id']] ?? [],
            ];
        }

        return $found;
    }

    /**
     * @return list<Line>
     */
    public static function lines(int $estimate): array
    {
        global $DB;

        $rows = $estimate <= 0 ? [] : iterator_to_array($DB->request([
            'FROM'  => EstimateTables::LINES,
            'WHERE' => [EstimateTables::FOREIGN_KEY => $estimate],
            'ORDER' => 'id',
        ]), false);

        return array_map(self::present(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return Line
     */
    private static function present(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'source'     => (string) $row['source'],
            'name'       => (string) $row['name'],
            'detail'     => (string) $row['detail'],
            'quantity'   => (float) $row['quantity'],
            'price_unit' => (string) $row['price_unit'],
            'unit_price' => $row['unit_price'] === null ? null : (float) $row['unit_price'],
            'currency'   => (string) $row['currency'],
            'hours'      => (float) $row['hours'],
            'months'     => (int) $row['months'],
            'is_partial' => (int) $row['is_partial'] === 1,
            'price_date' => (string) $row['price_date'],
        ];
    }

    /**
     * Enregistre l'estimation (créée à la première écriture) et rend son identifiant.
     *
     * @param array<string, int> $values
     */
    private static function touch(CommonDBTM $item, array $values = []): int
    {
        global $DB;

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $values += ['users_id' => (int) Session::getLoginUserID(), 'date_mod' => $now];
        $current = self::find($item);
        if ($current !== null) {
            $DB->update(EstimateTables::ESTIMATES, $values, ['id' => (int) $current['id']]);

            return (int) $current['id'];
        }
        $DB->insert(EstimateTables::ESTIMATES, $values + self::target($item) + ['date_creation' => $now]);

        return (int) $DB->insertId();
    }

    /**
     * Ajoute une ligne saisie, ou modifie la ligne $id.
     *
     * @param array<string, mixed> $input
     * @throws EstimateException
     */
    public static function saveLine(CommonDBTM $item, array $input, int $id = 0): void
    {
        global $DB;

        $name = self::text($input['name'] ?? '');
        if ($name === '') {
            throw new EstimateException(__('Say which resource this line is about.', 'finops'));
        }
        $values = ['name' => $name] + self::usage($input);
        if ($id <= 0) {
            self::add($item, $values + self::price($input) + ['source' => self::SOURCE_MANUAL]);

            return;
        }
        $line = self::line($item, $id);
        // Prix inchangé : la ligne garde sa provenance et sa date ; saisi de nouveau, il devient un prix saisi.
        if (!self::samePrice($line, $input)) {
            $values += self::price($input) + [
                'source' => self::SOURCE_MANUAL, 'price_date' => null, 'is_partial' => 0,
            ];
        }
        $DB->update(EstimateTables::LINES, $values, ['id' => $id]);
        self::touch($item);
    }

    /**
     * Prix, unité et devise envoyés sont-ils ceux de la ligne ? Un prix inconnu laissé vide reste inconnu.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed> $input
     */
    private static function samePrice(array $line, array $input): bool
    {
        $price = self::number($input['unit_price'] ?? '');
        if ($line['unit_price'] === null) {
            return self::text($input['unit_price'] ?? '') === '';
        }

        return $price !== null && abs($price - (float) $line['unit_price']) < 0.000001
            && ($input['price_unit'] ?? '') === $line['price_unit']
            && RecommendationMath::currency($input['currency'] ?? '') === $line['currency'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{quantity: string, hours: string, months: int}
     */
    private static function usage(array $input): array
    {
        $quantity = self::number(($input['quantity'] ?? '') === '' ? '1' : $input['quantity']);
        $hours = self::number(($input['hours'] ?? '') === '' ? (string) EstimateMath::HOURS : $input['hours']);
        $months = self::number(($input['months'] ?? '') === '' ? (string) EstimateMath::YEAR : $input['months']);
        if ($quantity === null || $quantity <= 0 || $quantity > self::MAX_QUANTITY) {
            throw new EstimateException(__('Give a quantity above zero.', 'finops'));
        }
        if ($hours === null || $hours <= 0 || $hours > EstimateMath::MAX_HOURS) {
            throw new EstimateException(sprintf(
                __('Give the hours of use per month, from 1 to %d.', 'finops'),
                EstimateMath::MAX_HOURS
            ));
        }
        if ($months === null || $months < 1 || $months > EstimateMath::MAX_MONTHS || floor($months) !== $months) {
            throw new EstimateException(sprintf(
                __('Give the duration as a whole number of months, from 1 to %d.', 'finops'),
                EstimateMath::MAX_MONTHS
            ));
        }

        return ['quantity' => self::decimal($quantity, 4), 'hours' => self::decimal($hours, 2),
            'months' => (int) $months];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{unit_price: string, price_unit: string, currency: string}
     */
    private static function price(array $input): array
    {
        $price = self::number($input['unit_price'] ?? '');
        $currency = RecommendationMath::currency($input['currency'] ?? '');
        if ($price === null || $price < 0 || $price > PriceGrid::MAX_PRICE) {
            throw new EstimateException(__('Give a price of zero or more.', 'finops'));
        }
        if ($currency === '') {
            throw new EstimateException(__('Give the currency as a three-letter code (EUR, USD...).', 'finops'));
        }

        return [
            'unit_price' => self::decimal($price, 8),
            'price_unit' => ($input['price_unit'] ?? '') === EstimateMath::UNIT_HOUR
                ? EstimateMath::UNIT_HOUR : EstimateMath::UNIT_MONTH,
            'currency'   => $currency,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @throws EstimateException
     */
    private static function add(CommonDBTM $item, array $values): void
    {
        global $DB;

        $estimate = self::touch($item);
        self::requireRoom($estimate, 1);
        $DB->insert(EstimateTables::LINES, $values + [EstimateTables::FOREIGN_KEY => $estimate]);
    }

    private static function requireRoom(int $estimate, int $added, string $replaced = ''): void
    {
        $where = [EstimateTables::FOREIGN_KEY => $estimate]
            + ($replaced === '' ? [] : ['NOT' => ['source' => $replaced]]);
        if (countElementsInTable(EstimateTables::LINES, $where) + $added > self::MAX_LINES) {
            throw new EstimateException(sprintf(
                __('An estimate holds %d lines at most.', 'finops'),
                self::MAX_LINES
            ));
        }
    }

    /**
     * Ligne de cette estimation, jamais celle d'une autre.
     *
     * @return array<string, mixed>
     * @throws EstimateException
     */
    private static function line(CommonDBTM $item, int $id): array
    {
        global $DB;

        $row = $DB->request(['FROM' => EstimateTables::LINES, 'WHERE' => [
            'id' => $id, EstimateTables::FOREIGN_KEY => (int) (self::find($item)['id'] ?? 0),
        ]])->current();
        if (!is_array($row)) {
            throw new EstimateException(__('This line no longer exists.', 'finops'));
        }

        return $row;
    }

    /** @throws EstimateException */
    public static function deleteLine(CommonDBTM $item, int $id): void
    {
        global $DB;

        self::line($item, $id);
        $DB->delete(EstimateTables::LINES, ['id' => $id]);
        self::touch($item);
    }

    /** Efface l'estimation et ses lignes. Aussi appelé quand l'élément est supprimé pour de bon. */
    public static function forget(CommonDBTM $item): void
    {
        global $DB;

        $estimate = self::find($item);
        if ($estimate !== null) {
            $DB->delete(EstimateTables::LINES, [EstimateTables::FOREIGN_KEY => (int) $estimate['id']]);
            $DB->delete(EstimateTables::ESTIMATES, ['id' => (int) $estimate['id']]);
        }
    }

    /**
     * Budget visé, « core_12 » (GLPI) ou « finops_5 » ; vide : aucun. Il doit être lisible et valoir pour l'entité du
     * ticket, du changement ou du projet. Le budget n'est pas modifié.
     *
     * @throws EstimateException
     */
    public static function setBudget(CommonDBTM $item, string $key): void
    {
        $values = ['budgets_id' => 0, 'plugin_finops_costbudgets_id' => 0];
        if ($key !== '' && $key !== '0') {
            $core = str_starts_with($key, PurchaseBudget::KEY_CORE);
            $budget = $core ? new Budget() : new CostBudget();
            $id = (int) preg_replace('/^\D+/', '', $key);
            if (
                $id <= 0 || !$budget->can($id, READ)
                || !PurchaseBudget::covers($budget->fields, (int) $item->fields['entities_id'])
            ) {
                throw new EstimateException(
                    __('Choose a budget that you can read and that applies to this entity.', 'finops')
                );
            }
            $values[$core ? 'budgets_id' : 'plugin_finops_costbudgets_id'] = $id;
        }
        self::touch($item, $values);
    }

    /** Budget de GLPI ou de FinOps supprimé : les estimations restent, sans budget. */
    public static function forgetBudget(CommonDBTM $budget): void
    {
        global $DB;

        $field = $budget instanceof CostBudget ? 'plugin_finops_costbudgets_id' : 'budgets_id';
        $DB->update(EstimateTables::ESTIMATES, [$field => 0], [$field => (int) $budget->getID()]);
    }

    /**
     * Lignes d'un fichier d'Infracost ; elles remplacent celles d'un import précédent, les autres restent.
     *
     * @return array{lines: int, free: int, unsupported: int}
     * @throws EstimateException
     */
    public static function importInfracost(CommonDBTM $item, string $content, string $mode): array
    {
        global $DB;

        $mode = $mode === InfracostFile::MODE_CHANGE ? $mode : InfracostFile::MODE_ALL;
        [$content, $error] = CsvCostParser::checkText($content);
        $file = $error === null ? InfracostFile::parse($content, $mode) : null;
        if ($file === null || $file['error'] !== '') {
            throw new EstimateException(InfracostFile::errorLabel($file['error'] ?? InfracostFile::E_JSON));
        }
        if ($file['rows'] === []) {
            throw new EstimateException(__('No resource with a cost in this file: nothing was changed.', 'finops'));
        }
        $DB->beginTransaction();
        try {
            $estimate = self::touch($item, ['unpriced' => $file['unsupported']]);
            self::requireRoom($estimate, count($file['rows']), self::SOURCE_INFRACOST);
            $DB->delete(EstimateTables::LINES, [
                EstimateTables::FOREIGN_KEY => $estimate, 'source' => self::SOURCE_INFRACOST,
            ]);
            foreach ($file['rows'] as $row) {
                $DB->insert(EstimateTables::LINES, [
                    EstimateTables::FOREIGN_KEY => $estimate,
                    'source'     => self::SOURCE_INFRACOST,
                    'name'       => $row['name'],
                    'detail'     => $row['detail'],
                    'quantity'   => 1,
                    'price_unit' => EstimateMath::UNIT_MONTH,
                    'unit_price' => $row['price'] === null ? null : self::decimal($row['price'], 8),
                    'currency'   => $file['currency'],
                    'is_partial' => $row['partial'] ? 1 : 0,
                    'price_date' => $file['date'] === '' ? null : $file['date'],
                ]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return ['lines' => count($file['rows']), 'free' => $file['free'], 'unsupported' => $file['unsupported']];
    }

    /**
     * Plateformes de virtualisation sur site qui ont une grille de prix, dans les entités de la session.
     *
     * @return array<int, string>
     */
    public static function grids(): array
    {
        $grids = [];
        foreach (VirtPlatform::listing() as $row) {
            if (array_filter(PriceGrid::FIELDS, static fn (string $field): bool => $row[$field] !== null) !== []) {
                $grids[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $grids;
    }

    /**
     * Machine virtuelle sur site chiffrée avec la grille de prix générale d'une plateforme (issue #10).
     *
     * @param array<string, mixed> $input
     * @throws EstimateException
     */
    public static function addFromGrid(CommonDBTM $item, array $input): void
    {
        $id = (int) ($input['platform'] ?? 0);
        $platform = new VirtPlatform();
        if (!isset(self::grids()[$id]) || !$platform->getFromDB($id)) {
            throw new EstimateException(__('Choose a platform that has a price list.', 'finops'));
        }
        $size = [];
        foreach (['vcpu', 'ram', 'disk'] as $key) {
            $value = self::number(($input[$key] ?? '') === '' ? '0' : $input[$key]);
            if ($value === null || $value < 0 || $value > self::MAX_QUANTITY) {
                throw new EstimateException(__('Give the vCPU, memory and disk as numbers.', 'finops'));
            }
            $size[$key] = $value;
        }
        if (array_sum($size) <= 0.0) {
            throw new EstimateException(__('Give the vCPU, memory and disk as numbers.', 'finops'));
        }
        $price = PriceGrid::fromRow($platform->fields)->monthlyCost([
            'power' => 'on', 'vcpu' => (int) $size['vcpu'], 'memory_mb' => (int) round($size['ram'] * 1024),
            'disk_mb' => (int) round($size['disk'] * 1024),
        ]);
        if ($price === null) {
            throw new EstimateException(
                __('The price list of this platform lacks a price for this size: nothing was added.', 'finops')
            );
        }
        $name = self::text($input['name'] ?? '');
        self::add($item, [
            'source'     => self::SOURCE_GRID,
            'name'       => $name !== '' ? $name : (string) $platform->fields['name'],
            'detail'     => mb_substr(sprintf(
                __('%1$s: %2$d vCPU, %3$s GB of memory, %4$s GB of disk', 'finops'),
                $platform->fields['name'],
                (int) $size['vcpu'],
                (string) $size['ram'],
                (string) $size['disk']
            ), 0, 255),
            'price_unit' => EstimateMath::UNIT_MONTH,
            'unit_price' => self::decimal($price, 8),
            'currency'   => (string) $platform->fields['currency'],
            'price_date' => date('Y-m-d'),
        ] + self::usage(array_diff_key($input, ['hours' => true])));
    }

    /**
     * Lit les prix publics d'Azure, sur un clic. Seuls la région, la taille et la devise partent chez Microsoft. Une
     * réponse de moins d'un jour est reprise sans nouvel appel.
     *
     * @param array<string, mixed> $input
     * @return int Nombre de prix trouvés.
     * @throws PriceException
     */
    public static function searchAzure(CommonDBTM $item, array $input, ?AzureTransport $transport = null): int
    {
        global $DB;

        $query = AzureRetailPrices::query($input['region'] ?? '', $input['sku'] ?? '', $input['currency'] ?? '');
        $known = self::known($query);
        if ($known === null || !$known['fresh']) {
            $offers = (new AzureRetailPrices(
                $transport ?? new GuzzleAzureTransport(maxSeconds: AzureRetailPrices::TIMEOUT)
            ))->read($query);
            $limit = date('Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_TIMESTAMP);
            $DB->delete(EstimateTables::PRICES, ['date_creation' => ['<', $limit]]);
            $DB->updateOrInsert(EstimateTables::PRICES, [
                'offers'        => json_encode($offers, JSON_THROW_ON_ERROR),
                'date_creation' => date('Y-m-d H:i:s'),
            ], ['query_hash' => self::hash($query)]);
            $known = ['offers' => $offers];
        }
        $_SESSION[self::SESSION_KEY][implode('_', self::target($item))] = $query;

        return count($known['offers']);
    }

    /**
     * Dernière recherche de cette personne sur cet élément, avec ses prix datés.
     *
     * @return array{query: array{region: string, sku: string, currency: string}, date: string, offers: list<Offer>,
     *     fresh: bool}|null
     */
    public static function lastSearch(CommonDBTM $item): ?array
    {
        $query = $_SESSION[self::SESSION_KEY][implode('_', self::target($item))] ?? null;
        $known = is_array($query) ? self::known($query) : null;

        return $known === null ? null : ['query' => $query] + $known;
    }

    /**
     * @param array{region: string, sku: string, currency: string} $query
     * @return array{date: string, offers: list<Offer>, fresh: bool}|null
     */
    private static function known(array $query): ?array
    {
        global $DB;

        $row = $DB->request([
            'FROM' => EstimateTables::PRICES, 'WHERE' => ['query_hash' => self::hash($query)],
        ])->current();
        $offers = is_array($row) ? json_decode((string) $row['offers'], true) : null;

        return !is_array($offers) ? null : [
            'date'   => (string) $row['date_creation'],
            'offers' => array_values($offers),
            'fresh'  => strtotime((string) $row['date_creation']) > time() - self::PRICE_HOURS * HOUR_TIMESTAMP,
        ];
    }

    /**
     * @param array{region: string, sku: string, currency: string} $query
     */
    private static function hash(array $query): string
    {
        return hash('sha256', $query['region'] . '|' . $query['sku'] . '|' . $query['currency']);
    }

    /**
     * Ajoute un prix trouvé. Le prix vient de la réponse gardée par le serveur, jamais du formulaire.
     *
     * @param array<string, mixed> $input
     * @throws EstimateException
     */
    public static function addFromAzure(CommonDBTM $item, array $input): void
    {
        $search = self::lastSearch($item);
        $offers = array_column($search['offers'] ?? [], null, 'key');
        $offer = is_string($input['offer'] ?? null) ? $offers[$input['offer']] ?? null : null;
        if ($search === null || $offer === null) {
            throw new EstimateException(__('This price is no longer known: look it up again.', 'finops'));
        }
        if ($offer['price_unit'] === '' || $offer['tiered']) {
            throw new EstimateException(
                __('This price cannot be used as it is: enter the monthly price by hand.', 'finops')
            );
        }
        self::add($item, [
            'source'     => self::SOURCE_AZURE,
            'name'       => mb_substr($offer['product'] . ' - ' . $offer['meter'], 0, 255),
            'detail'     => mb_substr($search['query']['sku'] . ', ' . $search['query']['region']
                . ' (' . $offer['unit'] . ')', 0, 255),
            'price_unit' => $offer['price_unit'],
            'unit_price' => self::decimal((float) $offer['price'], 8),
            'currency'   => $offer['currency'],
            'price_date' => substr($search['date'], 0, 10),
        ] + self::usage($input));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? CsvCostParser::clean((string) $value) : '';
    }

    private static function number(mixed $value): ?float
    {
        $number = is_scalar($value) ? CsvCostParser::parseAmount(trim((string) $value)) : null;

        return $number === null ? null : (float) $number;
    }

    private static function decimal(float $value, int $decimals): string
    {
        return number_format($value, $decimals, '.', '');
    }
}
