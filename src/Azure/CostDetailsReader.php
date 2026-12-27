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

namespace GlpiPlugin\Finops\Azure;

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Lit les coûts détaillés d'un abonnement Azure, un rapport Cost Details par mois terminé, et les
 * ramène aux lignes communes de l'import CSV : le rapport a les colonnes de l'export « Cost and
 * usage details » déjà lu par Import\AzureCostFormat (même page de documentation pour les fichiers
 * exportés et pour l'API :
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields).
 *
 * Déroulé, d'après
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/get-small-usage-datasets-on-demand :
 * - un rapport couvre un mois au plus, et 13 mois d'historique au plus : un appel par mois, du
 *   premier au dernier jour (exemple « 2025-07-01 » à « 2025-07-31 » de la documentation) ;
 * - mode asynchrone : la demande répond 202 avec Location et Retry-After ; le suivi attend la durée
 *   de Retry-After entre deux appels. Au-delà du temps d'attente permis pour une lecture, l'adresse
 *   de suivi est rendue (« pending ») pour reprendre plus tard sans redemander le rapport ;
 * - rapport prêt : statut Completed et liste de parties (manifest.blobs) à télécharger, NoDataFound
 *   pour un mois sans coût, Failed pour un rapport en échec ;
 * - le rapport peut être partagé en plusieurs fichiers CSV (blobCount) : tous sont lus.
 *
 * Seules les lignes datées du mois demandé sont gardées. La clé de chaque ligne ne dépend que de son
 * contenu et de son rang parmi les lignes identiques du mois, comme pour un fichier importé.
 */
