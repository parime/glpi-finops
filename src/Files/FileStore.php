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

/**
 * Emplacement où sont déposés des fichiers de coûts. Lecture seule : lister et lire, rien d'autre.
 */
interface FileStore
{
    /** Fichiers et objets examinés au plus par lecture ; au-delà, la source est à restreindre. */
    public const MAX_ENTRIES = 10000;

    /** Emplacement exact : le même fichier dans un autre dossier ou un autre stockage est un autre fichier. */
    public function location(): string;

    /**
     * Fichiers de coûts (.csv, .txt, compressés ou non) de l'emplacement et de ses sous-dossiers.
     *
     * @return array{files: list<StoredFile>, waiting: int, ignored: int} waiting : fichiers encore en cours
     *     d'écriture ; ignored : fichiers d'un autre type.
     * @throws FileSourceException
     */
    public function listing(): array;

    /**
     * Contenu d'un fichier, coupé juste au-delà de $maxBytes ; null s'il a changé ou disparu depuis la liste.
     *
     * @throws FileSourceException
     */
    public function read(StoredFile $file, int $maxBytes): ?string;
}
