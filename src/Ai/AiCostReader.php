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

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Lit les coûts quotidiens d'un fournisseur d'IA et les ramène aux lignes communes de l'import CSV,
 * une par jour, projet, modèle et clé d'API :
 * - compte : projet (OpenAI) ou espace de travail (Anthropic) ;
 * - service : modèle, ou type de coût sans modèle ;
 * - ressource : clé d'API, à défaut le projet, pour la rattacher à une application de GLPI.
 * Les API ne donnent que des identifiants. Nombre d'appels borné. Tout est lu avant d'écrire : la
 * moindre erreur lève AiException.
 *
 * @phpstan-import-type AiCost from AiProvider
 */
final class AiCostReader
{
    public const MAX_CALLS = 300;

    private int $calls = 0;

    public function __construct(
        private readonly AiProvider $provider,
        private readonly AiTransport $transport,
        private readonly string $secret,
    ) {
        if ($secret === '') {
            throw new AiException(AiException::R_KEY);
        }
    }

    /**
     * @param string $start Premier jour lu (inclus, AAAA-MM-JJ, UTC).
     * @param string $end   Jour de fin (exclu).
     * @param string $scope Distingue deux organisations quand l'API ne donne pas le projet.
     * @return array{rows: list<array<string, string>>, rejected: int, without_key: int}
     *     rows : coûts nuls compris (un montant corrigé peut devenir nul) ; without_key : lignes que le
     *     fournisseur ne rattache à aucune clé d'API.
     */
    public function read(string $start, string $end, string $scope): array
    {
        $totals = [];
        $rejected = 0;
        foreach ($this->provider->windows($start, $end) as [$from, $to]) {
            foreach ($this->pages($this->provider->parameters($from, $to)) as $answer) {
                foreach ($this->provider->costs($answer) as $cost) {
                    if ($cost === null || !self::isValid($cost)) {
                        $rejected++;
                        continue;
                    }
                    // Un même modèle a plusieurs montants (entrée, sortie, cache) : cumulés.
                    $id = implode('|', [
                        $cost['date'], $cost['project'] === '' ? 'account-' . $scope : $cost['project'],
                        $cost['model'], $cost['api_key'], $cost['currency'],
                    ]);
                    $cost['amount'] += $totals[$id]['amount'] ?? 0.0;
                    $totals[$id] = $cost;
                }
            }
        }
        $rows = [];
        $withoutKey = 0;
        foreach ($totals as $id => $cost) {
            $amount = CsvCostParser::parseAmount(sprintf('%.6F', $cost['amount']));
            if ($amount === null) {
                $rejected++;
                continue;
            }
            $withoutKey += $cost['api_key'] === '' ? 1 : 0;
            $rows[] = $this->row($cost, $amount, (string) $id);
        }

        return ['rows' => $rows, 'rejected' => $rejected, 'without_key' => $withoutKey];
    }

    /**
     * Objets d'une liste de la réponse.
     *
     * @param array<mixed> $answer
     * @return list<array<mixed>>
     */
    public static function items(array $answer, string $field): array
    {
        $items = $answer[$field] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items !== array_filter($items, 'is_array')) {
            throw new AiException(AiException::R_RESPONSE, $field);
        }

        return $items;
    }

    /**
     * Pages d'une demande, par has_more et next_page (mêmes noms chez les deux fournisseurs).
     *
     * @return \Generator<int, array<mixed>>
     */
    private function pages(string $query): \Generator
    {
        $page = '';
        do {
            if (++$this->calls > self::MAX_CALLS) {
                throw new AiException(AiException::R_TOO_MUCH);
            }
            [$status, $body] = $this->transport->get(
                $this->provider->url() . '?' . $query . ($page === '' ? '' : '&page=' . rawurlencode($page)),
                $this->provider->headers($this->secret)
            );
            if ($status !== 200) {
                throw AiException::fromStatus($status);
            }
            $answer = json_decode($body, true, 64);
            if (!is_array($answer)) {
                throw new AiException(AiException::R_RESPONSE, 'json');
            }
            yield $answer;
            $page = ($answer['has_more'] ?? false) === true ? (string) ($answer['next_page'] ?? '') : '';
        } while ($page !== '');
    }

    /**
     * @param AiCost $cost
     */
    private static function isValid(array $cost): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $cost['date']) === 1
            && preg_match('/^[A-Z]{3}$/', $cost['currency']) === 1;
    }

    /**
     * @param AiCost $cost
     * @return array<string, string>
     */
    private function row(array $cost, string $amount, string $id): array
    {
        $tags = array_filter(
            ['project' => $cost['project'], 'model' => $cost['model'], 'api_key_id' => $cost['api_key']],
            static fn (string $value): bool => $value !== ''
        );

        return [
            'usage_date'  => $cost['date'],
            'usage_month' => substr($cost['date'], 0, 7),
            'provider'    => $this->provider->key(),
            'account'     => CsvCostParser::clean($cost['project']),
            'service'     => CsvCostParser::clean($cost['model']),
            'resource'    => CsvCostParser::clean($cost['api_key'] === '' ? $cost['project'] : $cost['api_key']),
            'cost'        => $amount,
            'currency'    => $cost['currency'],
            'tags'        => CsvCostParser::parseTags((string) json_encode($tags)),
            // Même clé d'une lecture à l'autre : un jour déjà importé n'est jamais recréé.
            'source_key'  => hash('sha256', $this->provider->key() . '|' . $id),
        ];
    }
}
