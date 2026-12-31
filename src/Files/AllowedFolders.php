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
 * Dossiers du serveur que l'import planifié peut lire. La liste ne se règle pas dans l'interface : elle est
 * fixée par qui administre le serveur, dans config/local_define.php de GLPI :
 *
 *     define('PLUGIN_FINOPS_IMPORT_DIRS', ['/srv/finops']);
 *
 * Sans cette constante, un seul dossier est permis : files/_plugins/finops/import. Une liste vide interdit
 * tout dossier. Un dossier permis donne accès à ses sous-dossiers, jamais au-delà : le chemin réel est
 * comparé, liens symboliques suivis.
 */
final class AllowedFolders
{
    public const CONSTANT = 'PLUGIN_FINOPS_IMPORT_DIRS';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $folders = defined(self::CONSTANT)
            ? constant(self::CONSTANT)
            : [GLPI_PLUGIN_DOC_DIR . '/finops/import'];
        $valid = [];
        foreach (is_array($folders) ? $folders : [$folders] as $folder) {
            if (is_string($folder) && self::isPlain($folder)) {
                $valid[] = self::trimmed($folder);
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * Chemin réel d'un dossier permis.
     *
     * @param list<string>|null $allowed Dossiers permis ; null : la liste du serveur.
     * @throws FileSourceException R_FOLDER_DENIED ou R_FOLDER_MISSING.
     */
    public static function resolve(string $folder, ?array $allowed = null): string
    {
        $folder = self::trimmed($folder);
        $root = self::rootOf($folder, $allowed ?? self::all());
        if ($root === null || !self::isPlain($folder)) {
            throw new FileSourceException(FileSourceException::R_FOLDER_DENIED);
        }
        $realRoot = realpath($root);
        $real = realpath($folder);
        if ($realRoot === false || $real === false || !is_dir($real)) {
            throw new FileSourceException(FileSourceException::R_FOLDER_MISSING);
        }
        if (!self::isInside($real, $realRoot) || self::holdsConfiguration($realRoot)) {
            throw new FileSourceException(FileSourceException::R_FOLDER_DENIED);
        }

        return $real;
    }

    /**
     * Dossier permis dont un chemin fait partie, le plus précis d'abord ; null si aucun.
     *
     * @param list<string> $allowed
     */
    public static function rootOf(string $folder, array $allowed): ?string
    {
        usort($allowed, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($allowed as $root) {
            if (self::isInside($folder, self::trimmed($root))) {
                return $root;
            }
        }

        return null;
    }

    public static function isInside(string $path, string $root): bool
    {
        return $root !== '' && ($path === $root || str_starts_with($path, rtrim($root, '/\\') . DIRECTORY_SEPARATOR)
            || str_starts_with($path, rtrim($root, '/\\') . '/'));
    }

    /** Chemin absolu écrit simplement : ni « .. », ni enveloppe de flux (phar://...), ni caractère de contrôle. */
    private static function isPlain(string $folder): bool
    {
        return preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $folder) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $folder) !== 1
            && !str_contains($folder, '://')
            && !in_array('..', preg_split('#[\\\\/]#', $folder) ?: [], true);
    }

    /** La racine du disque, ou tout dossier qui contient la configuration de GLPI, est trop large. */
    private static function holdsConfiguration(string $realRoot): bool
    {
        $config = defined('GLPI_CONFIG_DIR') ? realpath((string) GLPI_CONFIG_DIR) : false;

        return dirname($realRoot) === $realRoot || ($config !== false && self::isInside($config, $realRoot));
    }

    private static function trimmed(string $folder): string
    {
        $folder = trim($folder);

        return rtrim($folder, '/\\') === '' ? $folder : rtrim($folder, '/\\');
    }
}
