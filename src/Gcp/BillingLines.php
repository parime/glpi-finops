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

use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\FocusFormat;

/**
 * Résultat de BillingQuery (API ou fichier CSV) ramené aux lignes de coût communes.
 *
 * - mois de la ligne : celui de la facture (invoice.month), qui peut différer du jour d'usage. Une
 *   correction tardive arrive ainsi dans le mois où Google la facture, sans toucher un mois déjà clos ;
 * - compte : le projet, sinon le compte de facturation (support, taxes sans projet) ;
 * - ressource : resource.global_name (unique), sinon resource.name, sinon le projet ;
 * - étiquettes : celles de Google (labels), plus « gcp:* » pour les crédits, taxes, ajustements et
 *   arrondis. Une clé de Google n'a pas de « : », aucune confusion possible ;
 * - clé : tout ce qui identifie la ligne, sans le montant. Relire un mois corrige donc les montants
 *   révisés au lieu d'ajouter des lignes, et le fichier et l'API reconnaissent les mêmes lignes.
 */
final class BillingLines
{
    public const PROVIDER = 'gcp';
    /** Source des imports, la même par fichier et par API. */
    public const KIND_STANDARD = 'gcp-standard';
    public const KIND_DETAILED = 'gcp-detailed';

    /** Colonnes que porte tout résultat de la requête. */
    public const COLUMNS = [
        'usage_date', 'invoice_month', 'billing_account_id', 'project_id', 'project_name', 'service_id',
        'service_description', 'region', 'cost_type', 'adjustment_type', 'credit_type', 'currency', 'labels',
        'amount',
    ];
    public const RESOURCE_COLUMNS = ['resource_name', 'resource_global_name'];
    private const REGULAR = 'regular';

    /** Parties de la clé de la source, dans l'ordre. */
    private const IDENTITY = [
        'billing_account_id', 'invoice_month', 'usage_date', 'project_id', 'service_id', 'region', 'cost_type',
        'adjustment_type', 'credit_type', 'currency', 'resource_name', 'resource_global_name',
    ];

    /** @var array<string, array<string, string>> Clé de la source => ligne de coût. */
    private array $lines = [];

    /** @var array<string, float> Clé de la source => montant. */
    private array $amounts = [];

    /** @var list<array{line: int, code: string}> */
    private array $errors = [];
    private int $rejected = 0;

    /**
     * @param array<string, string> $row Colonnes de la requête.
     * @param int $line Numéro de ligne, pour les rejets.
     */
    public function add(array $row, int $line): void
    {
        $row = array_map(trim(...), $row);
        $error = self::error($row);
        if ($error !== null) {
            $this->rejected++;
            if (count($this->errors) < CsvCostParser::MAX_ERRORS_KEPT) {
                $this->errors[] = ['line' => $line, 'code' => $error];
            }
            return;
        }
        $labels = self::labels($row['labels'] ?? '');
        $identity = array_map(static fn (string $name): string => $row[$name] ?? '', self::IDENTITY);
        $key = hash('sha256', (string) json_encode([self::PROVIDER, $identity, $labels]));
        $amount = (float) FocusFormat::amount($row['amount']);
        $this->amounts[$key] = ($this->amounts[$key] ?? 0.0) + $amount;
        $this->lines[$key] ??= self::line($row, $labels, $key, $line);
    }

    /**
     * Code de rejet d'une ligne illisible, ou null.
     *
     * @param array<string, string> $row
     */
    private static function error(array $row): ?string
    {
        return match (true) {
            CsvCostParser::parseDate($row['usage_date'] ?? '') === null,
            preg_match('/^20\d{2}(0[1-9]|1[0-2])$/D', $row['invoice_month'] ?? '') !== 1 => CsvCostParser::E_DATE,
            preg_match('/^[A-Z]{3}$/D', $row['currency'] ?? '') !== 1 => CsvCostParser::E_CURRENCY,
            CsvCostParser::parseAmount(FocusFormat::amount($row['amount'] ?? '')) === null => CsvCostParser::E_COST,
            default => null,
        };
    }

