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

namespace GlpiPlugin\Finops\Aws;

use GlpiPlugin\Finops\Import\AwsCurFormat;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Lit les coûts quotidiens d'AWS par GetCostAndUsage et les ramène aux lignes communes de l'import
 * CSV, avec le même fournisseur « aws » que le fichier CUR (Import\AwsCurFormat) : les lignes
 * arrivent au même endroit.
 *
 * Requête (référence officielle
 * https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_GetCostAndUsage.html) :
 * - TimePeriod : début inclus, fin exclue (AAAA-MM-JJ, type DateInterval) ;
 * - Granularity DAILY ; Metrics UnblendedCost, le coût non mixé déjà importé du CUR ;
 * - GroupBy DIMENSION LINKED_ACCOUNT puis SERVICE (deux regroupements au plus) : Keys de chaque
 *   groupe = [compte, service] ;
 * - pages suivantes par NextPageToken, chacune facturée : le client borne leur nombre.
 *
 * Réponse : ResultsByTime[] (TimePeriod, Estimated, Groups[].Keys, Groups[].Metrics.UnblendedCost
 * {Amount, Unit}). Une période estimée (Estimated vrai, type ResultByTime) n'est pas importée : son
 * montant peut encore changer, et la ligne importée ne serait jamais corrigée. Elle sera lue
 * quand AWS la donnera définitive.
 *
 * Tout est lu avant d'écrire : la moindre erreur lève AwsException.
 */
final class CostExplorerReader
{
    public const PROVIDER = AwsCurFormat::PROVIDER;
    public const METRIC = 'UnblendedCost';
    public const GROUP_BY = ['LINKED_ACCOUNT', 'SERVICE'];

    public function __construct(private readonly CostExplorerClient $client)
    {
    }

    /**
     * Requête GetCostAndUsage d'une période (sans jeton de page).
     *
     * @return array<string, mixed>
     */
    public static function request(string $start, string $end): array
    {
        return [
            'TimePeriod'  => ['Start' => $start, 'End' => $end],
            'Granularity' => 'DAILY',
            'Metrics'     => [self::METRIC],
            'GroupBy'     => array_map(
                static fn (string $key): array => ['Type' => 'DIMENSION', 'Key' => $key],
                self::GROUP_BY
            ),
        ];
    }

    /**
     * @param string $start Premier jour lu (inclus, AAAA-MM-JJ).
     * @param string $end   Jour de fin (exclu, AAAA-MM-JJ).
     * @return array{rows: list<array<string, string>>, rejected: int, estimated: int, final_until: string}
     *     final_until : fin (exclue) des jours définitifs lus d'un seul tenant depuis $start ($start
     *     si le premier jour est encore estimé).
     */
    public function read(string $start, string $end): array
    {
        $rows = [];
        $rejected = 0;
        /** @var array<string, array{end: string, estimated: bool}> $periods */
        $periods = [];
        $token = '';
        do {
            $request = self::request($start, $end) + ($token === '' ? [] : ['NextPageToken' => $token]);
            $answer = $this->client->getCostAndUsage($request);
            $results = $answer['ResultsByTime'] ?? [];
            if (!is_array($results) || !array_is_list($results)) {
                throw new AwsException(AwsException::R_RESPONSE, 'ResultsByTime');
            }
            foreach ($results as $result) {
                $from = is_array($result) ? self::day($result['TimePeriod']['Start'] ?? null) : '';
                $to = is_array($result) ? self::day($result['TimePeriod']['End'] ?? null) : '';
                if ($from === '' || $to === '') {
                    $rejected++;
                    continue;
                }
                $estimated = ($result['Estimated'] ?? false) === true;
                $periods[$from] = [
                    'end'       => $to,
                    'estimated' => $estimated || ($periods[$from]['estimated'] ?? false),
                ];
                if ($estimated) {
                    continue;
                }
                foreach (is_array($result['Groups'] ?? null) ? $result['Groups'] : [] as $group) {
                    $row = is_array($group) ? self::row($from, $group) : null;
                    if ($row === null) {
                        $rejected++;
                    } elseif ($row !== []) {
                        $rows[] = $row;
                    }
                }
            }
            $next = $answer['NextPageToken'] ?? '';
            $token = is_string($next) ? $next : '';
        } while ($token !== '');

        // Lignes d'une période devenue estimée sur une autre page : écartées elles aussi.
        $rows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => !($periods[$row['usage_date']]['estimated'] ?? false)
        ));
        ksort($periods, SORT_STRING);
        $finalUntil = $start;
        foreach ($periods as $from => $period) {
            if ($from !== $finalUntil || $period['estimated']) {
                break;
            }
            $finalUntil = $period['end'];
        }

        return [
            'rows'        => $rows,
            'rejected'    => $rejected,
            'estimated'   => count(array_filter($periods, static fn (array $p): bool => $p['estimated'])),
            'final_until' => $finalUntil,
        ];
    }

    /**
     * Ligne commune d'un groupe ; [] pour un coût nul (rien à importer), null si illisible.
     *
     * @param array<mixed> $group
     * @return array<string, string>|null
     */
    private static function row(string $date, array $group): ?array
    {
        $keys = $group['Keys'] ?? null;
        $metric = $group['Metrics'][self::METRIC] ?? null;
        if (!is_array($keys) || count($keys) !== 2 || !is_array($metric)) {
            return null;
        }
        [$account, $service] = array_map(static fn (mixed $key): string => CsvCostParser::clean((string) $key), $keys);
        $amount = $metric['Amount'] ?? null;
        $cost = is_string($amount) && is_numeric($amount)
            ? CsvCostParser::parseAmount(sprintf('%.6F', (float) $amount))
            : null;
        $currency = strtoupper((string) ($metric['Unit'] ?? ''));
        if ($cost === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1 || $service === '') {
            return null;
        }
        if ((float) $cost === 0.0) {
            return [];
        }

        return [
            'usage_date'  => $date,
            'usage_month' => substr($date, 0, 7),
            'provider'    => self::PROVIDER,
            'account'     => $account,
            'service'     => $service,
            'resource'    => '',
            'cost'        => $cost,
            'currency'    => $currency,
            'tags'        => '',
            // Même clé d'une lecture à l'autre : un jour déjà importé n'est jamais recréé.
            'source_key'  => hash('sha256', 'aws-ce|' . $account . '|' . $service . '|' . $date),
        ];
    }

    /**
     * Jour d'une borne de DateInterval (motif publié : AAAA-MM-JJ, suivi ou non de THH:MM:SSZ) ;
     * '' si la valeur ne suit pas ce motif.
     */
    private static function day(mixed $value): string
    {
        return is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})(T\d{2}:\d{2}:\d{2}Z)?$/', $value, $m) === 1
            ? $m[1]
            : '';
    }
}
