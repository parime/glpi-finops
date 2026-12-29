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

/*
 * Doublures minimales du cœur GLPI 11 pour les tests unitaires lancés sans GLPI, chargées seulement
 * par tests/bootstrap-unit.php : jamais avec le vrai cœur. Elles ne portent que ce que ces tests
 * utilisent ; un test qui a besoin de la base ou d'un autre comportement du cœur va dans
 * tests/Integration. Exclues de PHPStan, qui analyse face au vrai cœur.
 */

define('READ', 1);

class CommonGLPI
{
}

class CommonDBTM extends CommonGLPI
{
}

/** Mêmes valeurs que les constantes du cœur. */
class CronTask extends CommonDBTM
{
    public const STATE_DISABLE = 0;
    public const STATE_WAITING = 1;
    public const STATE_RUNNING = 2;
}

/** Comme le cœur sans profil actif : aucun droit. */
final class Session
{
    public static function haveRight(string $module, int $right): int|false
    {
        return isset($_SESSION['glpiactiveprofile'][$module])
            ? (int) $_SESSION['glpiactiveprofile'][$module] & $right
            : false;
    }
}

/**
 * Toolbox::isUrlSafe() de GLPI 11, avec une liste par défaut simplifiée qui, comme celle du cœur,
 * n'accepte que http, https et feed et refuse un port explicite. Pas de client HTTP : une adresse
 * acceptée à tort provoque une erreur, jamais un appel réseau.
 */
final class Toolbox
{
    /** @param list<string> $allowlist */
    public static function isUrlSafe(
        string $url,
        array $allowlist = ['~^(http|https|feed)://[a-z0-9.\-]+(/[^\s]*)?(\?[^\s]*)?$~i']
    ): bool {
        foreach ($allowlist as $regex) {
            if (preg_match($regex, $url) === 1) {
                return true;
            }
        }

        return false;
    }
}

/** Texte source, sans traduction. */
function __(string $text, string $domain = 'glpi'): string
{
    return $text;
}