    /**
     * @return array{rows: list<array<string, string>>, rejected: int, errors: list<array{line: int, code: string}>}
     */
    public function result(): array
    {
        $rows = [];
        foreach ($this->lines as $key => $line) {
            $rows[] = ['cost' => number_format($this->amounts[$key], 6, '.', '')] + $line;
        }

        return ['rows' => $rows, 'rejected' => $this->rejected, 'errors' => $this->errors];
    }

    /**
     * @param array<string, string> $row
     * @param array<string, string> $labels
     * @return array<string, string> Ligne de coût, sans son montant.
     */
    private static function line(array $row, array $labels, string $key, int $line): array
    {
        $project = $row['project_id'] ?? '';
        $global = $row['resource_global_name'] ?? '';
        $name = $row['resource_name'] ?? '';
        $service = $row['service_description'] ?? '';

        return [
            'usage_date'  => (string) CsvCostParser::parseDate($row['usage_date']),
            'usage_month' => substr($row['invoice_month'], 0, 4) . '-' . substr($row['invoice_month'], 4),
            'provider'    => self::PROVIDER,
            'account'     => CsvCostParser::clean($project !== '' ? $project : $row['billing_account_id']),
            'service'     => CsvCostParser::clean($service !== '' ? $service : $row['service_id']),
            'resource'    => CsvCostParser::clean($global ?: $name ?: $project),
            'region'      => CsvCostParser::clean($row['region'] ?? ''),
            'currency'    => $row['currency'],
            'tags'        => CsvCostParser::parseTags((string) json_encode(self::tags($row, $name) + $labels)),
            'source_key'  => $key,
            'line'        => (string) $line,
        ];
    }

    /**
     * @param array<string, string> $row
     * @return array<string, string>
     */
    private static function tags(array $row, string $resource): array
    {
        $type = strtolower($row['cost_type'] ?? '');
        $parts = explode('/', $resource);

        return array_filter([
            'gcp:project_name'    => $row['project_name'] ?? '',
            'gcp:cost_type'       => $type === self::REGULAR ? '' : $type,
            'gcp:credit_type'     => $row['credit_type'] ?? '',
            'gcp:adjustment_type' => $row['adjustment_type'] ?? '',
            'gcp:resource_name'   => (string) end($parts),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * Étiquettes « [{"key": ..., "value": ...}] » de TO_JSON_STRING(labels), triées : leur ordre
     * n'entre pas dans la clé.
     *
     * @return array<string, string>
     */
    private static function labels(string $json): array
    {
        $labels = [];
        $decoded = json_decode($json, true, 4);
        foreach (is_array($decoded) ? $decoded : [] as $label) {
            if (is_array($label) && is_scalar($label['key'] ?? null)) {
                $value = $label['value'] ?? '';
                $labels[(string) $label['key']] = is_scalar($value) ? (string) $value : '';
            }
        }
        ksort($labels, SORT_STRING);

        return $labels;
    }

    /**
     * Vrai si l'en-tête est celui du résultat de la requête.
     *
     * @param list<string|null> $header
     */
    public static function detect(array $header): bool
    {
        return array_diff(self::COLUMNS, array_map(self::name(...), $header)) === [];
    }

    /**
     * Export détaillé ou standard, d'après les colonnes de ressource.
     *
     * @param list<string|null> $header
     */
    public static function kindOf(array $header): string
    {
        return array_diff(self::RESOURCE_COLUMNS, array_map(self::name(...), $header)) === []
            ? self::KIND_DETAILED
            : self::KIND_STANDARD;
    }

    /**
     * Cellules d'un fichier nommées par leur colonne.
     *
     * @param list<string|null> $header
     * @param list<string|null> $cells
     * @return array<string, string>
     */
    public static function named(array $header, array $cells): array
    {
        $row = [];
        foreach ($header as $position => $column) {
            $row[self::name($column)] ??= (string) ($cells[$position] ?? '');
        }

        return $row;
    }

    private static function name(?string $column): string
    {
        return strtolower(trim((string) $column));
    }
}
