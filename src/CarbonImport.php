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

use DbUtils;
use Dropdown;
use GlpiPlugin\Finops\Carbon\ProviderFile;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CarbonTables;
use Session;

/**
 * Journal des fichiers d'émissions importés (issue #21), et leur écriture dans une entité de la session. Mêmes
 * règles que les coûts : aperçu avant écriture, pas de doublon, mois clos inchangés, suppression avec PURGE.
 *
 * Un fournisseur recalcule ses anciens mois quand sa méthode change : réimporter corrige les chiffres au lieu de
 * les ajouter. Un fichier d'une version de méthode plus ancienne que celle déjà importée est ignoré ; un fichier
 * d'une version plus récente remplace tout le mois du compte, lignes disparues comprises.
 *
 * @phpstan-import-type Emission from ProviderFile
 * @phpstan-type Plan array{new: list<Emission>, revised: array<int, array<string, float|string>>, known: int,
 *     older: int, frozen: int, frozen_months: list<string>, obsolete: list<int>}
 */
class CarbonImport extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    private const EXTENSIONS = ['json', 'jsonl', 'ndjson', 'csv', 'txt'];
    private const MIME_TYPES = [
        'application/json', 'application/x-ndjson', 'application/csv', 'application/vnd.ms-excel',
        'application/gzip', 'application/x-gzip',
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('Carbon import', 'Carbon imports', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-leaf';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_CARBON_IMPORT, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, PURGE);
    }

    public function canPurgeItem(): bool
    {
        return parent::canPurgeItem()
            && !self::isFrozen((int) $this->getID(), (int) ($this->fields['entities_id'] ?? 0));
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $DB->delete(CarbonTables::EMISSIONS, ['plugin_finops_carbonimports_id' => (int) $this->getID()]);
    }

    /** Vrai si l'import contient un mois clos de son entité. */
    public static function isFrozen(int $importId, int $entity): bool
    {
        $months = array_keys(ClosedMonth::months($entity));

        return $months !== [] && countElementsInTable(CarbonTables::EMISSIONS, [
            'plugin_finops_carbonimports_id' => $importId, 'usage_month' => $months,
        ]) > 0;
    }

    /**
     * Motif de refus d'un fichier déposé, avant sa lecture, ou ''.
     *
     * @param mixed $file Entrée de $_FILES.
     */
    public static function uploadError(mixed $file): string
    {
        $code = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if (in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return self::errorLabel(CsvCostParser::E_TOO_LARGE);
        }
        if (!is_array($file) || $code !== UPLOAD_ERR_OK) {
            return __('Choose a CSV or JSON file.', 'finops');
        }
        $name = strtolower((string) $file['name']);
        $name = CsvCostParser::isGzipName($name) ? substr($name, 0, -3) : $name;
        if (!in_array(pathinfo($name, PATHINFO_EXTENSION), self::EXTENSIONS, true)) {
            return __('Only .csv, .txt, .json and .jsonl files, compressed with gzip or not, are accepted.', 'finops');
        }
        if ((int) $file['size'] > Config::maxUploadBytes()) {
            return self::errorLabel(CsvCostParser::E_TOO_LARGE);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);

        return str_starts_with($mime, 'text/') || in_array($mime, self::MIME_TYPES, true)
            ? ''
            : self::errorLabel(CsvCostParser::E_BINARY);
    }

    /**
     * Ce que l'import changerait dans l'entité, sans rien écrire.
     *
     * @param list<Emission> $rows Lignes d'un seul fournisseur.
     * @return Plan
     */
    public static function plan(array $rows, int $entity): array
    {
        $closed = ClosedMonth::months($entity);
        [$existing, $latest] = self::existing($rows, $entity);
        $plan = [
            'new' => [], 'revised' => [], 'known' => 0, 'older' => 0, 'frozen' => 0, 'frozen_months' => [],
            'obsolete' => [],
        ];
        $models = [];
        foreach ($rows as $row) {
            $scope = $row['account'] . '|' . $row['usage_month'];
            $known = $existing[$row['source_key']] ?? null;
            unset($existing[$row['source_key']]);
            if (isset($closed[$row['usage_month']])) {
                $plan['frozen']++;
                $plan['frozen_months'][$row['usage_month']] = $row['usage_month'];
                continue;
            }
            $models[$scope] = $row['model_version'];
            if (version_compare($row['model_version'], $latest[$scope] ?? '', '<')) {
                $plan['older']++;
                continue;
            }
            if ($known === null) {
                $plan['new'][] = $row;
                continue;
            }
            $changes = self::changes($row, $known);
            if ($changes === []) {
                $plan['known']++;
            } else {
                $plan['revised'][(int) $known['id']] = $changes;
            }
        }
        foreach ($existing as $line) {
            $model = $models[$line['account'] . '|' . $line['usage_month']] ?? null;
            if ($model !== null && version_compare((string) $line['model_version'], $model, '<')) {
                $plan['obsolete'][] = (int) $line['id'];
            }
        }
        sort($plan['frozen_months']);

        return $plan;
    }

    /**
     * Lignes déjà présentes pour les comptes et les mois du fichier, et version la plus récente de chacun.
     *
     * @param list<Emission> $rows
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
     */
    private static function existing(array $rows, int $entity): array
    {
        global $DB;

        $existing = [];
        $latest = [];
        $iterator = $rows === [] ? [] : $DB->request([
            'FROM'  => CarbonTables::EMISSIONS,
            'WHERE' => [
                'entities_id' => $entity,
                'provider'    => $rows[0]['provider'],
                'account'     => array_values(array_unique(array_column($rows, 'account'))),
                'usage_month' => array_values(array_unique(array_column($rows, 'usage_month'))),
            ],
        ]);
        foreach ($iterator as $line) {
            $existing[(string) $line['source_key']] = $line;
            $scope = $line['account'] . '|' . $line['usage_month'];
            if (version_compare((string) $line['model_version'], $latest[$scope] ?? '', '>')) {
                $latest[$scope] = (string) $line['model_version'];
            }
        }

        return [$existing, $latest];
    }

    /**
     * Une méthode absente du nouveau fichier (requête de Google sans les émissions du marché) garde sa valeur.
     *
     * @param Emission $row
     * @param array<string, mixed> $known
     * @return array<string, float|string>
     */
    private static function changes(array $row, array $known): array
    {
        $changes = [];
        foreach (['kg_market', 'kg_location'] as $column) {
            $value = $row[$column];
            if (
                $value !== null
                && ($known[$column] === null || abs($value - (float) $known[$column]) >= 0.0000005)
            ) {
                $changes[$column] = $value;
            }
        }
        if ($row['model_version'] !== (string) $known['model_version']) {
            $changes['model_version'] = $row['model_version'];
        }

        return $changes;
    }

    /**
     * Écrit le fichier dans l'entité. L'appelant a vérifié le droit CREATE et l'entité.
     *
     * @param array{rows: list<Emission>, rejected: int, format: string} $parsed
     * @return array{import: int, created: int, updated: int, removed: int, known: int, older: int, frozen: int,
     *     rejected: int}
     */
    public static function import(array $parsed, int $entity, string $filename): array
    {
        global $DB;

        $plan = self::plan($parsed['rows'], $entity);
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $rejected = $parsed['rejected'] + $plan['frozen'];
        $DB->beginTransaction();
        try {
            $DB->insert(CarbonTables::IMPORTS, [
                'entities_id'    => $entity,
                'users_id'       => (int) Session::getLoginUserID(),
                'source'         => $parsed['format'],
                'filename'       => CsvCostParser::clean($filename),
                'lines_created'  => count($plan['new']),
                'lines_updated'  => count($plan['revised']) + count($plan['obsolete']),
                'lines_rejected' => $rejected,
                'date_creation'  => $now,
            ]);
            $importId = (int) $DB->insertId();
            foreach ($plan['new'] as $row) {
                unset($row['line']);
                $DB->insert(CarbonTables::EMISSIONS, $row + [
                    'entities_id' => $entity, 'plugin_finops_carbonimports_id' => $importId, 'date_creation' => $now,
                ]);
            }
            foreach ($plan['revised'] as $id => $changes) {
                $DB->update(CarbonTables::EMISSIONS, $changes + ['date_mod' => $now], ['id' => $id]);
            }
            foreach (array_chunk($plan['obsolete'], 500) as $ids) {
                $DB->delete(CarbonTables::EMISSIONS, ['id' => $ids]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return [
            'import'   => $importId,
            'created'  => count($plan['new']),
            'updated'  => count($plan['revised']),
            'removed'  => count($plan['obsolete']),
            'known'    => $plan['known'],
            'older'    => $plan['older'],
            'frozen'   => $plan['frozen'],
            'rejected' => $parsed['rejected'],
        ];
    }

    /**
     * Derniers imports des entités de la session.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $limit = 20): array
    {
        global $DB;

        $rows = [];
        $table = CarbonTables::IMPORTS;
        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
            'ORDER' => 'id DESC',
            'LIMIT' => $limit,
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'id'       => (int) $row['id'],
                'date'     => (string) $row['date_creation'],
                'user'     => getUserName((int) $row['users_id']),
                'entity'   => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'filename' => (string) $row['filename'],
                'format'   => self::formats()[$row['source']] ?? (string) $row['source'],
                'created'  => (int) $row['lines_created'],
                'updated'  => (int) $row['lines_updated'],
                'rejected' => (int) $row['lines_rejected'],
                'frozen'   => self::isFrozen((int) $row['id'], (int) $row['entities_id']),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public static function formats(): array
    {
        return [
            ProviderFile::AWS   => __('AWS Data Exports, carbon emissions', 'finops'),
            ProviderFile::AZURE => __('Azure Carbon optimization, report by resource', 'finops'),
            ProviderFile::GCP   => __('Google Cloud Carbon Footprint', 'finops'),
        ];
    }

    /**
     * @param list<string> $missing
     */
    public static function errorLabel(string $code, array $missing = []): string
    {
        return match ($code) {
            ProviderFile::E_FORMAT    => __(
                'This file is not one of the carbon files read here: see the accepted files below.',
                'finops'
            ),
            ProviderFile::E_REPORT    => __(
                'This Azure report is not the one by resource: ask for ItemDetailsReport with the Resource category.',
                'finops'
            ),
            ProviderFile::E_PAGES     => __(
                'This Azure answer is only one page of the report: gather all the pages in one file first.',
                'finops'
            ),
            ProviderFile::E_MONTH     => __(
                'Azure does not write the month in its report: choose the month, then upload the file again.',
                'finops'
            ),
            ProviderFile::E_SCOPES    => __(
                'Azure does not write the scopes in its report: confirm that scopes 1, 2 and 3 were requested.',
                'finops'
            ),
            ProviderFile::E_MODELS    => __(
                'The file mixes two versions of the provider method for the same month: import the latest one only.',
                'finops'
            ),
            ProviderFile::E_JSON      => __('Unreadable line.', 'finops'),
            ProviderFile::E_PERIOD    => __('The period is not one whole month.', 'finops'),
            ProviderFile::E_UNIT      => __('Unknown unit: only metric tons (MTCO2e) are documented by AWS.', 'finops'),
            ProviderFile::E_ACCOUNT   => __('The account, project or subscription is missing.', 'finops'),
            ProviderFile::E_VALUE     => __('Missing or invalid emission (expected a number of zero or more).', 'finops'),
            ProviderFile::E_DUPLICATE => __('The same line appears twice with different values.', 'finops'),
            default                   => CostImporter::errorLabel($code, $missing),
        };
    }
}
