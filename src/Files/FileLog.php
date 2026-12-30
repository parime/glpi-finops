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

namespace GlpiPlugin\Finops\Files;

use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ImportSourceTables;

/**
 * Fichiers déjà lus d'une source, avec leur empreinte SHA-256 et leur résultat. Un fichier connu n'est plus
 * lu, qu'il ait été importé ou refusé, jusqu'à ce que son contenu change ou qu'une personne demande de le relire.
 */
final class FileLog
{
    public const IMPORTED = 'imported';
    public const REFUSED = 'refused';
    /** Même contenu qu'un fichier déjà lu, sous un autre nom. */
    public const SAME = 'same';
    /** Fichier remplacé dont des lignes déjà importées ont changé ou disparu : une personne décide. */
    public const REVIEW = 'review';

    public const NO_LINE = 'no_line';

    public function __construct(private readonly int $sourceId, private readonly string $location)
    {
    }

    private function pathHash(StoredFile $file): string
    {
        return hash('sha256', $this->location . "\x1F" . $file->path);
    }

    /**
     * Fichiers jamais lus dans cette version, du plus ancien au plus récent.
     *
     * @param list<StoredFile> $files
     * @return list<StoredFile>
     */
    public function unread(array $files): array
    {
        global $DB;

        $known = [];
        $iterator = $DB->request([
            'SELECT' => ['path_hash', 'version'],
            'FROM'   => ImportSourceTables::FILES,
            'WHERE'  => ['plugin_finops_importsources_id' => $this->sourceId],
        ]);
        foreach ($iterator as $row) {
            $known[$row['path_hash'] . $row['version']] = true;
        }
        $new = array_values(array_filter(
            $files,
            fn (StoredFile $file): bool => !isset($known[$this->pathHash($file) . $file->version])
        ));
        usort($new, static fn (StoredFile $a, StoredFile $b): int => [$a->modified, $a->path] <=> [
            $b->modified, $b->path,
        ]);

        return $new;
    }

    /** Contenu déjà lu dans cette source, quel que soit son nom. */
    public function knows(string $sha256): bool
    {
        return countElementsInTable(ImportSourceTables::FILES, [
            'plugin_finops_importsources_id' => $this->sourceId,
            'sha256'                         => $sha256,
        ]) > 0;
    }

    /**
     * Enregistre le résultat d'un fichier. Un même contenu revu au même endroit garde son premier résultat.
     *
     * @param array<string, int|string> $values
     */
    public function record(StoredFile $file, string $sha256, string $status, array $values = []): void
    {
        global $DB;

        $key = [
            'plugin_finops_importsources_id' => $this->sourceId,
            'path_hash'                      => $this->pathHash($file),
            'sha256'                         => $sha256,
        ];
        // Le fichier a changé : le refus de sa version précédente n'est plus à traiter.
        $DB->delete(ImportSourceTables::FILES, [
            'plugin_finops_importsources_id' => $this->sourceId,
            'path_hash'                      => $key['path_hash'],
            'status'                         => [self::REFUSED, self::REVIEW],
            'NOT'                            => ['sha256' => $sha256],
        ]);
        if ($status === self::SAME && countElementsInTable(ImportSourceTables::FILES, $key) > 0) {
            $DB->update(ImportSourceTables::FILES, ['version' => $file->version], $key);
            return;
        }
        $row = $values + [
            'name'          => $file->label(),
            'version'       => $file->version,
            'status'        => $status,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];
        $DB->updateOrInsert(ImportSourceTables::FILES, $key + $row, $key);
    }

    /**
     * Lignes d'une version précédente de ce fichier, dans des mois ouverts, que la nouvelle ne contient plus.
     * Les ajouter compterait deux fois un coût révisé.
     *
     * @param list<array<string, string>> $rows Lignes de la nouvelle version.
     */
    public function missingLines(StoredFile $file, array $rows, int $entity): int
    {
        global $DB;

        $imports = [];
        $iterator = $DB->request([
            'SELECT' => ['plugin_finops_costimports_id'],
            'FROM'   => ImportSourceTables::FILES,
            'WHERE'  => [
                'plugin_finops_importsources_id' => $this->sourceId,
                'path_hash'                      => $this->pathHash($file),
                'plugin_finops_costimports_id'   => ['>', 0],
            ],
        ]);
        foreach ($iterator as $row) {
            $imports[] = (int) $row['plugin_finops_costimports_id'];
        }
        if ($imports === []) {
            return 0;
        }
        $keys = array_fill_keys(array_column($rows, 'source_key'), true);
        $closed = ClosedMonth::months($entity);
        $missing = 0;
        $iterator = $DB->request([
            'SELECT' => ['source_key', 'usage_month'],
            'FROM'   => CostTables::LINES,
            'WHERE'  => ['plugin_finops_costimports_id' => $imports, 'entities_id' => $entity],
        ]);
        foreach ($iterator as $line) {
            $missing += isset($keys[$line['source_key']]) || isset($closed[$line['usage_month']]) ? 0 : 1;
        }

        return $missing;
    }

