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
use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CeTransport;
use GlpiPlugin\Finops\Aws\CostExplorerClient;
use GlpiPlugin\Finops\Aws\CostExplorerReader;
use GlpiPlugin\Finops\Aws\GuzzleCeTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AwsTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Source\AwsCostExplorerSource;
use Session;

/**
 * Compte AWS lu par l'API Cost Explorer (issue #3, seconde phase). L'identifiant de clé d'accès et
 * la clé secrète sont chiffrés par GLPI et ne sont jamais réaffichés ; un champ laissé vide à la
 * modification garde la valeur enregistrée. Gérer les comptes et tester la connexion exigent le
 * droit de configuration de GLPI ; lancer une lecture, le droit d'import du plugin.
 *
 * Chaque appel à Cost Explorer est facturé par AWS (0,01 USD par requête paginée) : une lecture
 * ne redemande que les jours pas encore lus de façon définitive (read_until), et s'arrête au nombre
 * d'appels réglé (max_calls).
 */
class AwsAccount extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const SECRETS = ['access_key_id', 'secret_access_key'];
    /** Colonnes chiffrées par GLPIKey, déclarées dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [
        AwsTables::ACCOUNTS . '.access_key_id',
        AwsTables::ACCOUNTS . '.secret_access_key',
    ];
    /** Cost Explorer donne le mois en cours et 13 mois d'historique ; 12 mois lus au plus. */
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;
    public const MIN_CALLS = 1;
    public const MAX_CALLS = 20;
    public const DEFAULT_CALLS = 5;
    /** Prix d'un appel annoncé par AWS, en USD. */
    public const CALL_PRICE_USD = 0.01;

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public const CRON_NAME = 'awscostexplorer';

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
        ];
    }

    public static function getTypeName($nb = 0)
    {
        return _n('AWS account', 'AWS accounts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-brand-aws';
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
        // Nouvelle période ou nouvelles clés : la prochaine lecture repart du début de la période.
        $months = isset($input['months']) && (int) $input['months'] !== (int) ($this->fields['months'] ?? 0);
        if ($months || isset($input['access_key_id']) || isset($input['secret_access_key'])) {
            $input['read_until'] = null;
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
                return $this->refuse(__('Give the account a name.', 'finops'));
            }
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
        $patterns = [
            'access_key_id'     => CostExplorerClient::ACCESS_KEY_PATTERN,
            'secret_access_key' => CostExplorerClient::SECRET_PATTERN,
        ];
        foreach ($patterns as $field => $pattern) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($value === '') {
                if ($creation) {
                    return $this->refuse(__('The access key ID and the secret access key are required.', 'finops'));
                }
                continue;
            }
            if (preg_match($pattern, $value) !== 1) {
                return $this->refuse($field === 'access_key_id'
                    ? __('An access key ID has 16 to 128 letters, digits or underscores.', 'finops')
                    : __('A secret access key has at least 16 characters, without spaces.', 'finops'));
            }
            $clean[$field] = (new GLPIKey())->encrypt($value);
        }

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    private function client(?CeTransport $transport): CostExplorerClient
    {
        $key = new GLPIKey();

        return new CostExplorerClient(
            $transport ?? new GuzzleCeTransport(),
            (string) $key->decrypt((string) $this->fields['access_key_id']),
            (string) $key->decrypt((string) $this->fields['secret_access_key']),
            max(self::MIN_CALLS, min(self::MAX_CALLS, (int) $this->fields['max_calls']))
        );
    }

    /**
     * Premier et dernier jour (exclu) à demander : depuis le début de la période réglée, ou depuis
     * la fin des jours déjà lus de façon définitive, jusqu'à aujourd'hui (UTC, exclu : Cost
     * Explorer refuse un début postérieur à la date du jour).
     *
     * @return array{0: string, 1: string}
     */
    public function period(string $today): array
    {
        $months = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) $this->fields['months']));
        $start = date('Y-m-01', (int) strtotime(substr($today, 0, 7) . '-01 -' . ($months - 1) . ' months'));
        $until = (string) ($this->fields['read_until'] ?? '');
        if ($until !== '' && $until > $start) {
            $start = $until;
        }

        return [$start, $today];
    }

    /**
     * Lit Cost Explorer et importe les jours nouveaux et définitifs. Une lecture en échec n'écrit
     * aucune ligne et garde la date de la dernière lecture réussie ; seul son motif est enregistré.
     * Les jours d'un compte AWS déjà importés d'un fichier CUR (même mois, même numéro de compte,
     * même entité) sont écartés pour ne pas compter deux fois les mêmes coûts.
     *
     * @return array{ok: bool, message: string, created: int, known: int, skipped: int, estimated: int,
     *     calls: int}
     */
    public function readCosts(?CeTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $id = (int) $this->getID();
        [$start, $end] = $this->period($today ?? gmdate('Y-m-d'));
        $empty = ['ok' => true, 'message' => '', 'created' => 0, 'known' => 0, 'skipped' => 0, 'estimated' => 0,
            'calls' => 0];
        if ($start >= $end) {
            // Rien de nouveau à demander : aucun appel, donc rien de facturé.
            return $empty;
        }
        $client = null;
        try {
            $client = $this->client($transport);
            $parsed = (new CostExplorerReader($client))->read($start, $end);
        } catch (AwsException $e) {
            $this->writeStatus($id, [
                'last_read'    => $now,
                'last_status'  => self::STATUS_ERROR,
                'last_message' => $e->reason,
                'last_calls'   => $client?->calls() ?? 0,
            ]);

            return ['ok' => false, 'message' => $e->label()] + $empty;
        }
        $entity = (int) $this->fields['entities_id'];
        $kept = self::withoutFileMonths($parsed['rows'], $entity);
        $result = (new CostImporter())->import(
            ['rows' => $kept, 'rejected' => $parsed['rejected']],
            $entity,
            (string) $this->fields['name'],
            AwsCostExplorerSource::KEY
        );
        $this->writeStatus($id, [
            'read_until'                   => $parsed['final_until'],
            'last_read'                    => $now,
            'last_success'                 => $now,
            'last_status'                  => self::STATUS_OK,
            'last_message'                 => '',
            'last_calls'                   => $client->calls(),
            'plugin_finops_costimports_id' => $result['import'],
        ]);

        return [
            'ok'        => true,
            'message'   => '',
            'created'   => $result['created'],
            'known'     => $result['known'],
            'skipped'   => count($parsed['rows']) - count($kept),
            'estimated' => $parsed['estimated'],
            'calls'     => $client->calls(),
        ];
    }

    /**
     * Un seul appel, sur la journée d'hier, sans regroupement : vérifie les clés et le droit
     * ce:GetCostAndUsage. N'écrit rien.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?CeTransport $transport = null, ?string $today = null): array
    {
        $today ??= gmdate('Y-m-d');
        $yesterday = date('Y-m-d', (int) strtotime($today . ' -1 day'));
        try {
            $answer = $this->client($transport)->getCostAndUsage([
                'TimePeriod'  => ['Start' => $yesterday, 'End' => $today],
                'Granularity' => 'DAILY',
                'Metrics'     => [CostExplorerReader::METRIC],
            ]);
        } catch (AwsException $e) {
            return ['ok' => false, 'message' => $e->label()];
        }
        if (!is_array($answer['ResultsByTime'] ?? null)) {
            return ['ok' => false, 'message' => (new AwsException(AwsException::R_RESPONSE))->label()];
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Lignes lues sans celles d'un (compte AWS, mois) déjà présent dans l'entité par un import
     * d'une autre source que Cost Explorer (fichier CUR, CSV ou FOCUS).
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
        $iterator = $DB->request([
            'SELECT'     => [$lines . '.account', $lines . '.usage_month'],
            'DISTINCT'   => true,
            'FROM'       => $lines,
            'INNER JOIN' => [$imports => ['ON' => [$lines => 'plugin_finops_costimports_id', $imports => 'id']]],
            'WHERE'      => [
                $lines . '.entities_id' => $entity,
                $lines . '.provider'    => CostExplorerReader::PROVIDER,
                $lines . '.account'     => array_values(array_unique(array_column($rows, 'account'))),
                $lines . '.usage_month' => array_values(array_unique(array_column($rows, 'usage_month'))),
                'NOT'                   => [$imports . '.source' => AwsCostExplorerSource::KEY],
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

        $DB->update(AwsTables::ACCOUNTS, $values, ['id' => $id]);
        $this->fields = $values + $this->fields;
    }

    /** Message traduit du dernier échec enregistré. */
    public static function failureLabel(string $reason): string
    {
        return (new AwsException($reason))->label();
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __(
                'Reads the AWS costs (Cost Explorer, paid calls) of the accounts marked for it',
                'finops'
            )]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les comptes cochés « lecture planifiée ».
     * Un compte dont tous les jours avant le mois en cours sont déjà lus de façon définitive n'est
     * pas appelé (aucun nouveau jour définitif possible avant la clôture du mois par AWS).
     */
    public static function cronAwscostexplorer(CronTask $task): int
    {
        global $DB;

        $firstOfMonth = gmdate('Y-m-01');
        $read = 0;
        $created = 0;
        $iterator = $DB->request(['FROM' => AwsTables::ACCOUNTS, 'WHERE' => ['is_scheduled' => 1], 'ORDER' => 'id']);
        foreach ($iterator as $row) {
            if ((string) ($row['read_until'] ?? '') >= $firstOfMonth) {
                continue;
            }
            $account = new self();
            if (!$account->getFromDB((int) $row['id'])) {
                continue;
            }
            $result = $account->readCosts();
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
     * Bilan traduit d'une lecture réussie : lignes nouvelles et connues, appels payants faits,
     * lignes écartées (mois déjà importé d'un fichier) et jours encore estimés.
     *
     * @param array{created: int, known: int, skipped: int, estimated: int, calls: int} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [
            sprintf(
                __('AWS read: %1$d new lines, %2$d already known.', 'finops'),
                $result['created'],
                $result['known']
            ),
            sprintf(_n('%d paid call made.', '%d paid calls made.', $result['calls'], 'finops'), $result['calls']),
        ];
        if ($result['skipped'] > 0) {
            $parts[] = sprintf(_n(
                '%d line left out: its month is already imported from a cost file for the same AWS account.',
                '%d lines left out: their month is already imported from a cost file for the same AWS account.',
                $result['skipped'],
                'finops'
            ), $result['skipped']);
        }
        if ($result['estimated'] > 0) {
            $parts[] = sprintf(_n(
                '%d day still estimated by AWS will be read later.',
                '%d days still estimated by AWS will be read later.',
                $result['estimated'],
                'finops'
            ), $result['estimated']);
        }

        return implode(' ', $parts);
    }

    /**
     * Comptes des entités de la session, sans aucune clé (seulement leur présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => AwsTables::ACCOUNTS,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(AwsTables::ACCOUNTS, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $keys = 0;
            foreach (self::SECRETS as $field) {
                $keys += (string) $row[$field] !== '' ? 1 : 0;
            }
            $rows[] = [
                'id'           => (int) $row['id'],
                'name'         => (string) $row['name'],
                'entities_id'  => (int) $row['entities_id'],
                'entity'       => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'months'       => (int) $row['months'],
                'max_calls'    => (int) $row['max_calls'],
                'max_cost'     => \Html::formatNumber((int) $row['max_calls'] * self::CALL_PRICE_USD, false, 2),
                'is_scheduled' => (bool) $row['is_scheduled'],
                'read_until'   => (string) ($row['read_until'] ?? ''),
                'last_calls'   => (int) $row['last_calls'],
                'keys_set'     => $keys === count(self::SECRETS),
                'last_read'    => (string) $row['last_read'],
                'last_success' => (string) $row['last_success'],
                'status'       => (string) $row['last_status'],
                'failure'      => (string) $row['last_status'] === self::STATUS_ERROR
                    ? self::failureLabel((string) $row['last_message'])
                    : '',
            ];
        }

        return $rows;
    }
}
