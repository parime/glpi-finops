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

namespace GlpiPlugin\Finops\Ai;

/**
 * Ce qui distingue l'API de coûts d'un fournisseur d'IA : adresse, en-têtes, paramètres et forme de
 * la réponse. Le reste (pages, cumul, lignes communes) est dans AiCostReader. Un fournisseur ne lit
 * que des coûts : jamais le contenu des requêtes ni des réponses des modèles.
 *
 * @phpstan-type AiCost array{date: string, project: string, model: string, api_key: string,
 *     amount: float, currency: string}
 */
interface AiProvider
{
    /** Identifiant stable, aussi fournisseur des lignes de coût. */
    public function key(): string;

    /** Nom affiché (marque, non traduite). */
    public function label(): string;

    /** Adresse de l'API de coûts, fixe. */
    public function url(): string;

    /**
     * @return array<string, string>
     */
    public function headers(string $secret): array;

    /**
     * Périodes à demander, chacune dans les limites de l'API.
     *
     * @param string $start Premier jour (inclus, AAAA-MM-JJ, UTC).
     * @param string $end   Jour de fin (exclu).
     * @return list<array{0: string, 1: string}>
     */
    public function windows(string $start, string $end): array;

    /** Paramètres d'une période, sans la page. */
    public function parameters(string $start, string $end): string;

    /**
     * Coûts d'une page ; null pour une entrée illisible.
     *
     * @param array<mixed> $answer
     * @return list<AiCost|null>
     * @throws AiException Réponse sans la structure attendue.
     */
    public function costs(array $answer): array;
}
