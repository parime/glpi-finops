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

use CronTask;
use DbUtils;
use GLPIKey;
use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\CostDetailsClient;
use GlpiPlugin\Finops\Azure\CostDetailsReader;
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AzureTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Source\AzureCostApiSource;
use Session;

/**
 * Abonnement Azure lu par l'API Cost Details d'Azure Cost Management (issue #4, seconde phase),
 * avec un principal de service de Microsoft Entra ID (locataire, application et secret client).
 * Le secret est chiffré par GLPI et n'est jamais réaffiché ; un champ laissé vide à la modification
 * garde la valeur enregistrée. Gérer les abonnements et tester la connexion exigent le droit de
 * configuration de GLPI ; lancer une lecture, le droit d'import du plugin.
 *
 * Microsoft recommande de ne pas redemander des coûts déjà téléchargés et de découper les demandes
 * par mois au plus : une lecture ne demande que les mois terminés pas encore lus (read_until), un
 * rapport par mois, et s'arrête au nombre d'appels réglé (max_calls). Un rapport encore en
 * préparation est repris plus tard à son adresse de suivi (pending_location), sans être redemandé.
 */
class AzureSubscription extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const SECRETS = ['client_secret'];
    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [AzureTables::SUBSCRIPTIONS . '.client_secret'];
    /** L'API Cost Details donne 13 mois d'historique ; 12 mois terminés lus au plus. */
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;
    /** Appels par lecture : jeton, demande et suivi de chaque rapport, téléchargement de ses parties. */
    public const MIN_CALLS = 3;
    public const MAX_CALLS = 100;
    public const DEFAULT_CALLS = 20;
    /**
     * Jours après la fin d'un mois avant de le lire : choix du plugin, des coûts pouvant encore
     * arriver après la fin du mois (données rafraîchies toutes les quatre heures d'après Microsoft).
     */
    public const SETTLE_DAYS = 5;
    /** Attente permise pendant une lecture : sur clic (page web), par la tâche planifiée. */
    public const WAIT_CLICK = 25;
    public const WAIT_CRON = 120;
    /** Taille maximale du rapport d'un mois, toutes parties comprises (au-delà : export planifié). */
    public const MAX_REPORT_BYTES = 33554432;

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';
    public const STATUS_PENDING = 'pending';

    public const CRON_NAME = 'azurecostdetails';

    /**
     * Bornes des réglages, pour le formulaire.
     *
     * @return array<string, int>
     */
    public static function limits(): array
    {
        return [
            'min_months'    => self::MIN_MONTHS,
            'max_months'    => self::MAX_MONTHS,
            'min_calls'     => self::MIN_CALLS,
            'max_calls'     => self::MAX_CALLS,
            'default_calls' => self::DEFAULT_CALLS,
            'settle_days'   => self::SETTLE_DAYS,
        ];
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Azure subscription', 'Azure subscriptions', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-brand-azure';
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    /** Lancer une lecture : droit d'import du plugin. */
    public static function canLaunchRead(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->validate($input, true);

        return $input === false ? false : $input;
    }

    public function prepareInputForUpdate($input)
    {
        $input = $this->validate($input, false);
        if ($input === false) {
            return false;
        }
        // Autre période, autre abonnement ou autre principal de service : la prochaine lecture
        // repart du début de la période, et un rapport en préparation est abandonné.
        $changed = false;
        foreach (['months', 'subscription_id', 'tenant_id', 'client_id'] as $field) {
            $changed = $changed
                || (isset($input[$field]) && (string) $input[$field] !== (string) ($this->fields[$field] ?? ''));
        }
        if ($changed || isset($input['client_secret'])) {
            $input['read_until'] = null;
            $input += self::noPending();
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = [];
        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }
        if ($creation || isset($input['entities_id'])) {
            $clean['entities_id'] = (int) ($input['entities_id'] ?? 0);
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse(__('Give the subscription a name.', 'finops'));
            }
        }
        $identifiers = [
            'tenant_id'       => [
                CostDetailsClient::TENANT_PATTERN,
                __('The tenant ID is a GUID or a domain name, for example contoso.onmicrosoft.com.', 'finops'),
            ],
            'client_id'       => [
                CostDetailsClient::GUID_PATTERN,
                __(
                    'The application (client) ID is a GUID, for example 00000000-0000-0000-0000-000000000000.',
                    'finops'
                ),
            ],
            'subscription_id' => [
                CostDetailsClient::GUID_PATTERN,
                __('The subscription ID is a GUID, for example 00000000-0000-0000-0000-000000000000.', 'finops'),
            ],
        ];
        foreach ($identifiers as $field => [$pattern, $message]) {
            if (!$creation && !isset($input[$field])) {
                continue;
            }
            $value = strtolower(trim((string) ($input[$field] ?? '')));
            if (preg_match($pattern, $value) !== 1) {
                return $this->refuse($message);
            }
            $clean[$field] = $value;
        }
        if ($creation || isset($input['metric'])) {
            $metric = (string) ($input['metric'] ?? CostDetailsClient::METRIC_ACTUAL);
            $clean['metric'] = in_array($metric, CostDetailsClient::METRICS, true)
                ? $metric
                : CostDetailsClient::METRIC_ACTUAL;
        }
        if ($creation || isset($input['months'])) {
            $clean['months'] = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) ($input['months'] ?? 3)));
        }
        if ($creation || isset($input['max_calls'])) {
            $clean['max_calls'] = max(
                self::MIN_CALLS,
                min(self::MAX_CALLS, (int) ($input['max_calls'] ?? self::DEFAULT_CALLS))
            );
        }
        // Case à cocher : absente du formulaire quand elle n'est pas cochée (champ caché à 0).
        if ($creation || isset($input['is_scheduled'])) {
            $clean['is_scheduled'] = (int) (bool) ($input['is_scheduled'] ?? 0);
        }
        $secret = trim((string) ($input['client_secret'] ?? ''));
        if ($secret === '') {
            if ($creation) {
                return $this->refuse(__('The client secret is required.', 'finops'));
            }
        } elseif (preg_match(CostDetailsClient::SECRET_PATTERN, $secret) !== 1) {
            return $this->refuse(__('A client secret has at least 8 characters, without spaces.', 'finops'));
        } else {
            $clean['client_secret'] = (new GLPIKey())->encrypt($secret);
        }

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    /**
     * Colonnes d'un rapport en préparation, vidées.
     *
     * @return array<string, mixed>
     */
    private static function noPending(): array
    {
        return ['pending_month' => '', 'pending_location' => null, 'pending_after' => null];
    }

    private function client(?AzureTransport $transport): CostDetailsClient
    {
        return new CostDetailsClient(
            $transport ?? new GuzzleAzureTransport(),
            (string) $this->fields['tenant_id'],
            (string) $this->fields['client_id'],
            (string) (new GLPIKey())->decrypt((string) $this->fields['client_secret']),
            (string) $this->fields['subscription_id'],
            max(self::MIN_CALLS, min(self::MAX_CALLS, (int) $this->fields['max_calls']))
        );
    }

    /** Dernier mois terminé depuis au moins SETTLE_DAYS jours (AAAA-MM). */
    public static function lastSettledMonth(string $today): string
    {
        $settled = date('Y-m', (int) strtotime($today . ' -' . self::SETTLE_DAYS . ' days'));

        return date('Y-m', (int) strtotime($settled . '-01 -1 month'));
    }

    /**
     * Mois à demander (AAAA-MM), dans l'ordre : les mois terminés de la période réglée, depuis le
     * premier mois pas encore lu (read_until).
     *
     * @return list<string>
     */
    public function months(string $today): array
    {
        $last = self::lastSettledMonth($today);
        $count = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) $this->fields['months']));
        $month = date('Y-m', (int) strtotime($last . '-01 -' . ($count - 1) . ' months'));
        $until = substr((string) ($this->fields['read_until'] ?? ''), 0, 7);
        if ($until !== '' && $until > $month) {
            $month = $until;
        }
        $months = [];
        while ($month <= $last) {
            $months[] = $month;
            $month = date('Y-m', (int) strtotime($month . '-01 +1 month'));
        }

        return $months;
    }

    /** Rapport en préparation dont l'attente indiquée par Azure n'est pas finie. */
    public function isWaiting(int $now): bool
    {
        $after = (string) ($this->fields['pending_after'] ?? '');

        return (string) ($this->fields['pending_month'] ?? '') !== '' && $after !== '' && strtotime($after) > $now;
    }

    /**
     * Lit les rapports des mois terminés pas encore lus et importe leurs lignes. Une lecture en
     * échec n'écrit aucune ligne et garde la date de la dernière lecture réussie ; seul son motif est
     * enregistré. Les mois d'un abonnement déjà importés d'un fichier (même mois, même abonnement,
     * même entité) sont écartés pour ne pas compter deux fois les mêmes coûts.
     *
     * @param ?\Closure(int): void $sleep Attente en secondes (remplacée dans les tests).
     * @return array{ok: bool, message: string, created: int, known: int, skipped: int, months: int,
     *     remaining: int, pending: bool, pending_after: string, stopped: bool, calls: int}
     */
    public function readCosts(
        ?AzureTransport $transport = null,
        ?string $today = null,
        ?\Closure $sleep = null,
        int $maxWait = self::WAIT_CLICK
    ): array {
        $nowTs = time();
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s', $nowTs);
        $id = (int) $this->getID();
        $months = $this->months($today ?? gmdate('Y-m-d'));
        $pendingMonth = (string) ($this->fields['pending_month'] ?? '');
        $pending = $pendingMonth !== '' && (string) ($this->fields['pending_location'] ?? '') !== ''
            ? ['month' => $pendingMonth, 'location' => (string) $this->fields['pending_location']]
            : null;
        if ($pending !== null && !in_array($pendingMonth, $months, true)) {
            $pending = null;
        }
        $empty = ['ok' => true, 'message' => '', 'created' => 0, 'known' => 0, 'skipped' => 0, 'months' => 0,
            'remaining' => count($months), 'pending' => false, 'pending_after' => '', 'stopped' => false, 'calls' => 0];
        if ($pending !== null && $this->isWaiting($nowTs)) {
            // Azure a demandé d'attendre : aucun appel avant l'heure indiquée.
            return ['pending' => true, 'pending_after' => (string) $this->fields['pending_after']] + $empty;
        }
        if ($months === []) {
            return $empty;
        }
        $client = null;
        try {
            $client = $this->client($transport);
            $reader = new CostDetailsReader(
                $client,
                (string) $this->fields['metric'],
                $sleep,
                $maxWait,
                self::MAX_REPORT_BYTES,
                Config::defaultCurrency()
            );
            $parsed = $reader->read($months, $pending);
        } catch (AzureException $e) {
            $this->writeStatus($id, [
                'last_read'    => $now,
                'last_status'  => self::STATUS_ERROR,
                'last_message' => $e->reason,
                'last_calls'   => $client?->calls() ?? 0,
            ] + self::noPending());

            return ['ok' => false, 'message' => $e->label()] + $empty;
        }
        $status = [
            'last_read'    => $now,
            'last_status'  => $parsed['pending'] !== null ? self::STATUS_PENDING : self::STATUS_OK,
            'last_message' => '',
            'last_calls'   => $client->calls(),
        ];
        $status += $parsed['pending'] !== null
            ? [
                'pending_month'    => $parsed['pending']['month'],
                'pending_location' => $parsed['pending']['location'],
                'pending_after'    => date('Y-m-d H:i:s', $nowTs + $parsed['pending']['retry']),
            ]
            : self::noPending();
        $result = ['created' => 0, 'known' => 0];
        $skipped = 0;
        if ($parsed['months'] !== []) {
            $rows = array_merge(...array_values($parsed['months']));
            $entity = (int) $this->fields['entities_id'];
            $kept = self::withoutFileMonths($rows, $entity);
            $skipped = count($rows) - count($kept);
            $result = (new CostImporter())->import(
                ['rows' => $kept, 'rejected' => $parsed['rejected']],
                $entity,
                (string) $this->fields['name'],
                AzureCostApiSource::KEY
            );
            $lastDone = (string) array_key_last($parsed['months']);
            $status += [
                'read_until'                   => date('Y-m-01', (int) strtotime($lastDone . '-01 +1 month')),
                'last_success'                 => $now,
                'plugin_finops_costimports_id' => $result['import'],
            ];
        } elseif ($parsed['pending'] === null && !$parsed['stopped']) {
            $status['last_success'] = $now;
        }
        $this->writeStatus($id, $status);

        return [
            'ok'            => true,
            'message'       => '',
            'created'       => $result['created'],
            'known'         => $result['known'],
            'skipped'       => $skipped,
            'months'        => count($parsed['months']),
            'remaining'     => count($months) - count($parsed['months']),
            'pending'       => $parsed['pending'] !== null,
            'pending_after' => (string) ($status['pending_after'] ?? ''),
            'stopped'       => $parsed['stopped'],
            'calls'         => $client->calls(),
        ];
    }

    /**
     * Jeton, puis demande d'un rapport d'une journée (hier) : vérifie le principal de service et
     * son droit de lire les coûts de l'abonnement. N'attend pas le rapport et n'écrit rien.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?AzureTransport $transport = null, ?string $today = null): array
    {
        $today ??= gmdate('Y-m-d');
        $yesterday = date('Y-m-d', (int) strtotime($today . ' -1 day'));
        try {
            $this->client($transport)->generate($yesterday, $yesterday, (string) $this->fields['metric']);
        } catch (AzureException $e) {
            return ['ok' => false, 'message' => $e->label()];
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Lignes lues sans celles d'un (abonnement, mois) déjà présent dans l'entité par un import
     * d'une autre source que l'API (fichier exporté, CSV ou FOCUS).
     *
     * @param list<array<string, string>> $rows
     * @return list<array<string, string>>
     */
    public static function withoutFileMonths(array $rows, int $entity): array
    {
        global $DB;

        if ($rows === []) {
            return [];
        }
        $lines = CostTables::LINES;
        $imports = CostTables::IMPORTS;
        $covered = [];
        $accounts = array_values(array_unique(array_column($rows, 'account')));
        $months = array_values(array_unique(array_column($rows, 'usage_month')));
        $iterator = $DB->request([
            'SELECT'     => [$lines . '.account', $lines . '.usage_month'],
            'DISTINCT'   => true,
            'FROM'       => $lines,
            'INNER JOIN' => [$imports => ['ON' => [$lines => 'plugin_finops_costimports_id', $imports => 'id']]],
            'WHERE'      => [
                $lines . '.entities_id' => $entity,
                $lines . '.account'     => $accounts,
                $lines . '.usage_month' => $months,
                'NOT'                   => [$imports . '.source' => AzureCostApiSource::KEY],
            ],
        ]);
        foreach ($iterator as $row) {
            $covered[$row['account'] . '|' . $row['usage_month']] = true;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => !isset($covered[$row['account'] . '|' . $row['usage_month']])
        ));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(int $id, array $values): void
    {
        global $DB;

        $DB->update(AzureTables::SUBSCRIPTIONS, $values, ['id' => $id]);
        $this->fields = $values + $this->fields;
    }

    /** Message traduit du dernier échec enregistré. */
    public static function failureLabel(string $reason): string
    {
        return (new AzureException($reason))->label();
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __(
                'Reads the Azure costs (Cost Details API) of the subscriptions marked for it',
                'finops'
            )]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les abonnements cochés « lecture
     * planifiée ». Un abonnement sans mois terminé à lire ni rapport en préparation n'est pas appelé ;
     * un rapport en préparation n'est suivi qu'après l'attente indiquée par Azure.
     */
    public static function cronAzurecostdetails(CronTask $task): int
    {
        global $DB;

        $today = gmdate('Y-m-d');
        $read = 0;
        $created = 0;
        $iterator = $DB->request([
            'FROM'  => AzureTables::SUBSCRIPTIONS,
            'WHERE' => ['is_scheduled' => 1],
            'ORDER' => 'id',
        ]);
        foreach ($iterator as $row) {
            $subscription = new self();
            if (!$subscription->getFromDB((int) $row['id'])) {
                continue;
            }
            if ($subscription->months($today) === [] || $subscription->isWaiting(time())) {
                continue;
            }
            $result = $subscription->readCosts(null, $today, null, self::WAIT_CRON);
            $read++;
            $created += $result['created'];
            $task->log(sprintf(
                '%s: %s',
                (string) $row['name'],
                $result['ok'] ? self::readSummary($result) : $result['message']
            ));
        }
        $task->addVolume($created);

        return $read > 0 ? 1 : 0;
    }

    /**
     * Bilan traduit d'une lecture réussie : mois lus, lignes nouvelles et connues, appels faits,
     * lignes écartées (mois déjà importé d'un fichier), rapport en préparation ou mois restants.
     *
     * @param array{created: int, known: int, skipped: int, months: int, remaining: int, pending: bool,
     *     pending_after: string, stopped: bool, calls: int} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [];
        if ($result['months'] > 0) {
            $parts[] = sprintf(
                _n(
                    'Azure read: %1$d month, %2$d new lines, %3$d already known.',
                    'Azure read: %1$d months, %2$d new lines, %3$d already known.',
                    $result['months'],
                    'finops'
                ),
                $result['months'],
                $result['created'],
                $result['known']
            );
        }
        if ($result['skipped'] > 0) {
            $parts[] = sprintf(_n(
                '%d line left out: its month is already imported from a cost file for the same subscription.',
                '%d lines left out: their month is already imported from a cost file for the same subscription.',
                $result['skipped'],
                'finops'
            ), $result['skipped']);
        }
        if ($result['pending']) {
            $parts[] = sprintf(
                __('Azure is preparing the cost report: read again after %s.', 'finops'),
                \Html::convDateTime($result['pending_after'])
            );
        } elseif ($result['stopped'] && $result['remaining'] > 0) {
            $parts[] = sprintf(_n(
                'The number of calls allowed is reached: %d month remains, read again to continue.',
                'The number of calls allowed is reached: %d months remain, read again to continue.',
                $result['remaining'],
                'finops'
            ), $result['remaining']);
        }
        $parts[] = sprintf(_n('%d call made.', '%d calls made.', $result['calls'], 'finops'), $result['calls']);

        return implode(' ', $parts);
    }

    /**
     * Abonnements des entités de la session, sans le secret (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => AzureTables::SUBSCRIPTIONS,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(AzureTables::SUBSCRIPTIONS, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'id'              => (int) $row['id'],
                'name'            => (string) $row['name'],
                'entities_id'     => (int) $row['entities_id'],
                'entity'          => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'tenant_id'       => (string) $row['tenant_id'],
                'client_id'       => (string) $row['client_id'],
                'subscription_id' => (string) $row['subscription_id'],
                'metric'          => (string) $row['metric'],
                'amortized'       => (string) $row['metric'] === CostDetailsClient::METRIC_AMORTIZED,
                'months'          => (int) $row['months'],
                'max_calls'       => (int) $row['max_calls'],
                'is_scheduled'    => (bool) $row['is_scheduled'],
                'read_until'      => (string) ($row['read_until'] ?? ''),
                'read_until_month' => substr((string) ($row['read_until'] ?? ''), 0, 7),
                'pending_month'   => (string) $row['pending_month'],
                'pending_after'   => (string) ($row['pending_after'] ?? ''),
                'last_calls'      => (int) $row['last_calls'],
                'keys_set'        => (string) $row['client_secret'] !== '',
                'last_read'       => (string) $row['last_read'],
                'last_success'    => (string) $row['last_success'],
                'status'          => (string) $row['last_status'],
                'failure'         => (string) $row['last_status'] === self::STATUS_ERROR
                    ? self::failureLabel((string) $row['last_message'])
                    : '',
            ];
        }

        return $rows;
    }
}
