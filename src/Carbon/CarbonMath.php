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

namespace GlpiPlugin\Finops\Carbon;

/**
 * Empreinte à côté du coût (issue #21), sans base ni session. Trois parts, jamais additionnées entre elles :
 *
 * - chiffre du fournisseur : importé de son fichier, selon la méthode choisie (marché ou lieu) ;
 * - estimation : montant dépensé x facteur du jeu choisi. Dans la vue par application, aussi la part d'un compte
 *   dont le fournisseur ne donne que le total, répartie selon le coût ;
 * - sans donnée : coût pour lequel rien n'est affirmé, avec sa raison.
 *
 * Un coût dont le compte figure dans un fichier du fournisseur pour ce mois n'est jamais estimé en plus. Un
 * compte absent alors que le fournisseur a donné ce mois-là n'est pas estimé non plus : le fichier est peut-être
 * incomplet, ou le compte porte un autre nom. L'estimation suit le montant net : un avoir la réduit.
 *
 * @phpstan-import-type Factor from FactorCsv
 * @phpstan-type Cost array{entity: int, month: string, provider: string, account: string, service: string,
 *     region: string, resource: string, currency: string, cost: float}
 * @phpstan-type Emission array{entity: int, month: string, provider: string, account: string, service: string,
 *     region: string, resource: string, kg: ?float}
 * @phpstan-type Row array{key: string, costs: array<string, float>, provider_kg: ?float, estimate_kg: ?float,
 *     uncovered: array<string, float>, elsewhere: bool}
 * @phpstan-type Result array{rows: list<Row>, totals: Row, covered: array<string, array<string, float>>,
 *     reasons: array<string, array<string, float>>, sets: list<string>, shared: bool}
 */
final class CarbonMath
{
    public const MARKET = 'market';
    public const LOCATION = 'location';
    public const METHODS = [self::MARKET, self::LOCATION];

    public const GROUPS = ['month', 'provider', 'service', 'region', 'application'];
    public const APPLICATION = 'application';

    // Origine du chiffre d'un coût.
    public const PROVIDER = 'provider';
    public const ESTIMATE = 'estimate';
    // Raisons d'un coût sans donnée.
    public const R_METHOD = 'method';
    public const R_ACCOUNT = 'account';
    public const R_SHARE = 'share';
    public const R_OFF = 'off';
    public const R_ON_PREMISES = 'on_premises';
    public const R_FACTOR = 'factor';
    public const R_RATE = 'rate';

    /** @var array<string, Row> */
    private array $rows = [];

    /** @var array<string, array<string, float>> Origine => monnaie => coût. */
    private array $covered = [self::PROVIDER => [], self::ESTIMATE => []];

    /** @var array<string, array<string, float>> */
    private array $reasons = [];

    /** @var array<string, true> */
    private array $sets = [];
    private bool $shared = false;

    /** @var array<string, array{kg: ?float, resources: array<string, float>}> « fournisseur|mois|compte ». */
    private array $accounts = [];

    /** @var array<string, true> « entité|fournisseur|mois ». */
    private array $months = [];

    /** @var array<string, array<string, float>> Coût de chaque compte et mois, par monnaie. */
    private array $accountCosts = [];

    /**
     * @param array<string, list<Factor>> $factors Par jeu.
     * @param array<string, string> $frozen « entité|mois » => jeu gardé à la clôture.
     * @param array<string, array<string, float>> $rates Mois => monnaie => taux vers la devise de référence.
     */
    private function __construct(
        private readonly string $group,
        private readonly array $factors,
        private readonly array $frozen,
        private readonly string $current,
        private readonly array $rates
    ) {
    }

