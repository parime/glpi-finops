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

use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Import\CostFileCheck;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Lit les nouveaux fichiers d'une source et les importe avec le même lecteur, le même journal et les mêmes
 * règles que le dépôt manuel : doublons, mois clos, corrections de Google Cloud. Un fichier refusé est
 * enregistré avec sa raison, puis laissé de côté.
 */
final class FileReader
{
    /** Fichiers lus au plus en une fois ; les suivants le sont à la prochaine lecture. */
    public const MAX_FILES = 50;

    /** @var array{files: int, created: int, refused: int, waiting: int, remaining: int, messages: list<string>} */
    private array $result = [
        'files' => 0, 'created' => 0, 'refused' => 0, 'waiting' => 0, 'remaining' => 0, 'messages' => [],
    ];
    private readonly FileLog $log;
    private readonly CsvCostParser $parser;
    private readonly int $maxBytes;

    public function __construct(
        private readonly FileStore $store,
        private readonly int $sourceId,
        private readonly int $entity,
        private readonly int $maxFiles = self::MAX_FILES,
    ) {
        $this->log = new FileLog($sourceId, $store->location());
        $this->maxBytes = Config::maxUploadBytes();
        $this->parser = new CsvCostParser(Config::defaultCurrency(), $this->maxBytes);
    }

    /**
     * Ce que la prochaine lecture trouverait, sans rien écrire. Un fichier est ouvert, le plus petit, pour
     * vérifier que la source laisse lire et pas seulement lister.
     *
     * @return array{found: int, unread: int, waiting: int, ignored: int, example: string}
     * @throws FileSourceException
     */
    public function preview(): array
    {
        $listing = $this->store->listing();
        $files = $listing['files'];
        usort($files, static fn (StoredFile $a, StoredFile $b): int => $a->size <=> $b->size);
        if ($files !== []) {
            $this->store->read($files[0], $this->maxBytes);
        }
        $unread = $this->log->unread($listing['files']);

        return [
            'found'   => count($files),
            'unread'  => count($unread),
            'waiting' => $listing['waiting'],
            'ignored' => $listing['ignored'],
            'example' => $unread === [] ? '' : $unread[0]->label(),
        ];
    }

    /**
     * Les compteurs restent lisibles par result() si la lecture s'arrête en route.
     *
     * @return array{files: int, created: int, refused: int, waiting: int, remaining: int, messages: list<string>}
     * @throws FileSourceException
     */
    public function run(): array
    {
        $listing = $this->store->listing();
        $this->result['waiting'] = $listing['waiting'];
        $unread = $this->log->unread($listing['files']);
        $this->result['remaining'] = count($unread);
        foreach (array_slice($unread, 0, $this->maxFiles) as $file) {
            $this->readFile($file);
            $this->result['remaining']--;
        }

        return $this->result;
    }

    /**
     * @return array{files: int, created: int, refused: int, waiting: int, remaining: int, messages: list<string>}
     */
    public function result(): array
    {
        return $this->result;
    }

    private function readFile(StoredFile $file): void
    {
        if ($file->size > $this->maxBytes) {
            $this->refuse($file, '', CsvCostParser::E_TOO_LARGE);
            return;
        }
        try {
            $content = $this->store->read($file, $this->maxBytes);
        } catch (FileSourceException $e) {
            if (!in_array($e->reason, FileSourceException::FILE_REASONS, true)) {
                throw $e;
            }
            $this->refuse($file, '', $e->reason);
            return;
        }
        if ($content === null) {
            $this->result['waiting']++;
            return;
        }
        $sha256 = hash('sha256', $content);
        if ($this->log->knows($sha256)) {
            $this->log->record($file, $sha256, FileLog::SAME);
            return;
        }
        $parsed = $this->parse($content, $file->path);
        if ($parsed['fatal'] !== null) {
            $this->refuse($file, $sha256, $parsed['fatal'], implode(',', $parsed['missing']));
        } elseif ($parsed['rows'] === []) {
            $this->refuse($file, $sha256, FileLog::NO_LINE);
        } else {
            $this->import($file, $sha256, $parsed);
        }
    }

    /**
     * Le lecteur commun part d'un fichier : copie dans le dossier temporaire de GLPI, sous un nom aléatoire.
     *
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string}
     */
    private function parse(string $content, string $name): array
    {
        $copy = GLPI_TMP_DIR . '/finops-' . bin2hex(random_bytes(16)) . '.csv';
        try {
            if (file_put_contents($copy, $content) !== strlen($content)) {
                throw new FileSourceException(FileSourceException::R_IMPORT, 'tmp');
            }
            // Un fichier vide est annoncé comme tel par le lecteur, pas comme un fichier binaire.
            if ($content !== '' && !CostFileCheck::isText($copy, $name)) {
                return ['rows' => [], 'errors' => [], 'rejected' => 0, 'fatal' => CsvCostParser::E_BINARY,
                    'missing' => [], 'format' => '', 'variant' => ''];
            }

            return $this->parser->parseFile($copy);
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
    }

    /**
     * @param array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string, variant: string} $parsed
     */
    private function import(StoredFile $file, string $sha256, array $parsed): void
    {
        $missing = $this->log->missingLines($file, $parsed['rows'], $this->entity);
        if ($missing > 0) {
            $this->attention($file, $sha256, FileLog::REVIEW, ['detail' => (string) $missing]);
            return;
        }
        $importer = new CostImporter();
        $preview = $importer->preview($importer->prepare($parsed, $this->entity), $this->entity);
        $done = ['created' => 0, 'import' => 0];
        // Comme au dépôt manuel, rien à ajouter ni à corriger : pas d'entrée au journal des imports.
        if ($preview['new'] + $preview['revised'] > 0) {
            try {
                $done = $importer->importFile($parsed, $this->entity, $file->label());
            } catch (\Throwable $e) {
                \Toolbox::logInFile('php-errors', 'FinOps import: ' . $e->getMessage() . "\n");
                throw new FileSourceException(FileSourceException::R_IMPORT, $e::class);
            }
        }
        $first = $parsed['errors'][0] ?? null;
        $this->log->record($file, $sha256, FileLog::IMPORTED, [
            'reason'                       => $first['code'] ?? '',
            'detail'                       => (string) ($first['line'] ?? ''),
            'lines_created'                => $done['created'],
            'lines_known'                  => $preview['known'],
            'lines_rejected'               => $parsed['rejected'],
            'lines_frozen'                 => $preview['frozen'],
            'plugin_finops_costimports_id' => $done['import'],
        ]);
        $this->result['files']++;
        $this->result['created'] += $done['created'];
    }

    private function refuse(StoredFile $file, string $sha256, string $reason, string $detail = ''): void
    {
        $this->attention($file, $sha256, FileLog::REFUSED, ['reason' => $reason, 'detail' => $detail]);
    }

    /**
     * @param array<string, string> $values
     */
    private function attention(StoredFile $file, string $sha256, string $status, array $values): void
    {
        $this->log->record($file, $sha256, $status, $values);
        $this->result['refused']++;
        $this->result['messages'][] = $file->label() . ': ' . FileLog::message(['status' => $status] + $values);
    }
}
