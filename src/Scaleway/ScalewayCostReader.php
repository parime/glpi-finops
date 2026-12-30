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

namespace GlpiPlugin\Finops\Scaleway;

use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Ai\AiTransport;
use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Consommation mensuelle d'une organisation Scaleway, par projet et catégorie de produit :
 * GET /billing/v2beta1/consumptions, en lecture seule, avec l'en-tête X-Auth-Token.
 * Documentation officielle suivie :
 * - https://www.scaleway.com/en/developers/api/billing
 * - https://www.scaleway.com/en/docs/billing/billing-management/retrieve-monthly-consumption/
 * - champs : https://github.com/scaleway/scaleway-sdk-go/blob/master/api/billing/v2beta1/billing_sdk.go
 * - montant (units entiers + nanos) : https://github.com/scaleway/scaleway-sdk-go/blob/master/scw/custom_types.go
 * - droit BillingReadOnly : https://www.scaleway.com/en/docs/iam/policies-permissions/permission-sets/
 *
 * L'API donne un cumul par mois (billing_period), sans détail par jour : une ligne par mois, projet,
 * catégorie et devise, datée du dernier jour du mois ou, pour le mois en cours, du jour de la dernière
 * mise à jour annoncée (updated_at). Les remises ne sont données qu'en total, sans projet : elles ne
 * sont pas importées, ni les taxes. L'API FinOps (charges), en bêta, n'est pas lue : Scaleway indique que ses montants
 * peuvent différer de la facture.
 * Tout est lu avant d'écrire : la moindre erreur lève ScalewayException.
 */
final class ScalewayCostReader
{
    public const PROVIDER = 'scaleway';
    public const URL = 'https://api.scaleway.com/billing/v2beta1/consumptions';
    /** Taille de page maximale de l'API. */
    public const PAGE_SIZE = 100;
    public const MAX_CALLS = 300;

    private int $calls = 0;

    public function __construct(
        private readonly AiTransport $transport,
        private readonly string $organization,
        private readonly string $secret,
    ) {
        if ($secret === '') {
            throw new ScalewayException(ScalewayException::R_KEY);
        }
    }

    /** Vérifie la clé et l'organisation par une seule demande d'une ligne, sans rien garder. */
    public function test(string $month): void
    {
        $this->page($month, 1, 1);
    }

    /**
     * @param int    $months Nombre de mois, le mois en cours compris.
     * @param string $today  Jour courant (AAAA-MM-JJ, UTC).
     * @return array{rows: list<array<string, string>>, rejected: int} Coûts nuls compris : un montant
     *     corrigé peut devenir nul.
     */
    public function read(int $months, string $today): array
    {
        $rows = [];
        $rejected = 0;
        $current = substr($today, 0, 7);
        for ($back = $months - 1; $back >= 0; $back--) {
            $month = gmdate('Y-m', (int) strtotime($current . '-01T00:00:00Z -' . $back . ' months'));
            $read = $this->month($month, $month === $current ? $today : '');
            array_push($rows, ...$read['rows']);
            $rejected += $read['rejected'];
        }

        return ['rows' => $rows, 'rejected' => $rejected];
    }