    /**
     * @param list<Cost> $costs
     * @param list<Emission> $emissions Dans la méthode choisie ; kg null si le fournisseur ne la donne pas.
     * @param array<string, list<Factor>> $factors
     * @param array<string, string> $frozen
     * @param array<string, array<string, float>> $rates
     * @param array<string, array<int, float>> $weights Vue par application : « entité|fournisseur|ressource » =>
     *     part de chaque application ; 0 pour ce qui n'est rattaché à aucune application visible.
     * @return Result
     */
    public static function compute(
        array $costs,
        array $emissions,
        string $group,
        array $factors,
        array $frozen,
        string $current,
        array $rates,
        array $weights = []
    ): array {
        $math = new self($group, $factors, $frozen, $current, $rates);
        $math->readAccounts($costs, $emissions);
        if ($group !== self::APPLICATION) {
            foreach ($emissions as $line) {
                if ($line['kg'] !== null) {
                    $math->addKilos($math->key($line), 'provider_kg', $line['kg']);
                }
            }
        }
        foreach ($costs as $line) {
            $shares = $group === self::APPLICATION
                ? $weights[$line['entity'] . '|' . $line['provider'] . '|' . $line['resource']] ?? [0 => 1.0]
                : [$math->key($line) => 1.0];
            $math->addCost($line, $shares);
        }
        if ($group === self::APPLICATION) {
            $math->addLeftovers();
        }

        return $math->result();
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function accountKey(array $line): string
    {
        return $line['provider'] . '|' . $line['month'] . '|' . Providers::account((string) $line['account']);
    }

    /**
     * @param array<string, mixed> $line
     */
    private function key(array $line): string
    {
        return match ($this->group) {
            'month'    => (string) $line['month'],
            'provider' => (string) $line['provider'],
            default    => $line['provider'] . '|' . $line[$this->group],
        };
    }

    /**
     * @param list<Cost> $costs
     * @param list<Emission> $emissions
     */
    private function readAccounts(array $costs, array $emissions): void
    {
        foreach ($emissions as $line) {
            $key = self::accountKey($line);
            $this->months[$line['entity'] . '|' . $line['provider'] . '|' . $line['month']] = true;
            $account = $this->accounts[$key] ?? ['kg' => null, 'resources' => []];
            if ($line['kg'] !== null) {
                $account['kg'] = ($account['kg'] ?? 0.0) + $line['kg'];
                if ($line['resource'] !== '') {
                    $resource = strtolower($line['resource']);
                    $account['resources'][$resource] = ($account['resources'][$resource] ?? 0.0) + $line['kg'];
                }
            }
            $this->accounts[$key] = $account;
        }
        foreach ($costs as $line) {
            $key = self::accountKey($line);
            if (isset($this->accounts[$key])) {
                $this->accountCosts[$key][$line['currency']] =
                    ($this->accountCosts[$key][$line['currency']] ?? 0.0) + $line['cost'];
            }
        }
    }

    /**
     * @param Cost $line
     * @param array<array-key, float> $shares Part de chaque ligne du tableau.
     */
    private function addCost(array $line, array $shares): void
    {
        [$origin, $kilos] = $this->source($line);
        if (isset($this->covered[$origin])) {
            $this->covered[$origin][$line['currency']] =
                ($this->covered[$origin][$line['currency']] ?? 0.0) + $line['cost'];
        } else {
            $this->reasons[$origin][$line['currency']] =
                ($this->reasons[$origin][$line['currency']] ?? 0.0) + $line['cost'];
        }
        foreach ($shares as $key => $share) {
            $key = (string) $key;
            $this->rows[$key] ??= self::emptyRow($key);
            $cost = $line['cost'] * $share;
            $this->rows[$key]['costs'][$line['currency']] =
                ($this->rows[$key]['costs'][$line['currency']] ?? 0.0) + $cost;
            if ($kilos !== null) {
                $this->addKilos($key, $origin . '_kg', $kilos * $share);
            } elseif ($origin === self::PROVIDER) {
                $this->rows[$key]['elsewhere'] = true;
            } else {
                $this->rows[$key]['uncovered'][$line['currency']] =
                    ($this->rows[$key]['uncovered'][$line['currency']] ?? 0.0) + $cost;
            }
        }
    }

    /**
     * Origine du chiffre d'un coût, ou raison de son absence, et émissions à ajouter à sa ligne (null : déjà
     * comptées avec les lignes du fournisseur).
     *
     * @param Cost $line
     * @return array{0: string, 1: ?float}
     */
    private function source(array $line): array
    {
        $key = self::accountKey($line);
        $account = $this->accounts[$key] ?? null;
        if ($account !== null) {
            return match (true) {
                $account['kg'] === null            => [self::R_METHOD, null],
                $this->group !== self::APPLICATION => [self::PROVIDER, null],
                $account['resources'] !== []       => $this->ofResource($key, strtolower($line['resource'])),
                default                            => $this->shareOfAccount($key, $line),
            };
        }
        if (isset($this->months[$line['entity'] . '|' . $line['provider'] . '|' . $line['month']])) {
            return [self::R_ACCOUNT, null];
        }

        return $this->estimate($line);
    }

    /**
     * Chiffre propre à la ressource, donné une seule fois même si elle a plusieurs lignes de coût.
     *
     * @return array{0: string, 1: ?float}
     */
    private function ofResource(string $key, string $resource): array
    {
        $kilos = $this->accounts[$key]['resources'][$resource] ?? null;
        if ($kilos === null) {
            return [self::R_ACCOUNT, null];
        }
        $this->accounts[$key]['resources'][$resource] = 0.0;

        return [self::PROVIDER, $kilos];
    }

    /**
     * @param Cost $line
     * @return array{0: string, 1: ?float}
     */
    private function shareOfAccount(string $key, array $line): array
    {
        $costs = $this->accountCosts[$key];
        $total = $costs[$line['currency']];
        if (count($costs) > 1 || $total <= 0.0) {
            return [self::R_SHARE, null];
        }
        $this->shared = true;

        return [self::ESTIMATE, (float) $this->accounts[$key]['kg'] * $line['cost'] / $total];
    }

    /**
     * @param Cost $line
     * @return array{0: string, 1: ?float}
     */
    private function estimate(array $line): array
    {
        $set = $this->frozen[$line['entity'] . '|' . $line['month']] ?? $this->current;
        if ($set === '') {
            return [self::R_OFF, null];
        }
        $factor = FactorCsv::best(
            $this->factors[$set] ?? [],
            $line['provider'],
            $line['service'],
            $line['region'],
            $line['currency']
        );
        if ($factor === null) {
            return [
                in_array($line['provider'], Providers::ON_PREMISES, true) ? self::R_ON_PREMISES : self::R_FACTOR, null,
            ];
        }
        $amount = $line['cost'];
        if ($factor['currency'] !== $line['currency']) {
            $rates = $this->rates[$line['month']] ?? [];
            if (!isset($rates[$line['currency']], $rates[$factor['currency']])) {
                return [self::R_RATE, null];
            }
            $amount *= $rates[$line['currency']] / $rates[$factor['currency']];
        }
        $this->sets[$set] = true;

        return [self::ESTIMATE, $amount * $factor['kg']];
    }

    /**
     * Vue par application : émissions du fournisseur sans coût en face, ajoutées à ce qui n'a pas d'application.
     */
    private function addLeftovers(): void
    {
        foreach ($this->accounts as $key => $account) {
            $left = $account['resources'] !== []
                ? array_sum($account['resources'])
                : (isset($this->accountCosts[$key]) ? 0.0 : (float) $account['kg']);
            if ($left > 0.0) {
                $this->addKilos('0', 'provider_kg', $left);
            }
        }
    }

    /**
     * @param 'provider_kg'|'estimate_kg' $column
     */
    private function addKilos(string $key, string $column, float $kilos): void
    {
        $this->rows[$key] ??= self::emptyRow($key);
        $this->rows[$key][$column] = ($this->rows[$key][$column] ?? 0.0) + $kilos;
    }

    /**
     * @return Row
     */
    private static function emptyRow(string $key): array
    {
        return [
            'key' => $key, 'costs' => [], 'provider_kg' => null, 'estimate_kg' => null, 'uncovered' => [],
            'elsewhere' => false,
        ];
    }

    /**
     * @return Result
     */
    private function result(): array
    {
        $totals = self::emptyRow('');
        foreach ($this->rows as $key => $row) {
            // Le chiffre du fournisseur est sur une autre ligne seulement si celle-ci n'en a aucun.
            $this->rows[$key]['elsewhere'] = $row['elsewhere'] && $row['provider_kg'] === null;
            foreach (['costs', 'uncovered'] as $column) {
                ksort($this->rows[$key][$column]);
                foreach ($row[$column] as $currency => $amount) {
                    $totals[$column][$currency] = ($totals[$column][$currency] ?? 0.0) + $amount;
                }
            }
            foreach (['provider_kg', 'estimate_kg'] as $column) {
                if ($row[$column] !== null) {
                    $totals[$column] = ($totals[$column] ?? 0.0) + $row[$column];
                }
            }
        }
        ksort($totals['costs']);
        ksort($totals['uncovered']);
        ksort($this->reasons);

        return [
            'rows'    => array_values($this->rows),
            'totals'  => $totals,
            'covered' => $this->covered,
            'reasons' => $this->reasons,
            'sets'    => array_keys($this->sets),
            'shared'  => $this->shared,
        ];
    }

    /**
     * Part de chaque origine dans le coût, par monnaie, en % : la somme des parts d'une monnaie est 100. Un
     * montant négatif (avoirs) compte pour zéro.
     *
     * @param array<string, array<string, float>> $covered
     * @param array<string, float> $uncovered
     * @return array<string, array{provider: float, estimate: float, none: float}>
     */
    public static function shares(array $covered, array $uncovered): array
    {
        $shares = [];
        $currencies = $covered[self::PROVIDER] + $covered[self::ESTIMATE] + $uncovered;
        ksort($currencies);
        foreach (array_keys($currencies) as $currency) {
            $parts = [
                'provider' => max(0.0, $covered[self::PROVIDER][$currency] ?? 0.0),
                'estimate' => max(0.0, $covered[self::ESTIMATE][$currency] ?? 0.0),
                'none'     => max(0.0, $uncovered[$currency] ?? 0.0),
            ];
            $total = array_sum($parts);
            if ($total > 0.0) {
                $shares[(string) $currency] = array_map(static fn (float $part): float => 100 * $part / $total, $parts);
            }
        }

        return $shares;
    }
}
