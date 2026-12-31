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

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Dossier du serveur GLPI, lu avec ses sous-dossiers. Rien n'y est écrit, déplacé ni supprimé. Les liens
 * symboliques et les fichiers cachés sont ignorés ; un fichier modifié il y a moins de deux minutes est
 * considéré comme encore en cours d'écriture.
 */
final class LocalFolder implements FileStore
{
    public const MAX_DEPTH = 8;
    /** Durée sans modification avant de lire un fichier, en secondes. */
    public const QUIET = 120;

    private readonly string $root;
    private int $seen = 0;

    /**
     * @param list<string>|null $allowed Dossiers permis ; null : la liste du serveur.
     * @param int|null $now Heure de la lecture ; null : maintenant.
     * @throws FileSourceException Dossier non permis ou absent.
     */
    public function __construct(string $folder, ?array $allowed = null, private readonly ?int $now = null)
    {
        $this->root = AllowedFolders::resolve($folder, $allowed);
    }

    public function location(): string
    {
        return $this->root;
    }

    public function listing(): array
    {
        clearstatcache();
        $this->seen = 0;
        $found = ['files' => [], 'waiting' => 0, 'ignored' => 0];
        $this->walk('', 0, $found);

        return $found;
    }

    /**
     * @param array{files: list<StoredFile>, waiting: int, ignored: int} $found
     */
    private function walk(string $folder, int $depth, array &$found): void
    {
        try {
            $entries = new \FilesystemIterator($this->root . '/' . $folder, \FilesystemIterator::SKIP_DOTS);
        } catch (\UnexpectedValueException) {
            throw new FileSourceException(FileSourceException::R_FOLDER_UNREADABLE);
        }
        foreach ($entries as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            if (++$this->seen > self::MAX_ENTRIES) {
                throw new FileSourceException(FileSourceException::R_TOO_MANY);
            }
            $name = $entry->getFilename();
            $path = $folder . $name;
            $hidden = $entry->isLink() || str_starts_with($name, '.');
            if (!$hidden && $entry->isDir() && $depth < self::MAX_DEPTH) {
                $this->walk($path . '/', $depth + 1, $found);
                continue;
            }
            $stat = !$hidden && $entry->isFile() && CsvCostParser::isAllowedName($name)
                ? @stat($entry->getPathname())
                : false;
            if ($stat === false) {
                $found['ignored']++;
            } elseif (abs(($this->now ?? time()) - max($stat['mtime'], $stat['ctime'])) < self::QUIET) {
                $found['waiting']++;
            } else {
                $found['files'][] = new StoredFile($path, $stat['size'], $stat['mtime'], self::version($stat));
            }
        }
    }

    public function read(StoredFile $file, int $maxBytes): ?string
    {
        $path = $this->root . '/' . $file->path;
        clearstatcache();
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        // Remplacé par un lien ou déplacé hors du dossier depuis la liste.
        if (is_link($path) || !AllowedFolders::isInside($real, $this->root) || !is_file($real)) {
            return null;
        }
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            throw new FileSourceException(FileSourceException::R_FILE_UNREADABLE);
        }
        try {
            $before = fstat($handle);
            $content = stream_get_contents($handle, $maxBytes + 1);
            $after = fstat($handle);
        } finally {
            fclose($handle);
        }
        if ($content === false) {
            throw new FileSourceException(FileSourceException::R_FILE_UNREADABLE);
        }
        // Encore modifié pendant la lecture : contenu peut-être incomplet, relu la prochaine fois.
        if (
            $before === false || $after === false
            || self::version($before) !== $file->version || self::version($after) !== $file->version
        ) {
            return null;
        }

        return $content;
    }

    /**
     * @param array<int|string, int> $stat
     */
    private static function version(array $stat): string
    {
        return $stat['size'] . '-' . $stat['mtime'] . '-' . $stat['ctime'];
    }
}