    /**
     * @param string $today Jour courant si le mois est en cours, sinon vide.
     * @return array{rows: list<array<string, string>>, rejected: int}
     */
    private function month(string $month, string $today): array
    {
        $totals = [];
        $rejected = 0;
        $seen = 0;
        $page = 0;
        $updated = '';
        do {
            $answer = $this->page($month, ++$page, self::PAGE_SIZE);
            $updated = max($updated, substr((string) ($answer['updated_at'] ?? ''), 0, 10));
            foreach ($answer['consumptions'] as $item) {
                $amount = self::amount($item['value'] ?? null);
                $currency = (string) ($item['value']['currency_code'] ?? '');
                if ($amount === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                    $rejected++;
                    continue;
                }
                $project = (string) ($item['project_id'] ?? '');
                $category = (string) ($item['category_name'] ?? '');
                $id = implode('|', [$this->organization, $month, $project, $category, $currency]);
                $totals[$id] = [
                    'project'  => $project,
                    'name'     => (string) ($item['project_name'] ?? ''),
                    'category' => $category,
                    'currency' => $currency,
                    'amount'   => $amount + ($totals[$id]['amount'] ?? 0.0),
                ];
            }
            $seen += count($answer['consumptions']);
        } while ($answer['consumptions'] !== [] && $seen < $answer['total_count']);

        $date = gmdate('Y-m-t', (int) strtotime($month . '-01T00:00:00Z'));
        if ($today !== '') {
            $date = str_starts_with($updated, $month . '-') && $updated <= $today ? $updated : $today;
        }
        $rows = [];
        foreach ($totals as $id => $total) {
            $cost = CsvCostParser::parseAmount(sprintf('%.6F', $total['amount']));
            if ($cost === null) {
                $rejected++;
                continue;
            }
            $rows[] = self::row($total, $cost, $date, (string) $id);
        }

        return ['rows' => $rows, 'rejected' => $rejected];
    }

    /**
     * Une page, dans un ordre stable d'une page à l'autre.
     *
     * @return array{consumptions: list<array<mixed>>, total_count: int, updated_at?: mixed, ...}
     */
    private function page(string $month, int $page, int $size): array
    {
        if (++$this->calls > self::MAX_CALLS) {
            throw new ScalewayException(ScalewayException::R_TOO_MUCH);
        }
        $query = http_build_query([
            'organization_id' => $this->organization,
            'billing_period'  => $month,
            'order_by'        => 'category_name_asc',
            'page'            => $page,
            'page_size'       => $size,
        ]);
        try {
            [$status, $body] = $this->transport->get(
                self::URL . '?' . $query,
                ['Accept' => 'application/json', 'X-Auth-Token' => $this->secret]
            );
        } catch (AiException $e) {
            // Transport commun : seuls ses motifs réseau et adresse refusée arrivent ici, de même nom.
            throw new ScalewayException($e->reason);
        }
        if ($status !== 200) {
            throw ScalewayException::fromStatus($status);
        }
        $answer = json_decode($body, true, 64);
        $items = is_array($answer) ? $answer['consumptions'] ?? null : null;
        if (
            !is_array($items) || !array_is_list($items) || $items !== array_filter($items, 'is_array')
            || !is_int($answer['total_count'] ?? null)
        ) {
            throw new ScalewayException(ScalewayException::R_RESPONSE, 'consumptions');
        }

        return $answer;
    }

    /** Montant « units » + « nanos » (milliardièmes, de même signe) ; null s'il est illisible. */
    private static function amount(mixed $money): ?float
    {
        $units = is_array($money) ? $money['units'] ?? null : null;
        $nanos = is_array($money) ? $money['nanos'] ?? 0 : null;

        return is_int($units) && is_int($nanos) ? $units + $nanos / 1e9 : null;
    }

    /**
     * @param array{project: string, name: string, category: string, currency: string, amount: float} $total
     * @return array<string, string>
     */
    private static function row(array $total, string $cost, string $date, string $id): array
    {
        $tags = array_filter(
            ['project' => $total['name'], 'project_id' => $total['project'], 'category' => $total['category']],
            static fn (string $value): bool => $value !== ''
        );

        return [
            'usage_date'  => $date,
            'usage_month' => substr($date, 0, 7),
            'provider'    => self::PROVIDER,
            'account'     => CsvCostParser::clean($total['name'] === '' ? $total['project'] : $total['name']),
            'service'     => CsvCostParser::clean($total['category']),
            // Le projet, à rattacher à une application de GLPI : son identifiant survit à un renommage.
            'resource'    => CsvCostParser::clean($total['project']),
            'cost'        => $cost,
            'currency'    => $total['currency'],
            'tags'        => CsvCostParser::parseTags((string) json_encode($tags)),
            // Sans le jour : relire le mois en cours corrige la même ligne.
            'source_key'  => hash('sha256', self::PROVIDER . '|' . $id),
        ];
    }
}
