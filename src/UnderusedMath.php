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
 * Ressources sous-utilisées (issue #8) : calculs purs, sans base de données ni session.
 *
 * Le plugin ne lit que des coûts et l'état fourni avec eux ; il ne détecte que ce que ces données
 * permettent :
 * - VM arrêtée mais facturée : étiquette d'état (power, power_state, state ou status) à off,
 *   stopped... sur la dernière ligne de coût. La lecture Sangfor SCP la remplit seule (power) ; un
 *   fichier CSV peut la fournir dans sa colonne tags.
 * - Disque non attaché, adresse IP réservée non utilisée : étiquette attached=no, ou state
 *   unattached, detached, unassociated. Adresse IP si le service ou la ressource parle d'IP ou
 *   d'adresse.
 * - Facturée sans usage : étiquette de quantité consommée (usage, usage_quantity, usage_amount)
 *   à zéro sur toute la fenêtre d'observation.
 * - CPU faible : moyenne de l'étiquette d'utilisation CPU en % (cpu_avg, cpu_average, cpu_usage,
 *   cpu_percent, cpu) sur la fenêtre, sous le seuil.
 * Une ressource sans ces étiquettes n'est pas évaluée pour le constat correspondant (« non
 * mesurable », affiché à l'écran), jamais supposée sous-utilisée.
 *
 * Une ressource n'est retenue que si elle est encore facturée : vue dans les coûts depuis moins de
 * RECENT_DAYS jours, avec un coût positif sur son dernier mois connu (coût mensuel estimé). Un
 * seul constat par ressource, le plus net d'abord (ordre de DETECTIONS).
 */
final class UnderusedMath
{
    public const STOPPED = 'stopped';
    public const UNATTACHED = 'unattached';
    public const UNUSED_IP = 'unused_ip';
    public const NO_USAGE = 'no_usage';
    public const LOW_CPU = 'low_cpu';

    /** Constats, du plus net au moins net. */
    public const DETECTIONS = [self::STOPPED, self::UNATTACHED, self::UNUSED_IP, self::NO_USAGE, self::LOW_CPU];

    /** Signaux lus dans les étiquettes, pour dire ce qui est mesurable. */
    public const SIGNAL_POWER = 'power';
    public const SIGNAL_ATTACHMENT = 'attachment';
    public const SIGNAL_USAGE = 'usage';
    public const SIGNAL_CPU = 'cpu';
    public const SIGNALS = [self::SIGNAL_POWER, self::SIGNAL_ATTACHMENT, self::SIGNAL_USAGE, self::SIGNAL_CPU];

    /** Signal nécessaire à chaque constat. */
    public const SIGNAL_OF = [
        self::STOPPED    => self::SIGNAL_POWER,
        self::UNATTACHED => self::SIGNAL_ATTACHMENT,
        self::UNUSED_IP  => self::SIGNAL_ATTACHMENT,
        self::NO_USAGE   => self::SIGNAL_USAGE,
        self::LOW_CPU    => self::SIGNAL_CPU,
    ];

    /** Ressource encore facturée : vue dans les coûts depuis moins de jours que cela. */
    public const RECENT_DAYS = 45;
    /**
     * Coût mensuel estimé : somme des coûts du dernier mois connu de la ressource (après la même date
     * du mois précédent, jusqu'à la dernière ligne). Lignes lues sur COST_DAYS jours au plus.
     */
    public const COST_DAYS = 31;

    public const POWER_TAGS = ['power', 'power_state', 'state', 'status'];
    public const STOPPED_VALUES = ['off', 'stopped', 'shutoff', 'poweroff', 'power_off', 'powered_off',
        'deallocated', 'suspended'];
    public const RUNNING_VALUES = ['on', 'running', 'poweron', 'power_on', 'powered_on', 'started', 'active'];
    public const ATTACHED_TAGS = ['attached'];
    public const NOT_ATTACHED_VALUES = ['no', 'false', '0', 'n'];
    public const ATTACHED_VALUES = ['yes', 'true', '1', 'y'];
    public const DETACHED_STATES = ['unattached', 'detached', 'unassociated'];
    public const IN_USE_STATES = ['attached', 'in-use', 'in_use', 'associated'];
    public const USAGE_TAGS = ['usage', 'usage_quantity', 'usage_amount'];
    public const CPU_TAGS = ['cpu_avg', 'cpu_average', 'cpu_usage', 'cpu_percent', 'cpu'];

    // Réglages par défaut et bornes (page de configuration du plugin).
    public const DEFAULT_CPU = 5;
    public const DEFAULT_DAYS = 14;
    public const DEFAULT_RIGHTSIZING = 50;
    public const MAX_DAYS = 90;

    /**
     * Réglages bornés : seuil CPU (1 à 100 %), fenêtre d'observation (1 à 90 jours), économie
     * estimée d'un redimensionnement (0 à 100 % du coût mensuel).
     *
     * @param array<string, mixed> $config
     * @return array{cpu_threshold: int, days: int, rightsizing: int}
     */
    public static function settings(array $config): array
    {
        return [
            'cpu_threshold' => self::bounded($config['underused_cpu'] ?? null, 1, 100, self::DEFAULT_CPU),
            'days'          => self::bounded($config['underused_days'] ?? null, 1, self::MAX_DAYS, self::DEFAULT_DAYS),
            'rightsizing'   => self::bounded(
                $config['underused_rightsizing'] ?? null,
                0,
                100,
                self::DEFAULT_RIGHTSIZING
            ),
        ];
    }

    public static function bounded(mixed $value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) round((float) $value)));
    }

    /**
     * Constat d'une ressource, ou null (pas encore facturée, plus vue récemment, rien de mesurable
     * ou rien d'anormal).
     *
     * @param array{last_seen: string, service: string, resource: string, tags: array<string, string>} $resource
     * @param list<array{usage_date: string, cost: float|string, currency: string, tags: array<string, string>}> $lines
     *     lignes de coût de la ressource, dans n'importe quel ordre
     * @param array{cpu_threshold: int, days: int, rightsizing: int} $settings
     * @return array{detection: string, evidence: array<string, float|int|string>, monthly_cost: float,
     *     currency: string, saving: float}|null
     */
    public static function evaluate(array $resource, array $lines, array $settings, string $today): ?array
    {
        $lastSeen = (string) $resource['last_seen'];
        if (!self::isDate($lastSeen) || !self::isDate($today) || $lastSeen < self::shift($today, -self::RECENT_DAYS)) {
            return null;
        }
        [$monthly, $currency] = self::monthlyCost($lines, $lastSeen);
        if ($monthly <= 0) {
            return null;
        }
        $tags = $resource['tags'];
        $found = null;
        $evidence = [];

        $power = self::tagValue($tags, self::POWER_TAGS, self::STOPPED_VALUES);
        if ($power !== '') {
            $found = self::STOPPED;
            $evidence = ['state' => $power];
        } elseif (self::isDetached($tags)) {
            $found = self::looksLikeIp($resource) ? self::UNUSED_IP : self::UNATTACHED;
        } else {
            $window = self::window($lines, $lastSeen, $settings['days']);
            $usage = self::values($window, self::USAGE_TAGS, false);
            $cpu = self::values($window, self::CPU_TAGS, true);
            if ($usage !== [] && array_sum($usage) <= 0.0) {
                $found = self::NO_USAGE;
                $evidence = ['days' => count($usage), 'window' => $settings['days']];
            } elseif ($cpu !== [] && array_sum($cpu) / count($cpu) < $settings['cpu_threshold']) {
                $found = self::LOW_CPU;
                $evidence = [
                    'cpu'       => round(array_sum($cpu) / count($cpu), 1),
                    'days'      => count($cpu),
                    'window'    => $settings['days'],
                    'threshold' => $settings['cpu_threshold'],
                ];
            }
        }
        if ($found === null) {
            return null;
        }
        $share = $found === self::LOW_CPU ? $settings['rightsizing'] / 100 : 1.0;

        return [
            'detection'    => $found,
            'evidence'     => $evidence,
            'monthly_cost' => round($monthly, 2),
            'currency'     => $currency,
            'saving'       => round($monthly * $share, 2),
        ];
    }

    /**
     * Signaux présents pour une ressource (étiquettes de la dernière ligne pour l'état et
     * l'attachement, lignes de la fenêtre pour l'usage et le CPU) : ce qui est mesurable.
     *
     * @param array{last_seen: string, tags: array<string, string>} $resource
     * @param list<array{usage_date: string, cost: float|string, currency: string, tags: array<string, string>}> $lines
     * @return array<string, bool>
     */
    public static function signals(array $resource, array $lines, int $days): array
    {
        $tags = $resource['tags'];
        $window = self::isDate((string) $resource['last_seen'])
            ? self::window($lines, (string) $resource['last_seen'], $days)
            : [];
        $states = array_merge(self::STOPPED_VALUES, self::RUNNING_VALUES);

        return [
            self::SIGNAL_POWER      => self::tagValue($tags, self::POWER_TAGS, $states) !== '',
            self::SIGNAL_ATTACHMENT => self::tagValue($tags, self::ATTACHED_TAGS, array_merge(
                self::NOT_ATTACHED_VALUES,
                self::ATTACHED_VALUES
            )) !== '' || self::tagValue($tags, ['state', 'status'], array_merge(
                self::DETACHED_STATES,
                self::IN_USE_STATES
            )) !== '',
            self::SIGNAL_USAGE      => self::values($window, self::USAGE_TAGS, false) !== [],
            self::SIGNAL_CPU        => self::values($window, self::CPU_TAGS, true) !== [],
        ];
    }

    /**
     * Coût du dernier mois connu (après la même date du mois précédent, jusqu'à $lastSeen compris),
     * dans la devise de la ligne la plus récente. Une lecture mensuelle (Sangfor SCP, ligne datée du
     * 1er) ne compte ainsi que le dernier mois.
     *
     * @param list<array{usage_date: string, cost: float|string, currency: string, tags: array<string, string>}> $lines
     * @return array{0: float, 1: string}
     */
    public static function monthlyCost(array $lines, string $lastSeen): array
    {
        $start = (new \DateTimeImmutable($lastSeen))->modify('-1 month')->format('Y-m-d');
        $window = array_values(array_filter(
            $lines,
            static fn (array $line): bool => (string) $line['usage_date'] > $start
                && (string) $line['usage_date'] <= $lastSeen
        ));
        if ($window === []) {
            return [0.0, ''];
        }
        usort($window, static fn (array $a, array $b): int => strcmp($b['usage_date'], $a['usage_date']));
        $currency = (string) $window[0]['currency'];
        $total = 0.0;
        foreach ($window as $line) {
            if ((string) $line['currency'] === $currency) {
                $total += (float) $line['cost'];
            }
        }

        return [$total, $currency];
    }

    /**
     * Nombre lu dans une étiquette : « 3.5 », « 3,5 », « 3.5 % » ; null si ce n'est pas un nombre.
     */
    public static function number(string $value): ?float
    {
        $value = str_replace([',', '%', ' '], ['.', '', ''], trim($value));
        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Lignes des $days derniers jours jusqu'à $end compris.
     *
     * @param list<array{usage_date: string, cost: float|string, currency: string, tags: array<string, string>}> $lines
     * @return list<array{usage_date: string, cost: float|string, currency: string, tags: array<string, string>}>
     */
    private static function window(array $lines, string $end, int $days): array
    {
        $start = self::shift($end, -(max(1, $days) - 1));

        return array_values(array_filter(
            $lines,
            static fn (array $line): bool => (string) $line['usage_date'] >= $start
                && (string) $line['usage_date'] <= $end
        ));
    }

    /**
     * Valeurs numériques d'une étiquette sur des lignes (une par ligne qui la porte). $percent :
     * bornées à 0..100 (CPU), sinon nombres positifs ou nuls.
     *
     * @param list<array{tags: array<string, string>}> $lines
     * @param list<string>                              $keys
     * @return list<float>
     */
    private static function values(array $lines, array $keys, bool $percent): array
    {
        $values = [];
        foreach ($lines as $line) {
            $raw = self::tagValue($line['tags'], $keys, null);
            $number = $raw === '' ? null : self::number($raw);
            if ($number === null || $number < 0 || ($percent && $number > 100)) {
                continue;
            }
            $values[] = $number;
        }

        return $values;
    }

    /**
     * Valeur (en minuscules) de la première étiquette présente parmi $keys, clé comparée sans la
     * casse ; restreinte aux valeurs $allowed si elles sont données ; '' sinon.
     *
     * @param array<string, string> $tags
     * @param list<string>          $keys
     * @param list<string>|null     $allowed
     */
    private static function tagValue(array $tags, array $keys, ?array $allowed): string
    {
        foreach ($keys as $key) {
            $value = mb_strtolower(TagPolicy::value($tags, $key));
            if ($value === '') {
                continue;
            }
            if ($allowed === null || in_array($value, $allowed, true)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, string> $tags
     */
    private static function isDetached(array $tags): bool
    {
        return self::tagValue($tags, self::ATTACHED_TAGS, self::NOT_ATTACHED_VALUES) !== ''
            || self::tagValue($tags, ['state', 'status'], self::DETACHED_STATES) !== '';
    }

    /**
     * Adresse IP réservée plutôt que disque : le service ou la ressource parle d'IP ou d'adresse.
     *
     * @param array{service: string, resource: string} $resource
     */
    private static function looksLikeIp(array $resource): bool
    {
        $text = $resource['service'] . ' ' . $resource['resource'];

        return preg_match('/(\bip\b|\bipv[46]\b|\beip\b|address|adresse)/i', $text) === 1;
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    private static function shift(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
