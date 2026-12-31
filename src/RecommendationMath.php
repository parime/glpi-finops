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

namespace GlpiPlugin\Finops;

/**
 * Calculs sans base de données des recommandations d'économies des fournisseurs (issue #132) :
 * montants, devises, dates, état affiché et totaux par devise (jamais additionnés entre devises).
 */
final class RecommendationMath
{
    /** Suivi dans GLPI : à étudier, retenue, écartée (avec motif). */
    public const STATUS_REVIEW = 'review';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DISMISSED = 'dismissed';
    public const STATUSES = [self::STATUS_REVIEW, self::STATUS_ACCEPTED, self::STATUS_DISMISSED];

    /** États affichés, calculés : les trois statuts, plus « réalisée » et « plus proposée ». */
    public const STATE_ACHIEVED = 'achieved';
    public const STATE_GONE = 'gone';
    public const STATES = [
        self::STATUS_REVIEW, self::STATUS_ACCEPTED, self::STATE_ACHIEVED, self::STATUS_DISMISSED, self::STATE_GONE,
    ];

    /** Statut Azure Advisor d'une recommandation terminée (énumération RecommendationStatus). */
    public const PROVIDER_COMPLETED = 'Completed';
    /** Même chose chez Google Cloud (RecommendationStateInfo.State). */
    public const PROVIDER_SUCCEEDED = 'SUCCEEDED';

    /** Montant le plus grand accepté (colonne decimal(20,4)). */
    private const MAX_AMOUNT = 1.0e15;

    /**
     * Montant d'une réponse JSON (nombre, ou texte numérique comme dans les extendedProperties
     * d'Azure Advisor) en texte à quatre décimales ; '' s'il est absent, négatif ou invalide.
     */
    public static function amount(mixed $value): string
    {
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^\d{1,15}(\.\d+)?$/', $value) !== 1) {
                return '';
            }
            $value = (float) $value;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            return '';
        }
        $value = (float) $value;
        if ($value < 0 || $value >= self::MAX_AMOUNT) {
            return '';
        }

        return number_format($value, 4, '.', '');
    }

    /** Économie annuelle ramenée au mois (texte à quatre décimales), '' si invalide. */
    public static function monthlyFromAnnual(mixed $annual): string
    {
        $amount = self::amount($annual);

        return $amount === '' ? '' : number_format((float) $amount / 12, 4, '.', '');
    }

    /** Code de devise ISO 4217 (trois lettres), en majuscules ; '' sinon. */
    public static function currency(mixed $value): string
    {
        $value = is_string($value) ? strtoupper(trim($value)) : '';

        return preg_match('/^[A-Z]{3}$/', $value) === 1 ? $value : '';
    }

    /** Date ISO 8601 (Azure) ou nombre de secondes depuis 1970 (AWS) en AAAA-MM-JJ HH:MM:SS UTC. */
    public static function timestamp(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $seconds = (int) $value;

            return $seconds > 0 && $seconds < 4102444800 ? gmdate('Y-m-d H:i:s', $seconds) : '';
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $value) !== 1) {
            return '';
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return '';
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Texte d'une réponse, sans caractères de contrôle, borné à $max caractères. */
    public static function text(mixed $value, int $max = 255): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));

        return mb_substr($value, 0, $max);
    }

    /**
     * Couleur du badge d'un niveau : pour AWS c'est l'effort de mise en oeuvre (implementationEffort :
     * VeryLow, Low, Medium, High, VeryHigh), faible = vert ; pour Azure c'est l'impact (impact : High,
     * Medium, Low), fort = vert ; pour Google Cloud c'est la priorité (P1 à P4). Valeur inconnue : gris.
     */
    public static function levelKind(string $provider, string $level): string
    {
        $kinds = $provider === 'aws'
            ? ['VeryLow' => 'ok', 'Low' => 'ok', 'Medium' => 'warning', 'High' => 'danger', 'VeryHigh' => 'danger']
            : ['High' => 'ok', 'Medium' => 'info', 'Low' => 'neutral', 'P1' => 'ok', 'P2' => 'info'];

        return $kinds[$level] ?? 'neutral';
    }

    /**
     * Cible utile à afficher : vide quand elle répète le résumé (Azure donne souvent la même phrase
     * en problem et en solution).
     */
    public static function distinctTarget(string $summary, string $target): string
    {
        $normalize = static fn (string $text): string => mb_strtolower(trim($text, " \t.;:"));

        return $normalize($target) === $normalize($summary) ? '' : $target;
    }

    /**
     * État affiché : une recommandation retenue est « réalisée » quand le fournisseur ne la propose
     * plus ou la dit terminée ; une recommandation non retenue que le fournisseur ne propose plus
     * est « plus proposée ».
     */
    public static function state(string $status, bool $active, string $providerStatus): string
    {
        $done = !$active || in_array($providerStatus, [self::PROVIDER_COMPLETED, self::PROVIDER_SUCCEEDED], true);
        if ($status === self::STATUS_ACCEPTED) {
            return $done ? self::STATE_ACHIEVED : self::STATUS_ACCEPTED;
        }
        if ($status === self::STATUS_DISMISSED) {
            return self::STATUS_DISMISSED;
        }

        return $done ? self::STATE_GONE : self::STATUS_REVIEW;
    }

    /**
     * Économies mensuelles identifiées (à étudier ou retenues) et réalisées, par devise. Une
     * recommandation sans montant ou sans devise n'est comptée nulle part. De celles qui ont la même clé
     * « exclusive » (une seule peut être appliquée), seule la plus grande économie compte.
     *
     * @param iterable<array{state: string, monthly_savings: string, currency: string, exclusive?: string}> $rows
     * @return array{identified: array<string, float>, achieved: array<string, float>}
     */
    public static function totals(iterable $rows): array
    {
        $totals = ['identified' => [], 'achieved' => []];
        $counted = [];
        foreach ($rows as $row) {
            if ($row['monthly_savings'] === '' || $row['currency'] === '') {
                continue;
            }
            $kind = match ($row['state']) {
                self::STATUS_REVIEW, self::STATUS_ACCEPTED => 'identified',
                self::STATE_ACHIEVED                        => 'achieved',
                default                                     => '',
            };
            if ($kind === '') {
                continue;
            }
            $amount = (float) $row['monthly_savings'];
            if (($row['exclusive'] ?? '') !== '') {
                $key = $kind . $row['currency'] . $row['exclusive'];
                $before = $counted[$key] ?? 0.0;
                $counted[$key] = max($before, $amount);
                $amount = $counted[$key] - $before;
            }
            $totals[$kind][$row['currency']] = round(
                ($totals[$kind][$row['currency']] ?? 0.0) + $amount,
                4
            );
        }
        foreach ($totals as &$byCurrency) {
            arsort($byCurrency);
        }

        return $totals;
    }

    /**
     * Devise principale des totaux : celle des plus grandes économies identifiées et réalisées.
     *
     * @param array{identified: array<string, float>, achieved: array<string, float>} $totals
     */
    public static function mainCurrency(array $totals): string
    {
        $sum = [];
        foreach ($totals as $byCurrency) {
            foreach ($byCurrency as $currency => $amount) {
                $sum[$currency] = ($sum[$currency] ?? 0.0) + $amount;
            }
        }
        if ($sum === []) {
            return '';
        }
        arsort($sum);

        return (string) array_key_first($sum);
    }

    /** Clé d'unicité d'une recommandation chez sa source (empreinte de l'identifiant du fournisseur). */
    public static function key(string $externalId): string
    {
        return hash('sha256', $externalId);
    }
}
