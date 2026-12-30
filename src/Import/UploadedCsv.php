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

use finfo;
use GlpiPlugin\Finops\Config;

/** Contrôles d'un fichier CSV déposé, avant toute lecture : envoi, nom, taille et type réel du contenu. */
final class UploadedCsv
{
    /**
     * Motif de refus traduit, ou '' si le fichier peut être lu.
     *
     * @param mixed $file Entrée de $_FILES.
     */
    public static function error(mixed $file): string
    {
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = is_array($file) ? (int) ($file['error'] ?? 0) : 0;

            return in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? CostImporter::errorLabel(CsvCostParser::E_TOO_LARGE)
                : __('Choose a CSV file.', 'finops');
        }
        if (!CsvCostParser::isAllowedName((string) $file['name'])) {
            return __('Only .csv, .txt, .csv.gz and .txt.gz files are accepted.', 'finops');
        }
        if ((int) $file['size'] > Config::maxUploadBytes()) {
            return CostImporter::errorLabel(CsvCostParser::E_TOO_LARGE);
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $textMime = str_starts_with($mime, 'text/')
            || in_array($mime, ['application/csv', 'application/vnd.ms-excel'], true)
            // CSV compressé en gzip (.csv.gz, livraison du CUR AWS, issue #3) : contenu vérifié
            // après décompression bornée par CsvCostParser::readFile.
            || (CsvCostParser::isGzipName((string) $file['name'])
                && in_array($mime, ['application/gzip', 'application/x-gzip'], true));

        return $textMime ? '' : CostImporter::errorLabel(CsvCostParser::E_BINARY);
    }
}
