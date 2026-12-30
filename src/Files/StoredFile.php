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
 * Fichier vu dans une source (dossier du serveur ou stockage objet), avant sa lecture.
 */
final class StoredFile
{
    /**
     * @param string $path Chemin dans la source, tel que la source le donne.
     * @param int $size Taille annoncée, en octets.
     * @param int $modified Date de dernière modification (horodatage Unix).
     * @param string $version Change dès que le fichier est remplacé (ETag, ou taille et dates).
     */
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly int $modified,
        public readonly string $version,
    ) {
    }

    /** Chemin affichable et enregistrable : UTF-8 valide, sans caractère de contrôle. */
    public function label(): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($this->path, 'UTF-8')), -255);
    }
}
