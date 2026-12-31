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

use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\CommitmentUsage;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Gcp\BillingLines;
use GlpiPlugin\Finops\Install\CostTables;
use Session;

/**
 * Aperçu puis écriture d'un fichier de coûts lu par CsvCostParser, dans une entité de la session.
 * Import idempotent : une ligne dont la clé de la source existe déjà dans l'entité n'est pas recréée.
 * Les ressources vues (fournisseur + identifiant) sont créées ou mises à jour, jamais rattachées
 * automatiquement à un actif.
 */
final class CostImporter
{
    private const CHUNK = 500;

    /**
     * Fichier de Google Cloud, avant l'aperçu et l'import : lignes déjà couvertes par une autre source
     * écartées (skipped), ainsi que les montants nuls qui ne corrigent aucune ligne. Les autres formats ne
     * changent pas.
     *
     * @param array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string} $parsed
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string,
     *     skipped: int}
     */
    public function prepare(array $parsed, int $entity): array
    {
        $parsed['skipped'] = 0;
        if ($parsed['format'] !== CsvCostParser::FORMAT_GCP) {
            return $parsed;
        }
        $kept = self::withoutOtherSources($parsed['rows'], $entity, [$parsed['variant']], BillingLines::PROVIDER);
        $parsed['skipped'] = count($parsed['rows']) - count($kept);
        $known = $this->knownKeys($kept, $entity);
        $parsed['rows'] = array_values(array_filter(
            $kept,
            static fn (array $row): bool => (float) $row['cost'] !== 0.0 || isset($known[$row['source_key']])
        ));

        return $parsed;
    }

    /**
     * Importe un fichier lu par CsvCostParser. Celui de Google Cloud corrige aussi les montants révisés.
     *
     * @param array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string} $parsed
     * @return array{import: int, created: int, known: int, rejected: int, frozen: int, corrected: int, skipped: int}
     */
    public function importFile(array $parsed, int $entity, string $filename): array
    {
        $parsed = $this->prepare($parsed, $entity);
        $google = $parsed['format'] === CsvCostParser::FORMAT_GCP;
        $corrected = $google ? $this->correct($parsed['rows'], $entity) : 0;
        $source = $google ? $parsed['variant'] : $parsed['format'];

        return $this->import($parsed, $entity, $filename, $source)
            + ['corrected' => $corrected, 'skipped' => $parsed['skipped']];
    }

