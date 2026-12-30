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
 * Lecture sûre des réponses XML d'un stockage objet : aucune entité ni DTD, aucun accès réseau.
 */
final class StorageXml
{
    /** Taille maximale d'une page de liste (1000 objets). */
    public const MAX_BYTES = 8388608;

    /**
     * @throws FileSourceException R_RESPONSE si le texte n'est pas le XML attendu.
     */
    public static function parse(string $xml, string $root): \SimpleXMLElement
    {
        $element = self::load($xml);
        if ($element === null || $element->getName() !== $root) {
            throw new FileSourceException(FileSourceException::R_RESPONSE, 'XML');
        }

        return $element;
    }

    /** Code d'une réponse d'erreur (<Error><Code>), réduit aux caractères d'un nom ; '' s'il est absent. */
    public static function errorCode(string $xml): string
    {
        $element = self::load($xml);
        $code = $element === null ? '' : trim((string) $element->Code);

        return preg_match('/^[A-Za-z0-9]{1,100}$/', $code) === 1 ? $code : '';
    }

    private static function load(string $xml): ?\SimpleXMLElement
    {
        if (trim($xml) === '' || strlen($xml) > self::MAX_BYTES || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $element = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $element === false ? null : $element;
    }

    /** Date de dernière modification ; 0 si elle est illisible. */
    public static function time(string $value): int
    {
        return (int) strtotime($value);
    }
}
