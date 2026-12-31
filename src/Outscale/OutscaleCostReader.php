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

namespace GlpiPlugin\Finops\Outscale;

use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CeTransport;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Consommation mensuelle d'un compte OUTSCALE, par ressource et type de consommation : action
 * ReadConsumptionAccount, en lecture seule. Documentation officielle suivie :
 * - schéma OpenAPI 1.43.3 : https://github.com/outscale/osc-api/blob/master/outscale.yaml
 * - https://docs.outscale.com/en/userguide/Getting-Information-About-Your-Resource-Consumption.html
 * - régions et adresses : https://docs.outscale.com/en/userguide/API-Endpoints-Reference.html
 * - erreurs : https://docs.outscale.com/api-errors.html
 *
 * FromDate est comprise et ToDate exclue. Un appel donne le total de sa période, sans détail par jour :
 * une ligne par mois, datée du dernier jour lu. Price est le prix total de la période et Currency sa
 * monnaie, donnés avec ShowPrice. Sans l'un ou l'autre, aucun coût n'est calculé ni supposé.
 * Tout est lu avant d'écrire : la moindre erreur lève OutscaleException.
 */
final class OutscaleCostReader
{
    public const PROVIDER = 'outscale';
    public const REGIONS = ['eu-west-2', 'cloudgouv-eu-west-1', 'us-east-2', 'us-west-1', 'ap-northeast-1'];
    /** Jours retirés au plus quand OUTSCALE n'a pas encore calculé les derniers (codes 3005 et 3023). */
    public const MAX_STEPS_BACK = 3;
    /** Champs qui distinguent deux lignes d'un même mois. */
    private const IDENTITY = ['AccountId', 'Service', 'Category', 'Operation', 'Type', 'SubregionName', 'ResourceId'];
    private const TAGS = ['Category' => 'category', 'Operation' => 'operation', 'Type' => 'type',
        'SubregionName' => 'subregion', 'Title' => 'title'];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(
        private readonly CeTransport $transport,
        private readonly string $region,
        private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey,
        private readonly bool $linkedAccounts = false,
        ?\Closure $clock = null
    ) {
        if ($accessKey === '' || $secretKey === '' || !in_array($region, self::REGIONS, true)) {
            throw new OutscaleException(OutscaleException::R_KEYS);
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function url(string $region): string
    {
        return 'https://api.' . $region . '.outscale.com/api/v1/ReadConsumptionAccount';
    }

    private static function addDays(string $day, int $days): string
    {
        return gmdate('Y-m-d', (int) strtotime($day . 'T00:00:00Z ' . sprintf('%+d', $days) . ' days'));
    }

    /** Vérifie la clé et son droit en demandant la journée d'hier, sans rien garder. */
    public function test(string $today): void
    {
        try {
            $this->call(self::addDays($today, -1), $today);
        } catch (OutscaleException $e) {
            // Journée pas encore calculée : la clé et la demande sont acceptées.
            if ($e->reason !== OutscaleException::R_NOT_READY) {
                throw $e;
            }
        }
    }

    /**
     * @param int    $months Nombre de mois, celui d'hier compris (le jour en cours n'est jamais lu).
     * @param string $today  Jour courant (AAAA-MM-JJ, UTC).
     * @return array{rows: list<array<string, string>>, rejected: int, until: string} Coûts nuls compris :
     *     un montant corrigé peut devenir nul. « until » : dernier jour lu.
     */
    public function read(int $months, string $today): array
    {
        $rows = [];
        $rejected = 0;
        $until = '';
        $last = substr(self::addDays($today, -1), 0, 7);
        for ($back = $months - 1; $back >= 0; $back--) {
            $from = gmdate('Y-m-d', (int) strtotime($last . '-01T00:00:00Z -' . $back . ' months'));
            $next = gmdate('Y-m-d', (int) strtotime($from . 'T00:00:00Z +1 month'));
            try {
                [$answer, $to] = $this->period($from, min($next, $today));
            } catch (OutscaleException $e) {
                if ($e->reason === OutscaleException::R_NOT_READY && $back === 0 && $until !== '') {
                    // Début de mois pas encore calculé : les mois précédents sont gardés.
                    break;
                }
                throw $e;
            }
            $until = self::addDays($to, -1);
            $read = $this->rows($answer, $until);
            array_push($rows, ...$read['rows']);
            $rejected += $read['rejected'];
        }

        return ['rows' => $rows, 'rejected' => $rejected, 'until' => $until];
    }

    /**
     * Réponse et fin (exclue) de la période vraiment lue.
     *
     * @return array{0: array{entries: list<array<mixed>>, currency: string}, 1: string}
     */
    private function period(string $from, string $to): array
    {
        for ($step = 0; $step <= self::MAX_STEPS_BACK && $to > $from; $step++) {
            try {
                return [$this->call($from, $to), $to];
            } catch (OutscaleException $e) {
                if ($e->reason !== OutscaleException::R_NOT_READY) {
                    throw $e;
                }
                $to = self::addDays($to, -1);
            }
        }
        throw new OutscaleException(OutscaleException::R_NOT_READY);
    }

    /**
     * @return array{entries: list<array<mixed>>, currency: string}
     */
    private function call(string $from, string $to): array
    {
        $url = self::url($this->region);
        $body = (string) json_encode([
            'FromDate'            => $from,
            'ToDate'              => $to,
            'Overall'             => $this->linkedAccounts,
            'ShowPrice'           => true,
            'ShowResourceDetails' => true,
        ]);
        $headers = OscSignature::sign(
            $url,
            ['Content-Type' => 'application/json; charset=utf-8'],
            $body,
            $this->accessKey,
            $this->secretKey,
            $this->region,
            ($this->clock)()
        );
        try {
            [$status, $content] = $this->transport->post($url, $headers, $body);
        } catch (AwsException $e) {
            // Transport commun : seuls ses motifs réseau et adresse refusée arrivent ici, de même nom.
            throw new OutscaleException($e->reason);
        }
        if ($status !== 200) {
            throw OutscaleException::fromResponse($status, $content);
        }
        $answer = json_decode($content, true, 64);
        $entries = is_array($answer) ? $answer['ConsumptionEntries'] ?? null : null;
        if (!is_array($entries) || !array_is_list($entries) || $entries !== array_filter($entries, 'is_array')) {
            throw new OutscaleException(OutscaleException::R_RESPONSE, 'ConsumptionEntries');
        }

        return ['entries' => $entries, 'currency' => self::text($answer, 'Currency')];
    }

    /**
     * @param array{entries: list<array<mixed>>, currency: string} $answer
     * @return array{rows: list<array<string, string>>, rejected: int}
     */
    private function rows(array $answer, string $date): array
    {
        $totals = [];
        $priced = 0;
        foreach ($answer['entries'] as $entry) {
            $price = $entry['Price'] ?? null;
            if (!is_int($price) && !is_float($price)) {
                continue;
            }
            $priced++;
            $identity = array_map(static fn (string $field): string => self::text($entry, $field), self::IDENTITY);
            $id = implode('|', [$this->region, substr($date, 0, 7), ...$identity, $answer['currency']]);
            $totals[$id] = ['entry' => $entry, 'price' => $price + ($totals[$id]['price'] ?? 0.0)];
        }
        if ($priced === 0 && $answer['entries'] !== []) {
            throw new OutscaleException(OutscaleException::R_PRICE);
        }
        if ($priced > 0 && preg_match('/^[A-Z]{3}$/D', $answer['currency']) !== 1) {
            throw new OutscaleException(OutscaleException::R_CURRENCY);
        }
        $rejected = count($answer['entries']) - $priced;
        $rows = [];
        foreach ($totals as $id => $total) {
            $cost = CsvCostParser::parseAmount(sprintf('%.6F', $total['price']));
            if ($cost === null) {
                $rejected++;
                continue;
            }
            $rows[] = $this->row($total['entry'], $cost, $answer['currency'], $date, (string) $id);
        }

        return ['rows' => $rows, 'rejected' => $rejected];
    }

    /**
     * @param array<mixed> $entry
     * @return array<string, string>
     */
    private function row(array $entry, string $cost, string $currency, string $date, string $id): array
    {
        $tags = ['region' => $this->region];
        foreach (self::TAGS as $field => $tag) {
            $tags[$tag] = self::text($entry, $field);
        }
        $tags = array_filter($tags, static fn (string $value): bool => $value !== '');

        return [
            'usage_date'  => $date,
            'usage_month' => substr($date, 0, 7),
            'provider'    => self::PROVIDER,
            'account'     => CsvCostParser::clean(self::text($entry, 'AccountId')),
            'service'     => CsvCostParser::clean(self::text($entry, 'Service')),
            'resource'    => CsvCostParser::clean(self::text($entry, 'ResourceId')),
            'cost'        => $cost,
            'currency'    => $currency,
            'tags'        => CsvCostParser::parseTags((string) json_encode($tags)),
            // Sans le jour : relire le mois en cours corrige la même ligne.
            'source_key'  => hash('sha256', self::PROVIDER . '|' . $id),
        ];
    }

    /**
     * @param array<mixed> $values
     */
    private static function text(array $values, string $field): string
    {
        return is_scalar($values[$field] ?? null) ? trim((string) $values[$field]) : '';
    }
}