    /**
     * Lignes sans celles d'un (compte, mois) déjà présent dans l'entité par un import d'une autre source,
     * pour ne pas compter deux fois les mêmes coûts.
     *
     * @param list<array<string, string>> $rows
     * @param list<string> $sources Sources des imports à ne pas écarter.
     * @param string $provider Fournisseur des lignes comparées ; vide : tous.
     * @return list<array<string, string>>
     */
    public static function withoutOtherSources(array $rows, int $entity, array $sources, string $provider = ''): array
    {
        global $DB;

        if ($rows === []) {
            return [];
        }
        $lines = CostTables::LINES;
        $imports = CostTables::IMPORTS;
        $covered = [];
        $iterator = $DB->request([
            'SELECT'     => [$lines . '.account', $lines . '.usage_month'],
            'DISTINCT'   => true,
            'FROM'       => $lines,
            'INNER JOIN' => [$imports => ['ON' => [$lines => 'plugin_finops_costimports_id', $imports => 'id']]],
            'WHERE'      => [
                $lines . '.entities_id' => $entity,
                $lines . '.account'     => array_values(array_unique(array_column($rows, 'account'))),
                $lines . '.usage_month' => array_values(array_unique(array_column($rows, 'usage_month'))),
                'NOT'                   => [$imports . '.source' => $sources],
            ] + ($provider === '' ? [] : [$lines . '.provider' => $provider]),
        ]);
        foreach ($iterator as $row) {
            $covered[$row['account'] . '|' . $row['usage_month']] = true;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => !isset($covered[$row['account'] . '|' . $row['usage_month']])
        ));
    }

    /**
     * Ce que l'import créerait, sans rien écrire. Les lignes d'un mois clos de l'entité (issue #22)
     * sont comptées à part (frozen) : elles ne seront pas importées. Une ligne connue dont le montant a
     * changé (revised) sera corrigée, avec l'écart par devise (revised_totals).
     *
     * @param array{rows: list<array<string, string>>, rejected: int} $parsed
     * @return array{new: int, known: int, revised: int, revised_totals: array<string, float>, rejected: int,
     *     frozen: int, frozen_months: list<string>,
     *     providers: array<string, int>,
     *     months: list<string>, totals: array<string, float>, sample: list<array<string, string>>}
     */
    public function preview(array $parsed, int $entity): array
    {
        $known = $this->knownKeys($parsed['rows'], $entity);
        $closed = ClosedMonth::months($entity);
        $providers = $totals = $months = $frozenMonths = [];
        $new = 0;
        $frozen = 0;
        $revised = 0;
        $revisedTotals = [];
        $sample = [];
        foreach ($parsed['rows'] as $row) {
            if (isset($known[$row['source_key']])) {
                $gap = (float) $row['cost'] - (float) $known[$row['source_key']];
                if (abs($gap) >= 0.000001 && !isset($closed[$row['usage_month']])) {
                    $revised++;
                    $revisedTotals[$row['currency']] = ($revisedTotals[$row['currency']] ?? 0.0) + $gap;
                }
                continue;
            }
            // Mois clos (issue #22) : la ligne ne sera pas importée.
            if (isset($closed[$row['usage_month']])) {
                $frozen++;
                $frozenMonths[$row['usage_month']] = true;
                continue;
            }
            $new++;
            $providers[$row['provider']] = ($providers[$row['provider']] ?? 0) + 1;
            $totals[$row['currency']] = ($totals[$row['currency']] ?? 0.0) + (float) $row['cost'];
            $months[$row['usage_month']] = true;
            if (count($sample) < 10) {
                $sample[] = $row;
            }
        }
        ksort($providers);
        ksort($totals);
        $months = array_keys($months);
        sort($months);
        $frozenMonths = array_keys($frozenMonths);
        sort($frozenMonths);

        return [
            'new'       => $new,
            'known'     => count($parsed['rows']) - $new - $frozen,
            'revised'   => $revised,
            'revised_totals' => $revisedTotals,
            'rejected'  => $parsed['rejected'],
            'frozen'    => $frozen,
            'frozen_months' => $frozenMonths,
            'providers' => $providers,
            'months'    => $months,
            'totals'    => $totals,
            'sample'    => $sample,
        ];
    }

    /**
     * Écrit les lignes nouvelles et le journal. L'appelant a vérifié le droit CREATE et l'entité.
     * $source : clé de la source (csv, ovhcloud...) ; $filename : fichier ou nom du compte lu. Les
     * lignes d'un mois clos de l'entité (issue #22) ne sont pas écrites : comptées dans frozen, et
     * parmi les lignes rejetées du journal.
     *
     * @param array{rows: list<array<string, string>>, rejected: int} $parsed
     * @return array{import: int, created: int, known: int, rejected: int, frozen: int}
     */
    public function import(array $parsed, int $entity, string $filename, string $source = 'csv'): array
    {
        global $DB;

        $known = $this->knownKeys($parsed['rows'], $entity);
        $closed = ClosedMonth::months($entity);
        $frozen = 0;
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $journal = new CostImport();
        $importId = (int) $journal->add([
            'entities_id' => $entity,
            'users_id'    => (int) Session::getLoginUserID(),
            'source'      => $source,
            'filename'    => mb_substr(CsvCostParser::clean($filename), 0, 255),
        ]);
        $created = 0;
        $resources = [];
        $commitments = new CommitmentUsage();
        $DB->beginTransaction();
        try {
            foreach ($parsed['rows'] as $row) {
                if (isset($known[$row['source_key']])) {
                    continue;
                }
                if (isset($closed[$row['usage_month']])) {
                    $frozen++;
                    continue;
                }
                $known[$row['source_key']] = $row['cost'];
                $DB->insert(CostTables::LINES, [
                    'entities_id'                  => $entity,
                    'plugin_finops_costimports_id' => $importId,
                    'usage_date'                   => $row['usage_date'],
                    'usage_month'                  => $row['usage_month'],
                    'provider'                     => $row['provider'],
                    'account'                      => $row['account'],
                    'service'                      => $row['service'],
                    'resource'                     => $row['resource'],
                    'region'                       => $row['region'] ?? '',
                    'cost'                         => $row['cost'],
                    'currency'                     => $row['currency'],
                    'tags'                         => $row['tags'],
                    'source_key'                   => $row['source_key'],
                    'date_creation'                => $now,
                ]);
                $created++;
                $commitments->add($row);
                if ($row['resource'] !== '') {
                    $key = $row['provider'] . "\x1F" . $row['resource'];
                    $seen = $resources[$key]
                        ?? ['row' => $row, 'first' => $row['usage_date'], 'last' => $row['usage_date']];
                    $seen['first'] = min($seen['first'], $row['usage_date']);
                    if ($row['usage_date'] >= $seen['last']) {
                        [$seen['last'], $seen['row']] = [$row['usage_date'], $row];
                    }
                    $resources[$key] = $seen;
                }
            }
            foreach ($resources as $seen) {
                $this->upsertResource($entity, $seen['row'], $seen['first'], $seen['last'], $now);
            }
            $commitments->save($importId, $entity, $now);
            $DB->update(CostTables::IMPORTS, [
                'lines_created'  => $created,
                'lines_known'    => count($parsed['rows']) - $created - $frozen,
                'lines_rejected' => $parsed['rejected'] + $frozen,
            ], ['id' => $importId]);
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            $DB->delete(CostTables::IMPORTS, ['id' => $importId]);
            throw $e;
        }

        return [
            'import'   => $importId,
            'created'  => $created,
            'known'    => count($parsed['rows']) - $created - $frozen,
            'rejected' => $parsed['rejected'],
            'frozen'   => $frozen,
        ];
    }

    /**
     * Corrige les lignes déjà importées que la source a révisées : montant et, pour un cumul mensuel,
     * jour jusqu'auquel il est arrêté. Les mois clos (issue #22) ne bougent pas.
     *
     * @param list<array<string, string>> $rows
     * @return int Montants corrigés.
     */
    public function correct(array $rows, int $entity): int
    {
        global $DB;

        $closed = ClosedMonth::months($entity);
        $corrected = 0;
        foreach (array_chunk(array_column($rows, null, 'source_key'), self::CHUNK, true) as $revised) {
            $iterator = $DB->request([
                'SELECT' => ['id', 'source_key', 'usage_month', 'usage_date', 'cost'],
                'FROM'   => CostTables::LINES,
                'WHERE'  => ['entities_id' => $entity, 'source_key' => array_keys($revised)],
            ]);
            foreach ($iterator as $line) {
                $row = $revised[$line['source_key']];
                $values = ['cost' => $row['cost'], 'usage_date' => $row['usage_date']];
                $known = ['cost' => (string) $line['cost'], 'usage_date' => (string) $line['usage_date']];
                if ($known === $values || isset($closed[$line['usage_month']])) {
                    continue;
                }
                $DB->update(CostTables::LINES, $values, ['id' => (int) $line['id']]);
                $corrected += $known['cost'] === $values['cost'] ? 0 : 1;
            }
        }

        return $corrected;
    }

    /**
     * @param array<string, string> $row
     */
    private function upsertResource(int $entity, array $row, string $first, string $last, string $now): void
    {
        global $DB;

        $criteria = ['entities_id' => $entity, 'provider' => $row['provider'], 'resource' => $row['resource']];
        $existing = $DB->request(['FROM' => CostTables::RESOURCES, 'WHERE' => $criteria, 'LIMIT' => 1])->current();
        if ($existing === null) {
            $DB->insert(CostTables::RESOURCES, $criteria + [
                'account'       => $row['account'],
                'service'       => $row['service'],
                'tags'          => $row['tags'],
                'region'        => $row['region'] ?? '',
                'first_seen'    => $first,
                'last_seen'     => $last,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
            return;
        }
        $update = ['date_mod' => $now];
        if ($existing['first_seen'] === null || $first < (string) $existing['first_seen']) {
            $update['first_seen'] = $first;
        }
        if ($existing['last_seen'] === null || $last >= (string) $existing['last_seen']) {
            // Étiquettes de la ligne la plus récente (issue #19) : une étiquette corrigée chez le
            // fournisseur apparaît au prochain import.
            $update += ['last_seen' => $last, 'account' => $row['account'], 'service' => $row['service'],
                'tags' => $row['tags'], 'region' => $row['region'] ?? ''];
        }
        $DB->update(CostTables::RESOURCES, $update, ['id' => (int) $existing['id']]);
    }

    /**
     * Clés de la source déjà présentes dans l'entité, avec leur montant.
     *
     * @param list<array<string, string>> $rows
     * @return array<string, string>
     */
    private function knownKeys(array $rows, int $entity): array
    {
        global $DB;

        $known = [];
        foreach (array_chunk(array_column($rows, 'source_key'), self::CHUNK) as $keys) {
            $iterator = $DB->request([
                'SELECT' => ['source_key', 'cost'],
                'FROM'   => CostTables::LINES,
                'WHERE'  => ['entities_id' => $entity, 'source_key' => $keys],
            ]);
            foreach ($iterator as $row) {
                $known[(string) $row['source_key']] = (string) $row['cost'];
            }
        }

        return $known;
    }

    /**
     * Message traduit d'une erreur de fichier ou de ligne (codes de CsvCostParser).
     *
     * @param list<string> $missing
     */
    public static function errorLabel(string $code, array $missing = []): string
    {
        return match ($code) {
            CsvCostParser::E_TOO_LARGE        => __(
                'The file is larger than the size allowed in the settings.',
                'finops'
            ),
            CsvCostParser::E_EMPTY            => __('The file is empty.', 'finops'),
            CsvCostParser::E_BINARY           => __('The file is not a text file.', 'finops'),
            CsvCostParser::E_CODE             => __('The file contains program code and was refused.', 'finops'),
            CsvCostParser::E_COLUMNS          => sprintf(
                __(
                    'Required columns missing: %s. The accepted names are listed on the Import page, under '
                    . '"Expected columns".',
                    'finops'
                ),
                implode(', ', $missing)
            ),
            CsvCostParser::E_AMBIGUOUS        => sprintf(
                __(
                    'Several columns of the file have the same meaning: %s. Keep only one of them, or rename the '
                    . 'others, then import the file again.',
                    'finops'
                ),
                implode(', ', $missing)
            ),
            CsvCostParser::E_TOO_MANY_COLUMNS => __('The file has too many columns.', 'finops'),
            CsvCostParser::E_TOO_MANY_LINES   => __('The file has too many lines.', 'finops'),
            CsvCostParser::E_DATE             => __('Invalid date (expected YYYY-MM-DD or DD/MM/YYYY).', 'finops'),
            CsvCostParser::E_PROVIDER         => __('Missing or invalid provider.', 'finops'),
            CsvCostParser::E_COST             => __('Invalid cost (expected a number).', 'finops'),
            CsvCostParser::E_CURRENCY         => __('Invalid currency (expected a three-letter code).', 'finops'),
            CsvCostParser::E_SHAPE            => __('Too many cells on the line.', 'finops'),
            CsvCostParser::E_DATE_ORDER       => __(
                'Ambiguous date: the file does not show whether the day or the month comes first.',
                'finops'
            ),
            default                           => __('The file cannot be read.', 'finops'),
        };
    }
}