    /** Oublie un fichier et ses copies : la prochaine lecture le reprend. */
    public static function forget(int $id, int $sourceId): bool
    {
        global $DB;

        $source = ['plugin_finops_importsources_id' => $sourceId];
        $file = $DB->request([
            'FROM'  => ImportSourceTables::FILES,
            'WHERE' => ['id' => $id] + $source,
        ])->current();
        if ($file === null) {
            return false;
        }

        return (bool) $DB->delete(
            ImportSourceTables::FILES,
            $source + ((string) $file['sha256'] === '' ? ['id' => $id] : ['sha256' => $file['sha256']])
        );
    }

    public static function forgetSource(int $sourceId): void
    {
        global $DB;

        $DB->delete(ImportSourceTables::FILES, ['plugin_finops_importsources_id' => $sourceId]);
    }

    /** Fichiers refusés ou à vérifier d'une source. */
    public static function toCheck(int $sourceId): int
    {
        return countElementsInTable(ImportSourceTables::FILES, [
            'plugin_finops_importsources_id' => $sourceId,
            'status'                         => [self::REFUSED, self::REVIEW],
        ]);
    }

    public static function isEmpty(int $sourceId): bool
    {
        return countElementsInTable(
            ImportSourceTables::FILES,
            ['plugin_finops_importsources_id' => $sourceId]
        ) === 0;
    }

    /**
     * Derniers fichiers lus d'une source, avec leur résultat en clair. Un fichier refusé ou à vérifier peut
     * être relu, comme un fichier dont l'import a été supprimé ou dont des lignes sont dans un mois clos.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $sourceId, int $limit = 20): array
    {
        global $DB;

        $files = ImportSourceTables::FILES;
        $imports = CostImport::getTable();
        $rows = [];
        $iterator = $DB->request([
            'SELECT'    => [$files . '.*', $imports . '.id AS import_id'],
            'FROM'      => $files,
            'LEFT JOIN' => [$imports => ['ON' => [$files => 'plugin_finops_costimports_id', $imports => 'id']]],
            'WHERE'     => [$files . '.plugin_finops_importsources_id' => $sourceId],
            'ORDER'     => [$files . '.date_creation DESC', $files . '.id DESC'],
            'LIMIT'     => $limit,
        ]);
        foreach ($iterator as $row) {
            $status = (string) $row['status'];
            $deleted = (int) $row['plugin_finops_costimports_id'] > 0 && $row['import_id'] === null;
            $rows[] = [
                'id'       => (int) $row['id'],
                'date'     => (string) $row['date_creation'],
                'name'     => (string) $row['name'],
                'status'   => $status,
                'message'  => self::message($row),
                'created'  => (int) $row['lines_created'],
                'known'    => (int) $row['lines_known'],
                'rejected' => (int) $row['lines_rejected'],
                'frozen'   => (int) $row['lines_frozen'],
                'deleted'  => $deleted,
                'retry'    => $deleted || (int) $row['lines_frozen'] > 0
                    || in_array($status, [self::REFUSED, self::REVIEW], true),
            ];
        }

        return $rows;
    }

    /**
     * Raison d'un refus, ou première ligne rejetée d'un fichier importé ; '' s'il n'y a rien à dire.
     *
     * @param array<string, mixed> $row
     */
    public static function message(array $row): string
    {
        $reason = (string) ($row['reason'] ?? '');
        $detail = (string) ($row['detail'] ?? '');

        return match (true) {
            $row['status'] === self::REVIEW   => sprintf(
                _n(
                    'This file was replaced, and %d line already imported is no longer in it. Importing it would '
                    . 'count revised costs twice: delete its previous import in the import log, then click '
                    . '"Read again".',
                    'This file was replaced, and %d lines already imported are no longer in it. Importing it would '
                    . 'count revised costs twice: delete its previous import in the import log, then click '
                    . '"Read again".',
                    (int) $detail,
                    'finops'
                ),
                (int) $detail
            ),
            $row['status'] === self::IMPORTED => $detail === '' ? '' : sprintf(
                __('First rejected line: %1$d. %2$s', 'finops'),
                (int) $detail,
                CostImporter::errorLabel($reason)
            ),
            $row['status'] === self::SAME     => __(
                'Same content as a file already read: nothing to import.',
                'finops'
            ),
            $reason === self::NO_LINE         => __('No valid cost line in the file.', 'finops'),
            in_array($reason, FileSourceException::FILE_REASONS, true) => (new FileSourceException($reason))->label(),
            default                           => CostImporter::errorLabel(
                $reason,
                $detail === '' ? [] : explode(',', $detail)
            ),
        };
    }
}