final class CostDetailsReader
{
    /** Parties de rapport lues au plus pour un mois. */
    public const MAX_BLOBS = 50;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /**
     * @param \Closure(int): void|null $sleep Attente en secondes (remplacée dans les tests).
     * @param int $maxWait Secondes d'attente permises pour toute la lecture.
     * @param int $maxBytes Taille maximale d'un rapport mensuel (toutes parties comprises).
     * @param string $currency Devise d'une ligne sans devise (réglage du plugin).
     */
    public function __construct(
        private readonly CostDetailsClient $client,
        private readonly string $metric,
        ?\Closure $sleep = null,
        private readonly int $maxWait = 25,
        private readonly int $maxBytes = 33554432,
        private readonly string $currency = 'EUR'
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Premier et dernier jour d'un mois (AAAA-MM).
     *
     * @return array{0: string, 1: string}
     */
    public static function bounds(string $month): array
    {
        $first = $month . '-01';

        return [$first, date('Y-m-t', (int) strtotime($first))];
    }

    /**
     * Lit les mois dans l'ordre. S'arrête au premier mois dont le rapport n'est pas encore prêt
     * dans le temps d'attente permis, ou quand le nombre d'appels permis est atteint.
     *
     * @param list<string> $months Mois à lire (AAAA-MM), dans l'ordre.
     * @param array{month: string, location: string}|null $pending Rapport déjà demandé à reprendre.
     * @return array{months: array<string, list<array<string, string>>>, rejected: int,
     *     pending: array{month: string, location: string, retry: int}|null, stopped: bool}
     *     months : lignes de chaque mois lu entièrement ; stopped : arrêt au nombre d'appels permis.
     */
    public function read(array $months, ?array $pending = null): array
    {
        $done = [];
        $rejected = 0;
        $waited = 0;
        foreach ($months as $month) {
            $location = $pending !== null && $pending['month'] === $month ? $pending['location'] : '';
            try {
                if ($location !== '') {
                    $answer = $this->client->poll($location);
                } else {
                    [$start, $end] = self::bounds($month);
                    $answer = $this->client->generate($start, $end, $this->metric);
                }
                while ($answer['state'] === 'pending') {
                    $location = $answer['location'];
                    if ($waited + $answer['retry'] > $this->maxWait) {
                        return [
                            'months'   => $done,
                            'rejected' => $rejected,
                            'pending'  => ['month' => $month, 'location' => $location, 'retry' => $answer['retry']],
                            'stopped'  => false,
                        ];
                    }
                    ($this->sleep)($answer['retry']);
                    $waited += $answer['retry'];
                    $answer = $this->client->poll($location);
                }
                [$rows, $bad] = $answer['state'] === 'empty' ? [[], 0] : $this->rows($month, $answer['result']);
            } catch (AzureException $e) {
                if ($e->reason !== AzureException::R_TOO_MUCH) {
                    throw $e;
                }

                return [
                    'months'   => $done,
                    'rejected' => $rejected,
                    'pending'  => $location === '' ? null : ['month' => $month, 'location' => $location, 'retry' => 0],
                    'stopped'  => true,
                ];
            }
            $done[$month] = $rows;
            $rejected += $bad;
        }

        return ['months' => $done, 'rejected' => $rejected, 'pending' => null, 'stopped' => false];
    }

    /**
     * Lignes d'un rapport prêt.
     *
     * @param array<string, mixed> $result Réponse du suivi (CostDetailsOperationResults).
     * @return array{0: list<array<string, string>>, 1: int} Lignes et lignes rejetées.
     */
    private function rows(string $month, array $result): array
    {
        $status = $result['status'] ?? null;
        if ($status === 'NoDataFound') {
            return [[], 0];
        }
        if ($status === 'Failed') {
            throw new AzureException(AzureException::R_FAILED);
        }
        $manifest = $result['manifest'] ?? null;
        if ($status !== 'Completed' || !is_array($manifest)) {
            throw new AzureException(AzureException::R_RESPONSE, 'status');
        }
        if (
            strcasecmp((string) ($manifest['dataFormat'] ?? 'Csv'), 'Csv') !== 0
            || ($manifest['compressData'] ?? false) !== false
        ) {
            throw new AzureException(AzureException::R_RESPONSE, 'manifest');
        }
        $blobs = $manifest['blobs'] ?? [];
        if (!is_array($blobs) || !array_is_list($blobs) || count($blobs) > self::MAX_BLOBS) {
            throw new AzureException(AzureException::R_RESPONSE, 'blobs');
        }
        $total = $manifest['byteCount'] ?? 0;
        if (is_int($total) && $total > $this->maxBytes) {
            throw new AzureException(AzureException::R_TOO_LARGE);
        }
        $rows = [];
        $rejected = 0;
        $used = 0;
        $occurrences = [];
        foreach ($blobs as $blob) {
            $link = is_array($blob) ? ($blob['blobLink'] ?? null) : null;
            if (!is_string($link)) {
                throw new AzureException(AzureException::R_RESPONSE, 'blobLink');
            }
            $remaining = $this->maxBytes - $used;
            if ($remaining <= 0) {
                throw new AzureException(AzureException::R_TOO_LARGE);
            }
            $content = $this->client->download($link, $remaining);
            $used += strlen($content);
            $parsed = (new CsvCostParser($this->currency, $remaining))->parseString($content, $month);
            if ($parsed['fatal'] === CsvCostParser::E_EMPTY) {
                continue;
            }
            if ($parsed['fatal'] !== null) {
                $tooLarge = $parsed['fatal'] === CsvCostParser::E_TOO_LARGE;
                throw new AzureException(
                    $tooLarge ? AzureException::R_TOO_LARGE : AzureException::R_RESPONSE,
                    'csv ' . $parsed['fatal']
                );
            }
            if ($parsed['format'] !== CsvCostParser::FORMAT_AZURE) {
                throw new AzureException(AzureException::R_RESPONSE, 'csv columns');
            }
            $rejected += $parsed['rejected'];
            foreach ($parsed['rows'] as $row) {
                if ($row['usage_month'] !== $month) {
                    $rejected++;
                    continue;
                }
                unset($row['source_key'], $row['line']);
                // Même clé qu'une ligne d'un fichier importé de même contenu (CsvCostParser).
                $base = hash('sha256', implode("\x1F", $row));
                $occurrences[$base] = ($occurrences[$base] ?? 0) + 1;
                $row['source_key'] = hash('sha256', $base . '#' . $occurrences[$base]);
                $rows[] = $row;
            }
        }

        return [$rows, $rejected];
    }
}
