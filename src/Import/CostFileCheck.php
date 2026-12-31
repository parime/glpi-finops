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

/**
 * Contrôle du contenu d'un fichier de coûts avant son analyse, commun au dépôt manuel et à l'import planifié.
 */
final class CostFileCheck
{
    /** Texte, ou archive gzip d'un nom en .gz (.csv.gz : contenu vérifié après décompression bornée). */
    public static function isText(string $path, string $filename): bool
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return str_starts_with($mime, 'text/')
            || in_array($mime, ['application/csv', 'application/vnd.ms-excel'], true)
            || (CsvCostParser::isGzipName($filename)
                && in_array($mime, ['application/gzip', 'application/x-gzip'], true));
    }
}
