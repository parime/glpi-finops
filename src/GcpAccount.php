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

use DbUtils;
use GLPIKey;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Gcp\BigQueryClient;
use GlpiPlugin\Finops\Gcp\BillingLines;
use GlpiPlugin\Finops\Gcp\BillingQuery;
use GlpiPlugin\Finops\Gcp\BillingTable;
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\Gcp\RecommendationPlaces;
use GlpiPlugin\Finops\Gcp\RecommendationReader;
use GlpiPlugin\Finops\Gcp\RecommenderClient;
use GlpiPlugin\Finops\Gcp\ServiceAccountKey;
use GlpiPlugin\Finops\Gcp\VmResources;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Install\GcpTables;

/**
 * Export de facturation Google Cloud lu dans BigQuery (issue #5), avec un compte de service en lecture
 * seule. Sa clé est chiffrée par GLPI et jamais réaffichée ; laissée vide à la modification, elle est
 * gardée tant que la table et le projet des requêtes ne changent pas. Gérer les connexions exige le droit de
 * configuration de GLPI ; estimer ou lancer une lecture, le droit d'import.
 *
 * Une requête BigQuery est facturée au volume lu : chaque lecture est précédée d'une exécution à blanc,
 * gratuite, et bornée par le plafond réglé (max_gib). Rien n'est appelé sans un clic.
 */
class GcpAccount extends RecordBase
{
    use ApiAccountInput;
    use RevisedCostImport;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [GcpTables::ACCOUNTS . '.service_key'];
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;
    public const DEFAULT_MONTHS = 2;
    /** Plafond de volume lu par requête, en Gio (1 Tio au plus). */
    public const MIN_GIB = 1;
    public const MAX_GIB = 1024;
    public const DEFAULT_GIB = 10;
    private const GIB = 1073741824;

    public static function getTypeName($nb = 0)
    {
        return _n('Google Cloud connection', 'Google Cloud connections', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-brand-google';
    }

    /**
     * Bornes des réglages, pour le formulaire.
     *
     * @return array<string, int>
     */
    public static function limits(): array
    {
        return [
            'min_months' => self::MIN_MONTHS, 'max_months' => self::MAX_MONTHS,
            'default_months' => self::DEFAULT_MONTHS,
            'min_gib' => self::MIN_GIB, 'max_gib' => self::MAX_GIB, 'default_gib' => self::DEFAULT_GIB,
        ];
    }

    public function prepareInputForUpdate($input)
    {
        $clean = $this->validate($input, false);
        if ($clean === false) {
            return false;
        }
        // Une autre table, période ou clé : le volume est à estimer de nouveau.
        foreach (['billing_table', 'job_project', 'months', 'service_key'] as $field) {
            if (isset($clean[$field]) && (string) $clean[$field] !== (string) $this->fields[$field]) {
                $clean['estimated_bytes'] = null;
                $clean['date_estimate'] = null;
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = $this->validateIdentity($input, $creation, __('Give the connection a name.', 'finops'));
        if ($clean === false) {
            return false;
        }
        $clean += self::boundedSettings($input, $creation);
        if ($creation || isset($input['billing_table'])) {
            $table = BillingTable::parse((string) ($input['billing_table'] ?? ''));
            if ($table === null) {
                return $this->refuse(__(
                    'Enter the full name of the table that Cloud Billing exports: '
                        . 'project.dataset.gcp_billing_export_v1_... (standard) or '
                        . 'project.dataset.gcp_billing_export_resource_v1_... (detailed).',
                    'finops'
                ));
            }
            $clean['billing_table'] = $table->name();
        }
        if ($creation || isset($input['job_project'])) {
            $clean['job_project'] = trim((string) ($input['job_project'] ?? ''));
            if (
                $clean['job_project'] !== ''
                && preg_match('/^' . BillingTable::PROJECT . '$/D', $clean['job_project']) !== 1
            ) {
                return $this->refuse(__(
                    'A project ID has 6 to 30 characters: lowercase letters, digits and hyphens.',
                    'finops'
                ));
            }
        }

        $places = self::recommendationSettings($input, $creation);
        if ($places === null) {
            return $this->refuse(__(
                'Recommendations: enter project IDs such as my-project and zones such as europe-west1-b, separated '
                    . 'by commas.',
                'finops'
            ));
        }
        $clean += $places;
        $count = fn (string $field): int => count(RecommendationPlaces::split(
            (string) ($clean[$field] ?? $this->fields[$field] ?? '')
        ));
        if (max(1, $count('reco_projects')) * $count('reco_zones') > RecommendationPlaces::MAX) {
            return $this->refuse(sprintf(
                __('Recommendations: at most %d zones in all, each zone counting once per project.', 'finops'),
                RecommendationPlaces::MAX
            ));
        }

        return $this->validateKey(trim((string) ($input['service_key'] ?? '')), $clean, $creation);
    }

    /**
     * Période et plafond de volume, ramenés dans leurs bornes.
     *
     * @param array<string, mixed> $input
     * @return array<string, int>
     */
    private static function boundedSettings(array $input, bool $creation): array
    {
        $clean = [];
        $settings = [
            'months'  => [self::MIN_MONTHS, self::MAX_MONTHS, self::DEFAULT_MONTHS],
            'max_gib' => [self::MIN_GIB, self::MAX_GIB, self::DEFAULT_GIB],
        ];
        foreach ($settings as $field => [$min, $max, $default]) {
            if ($creation || isset($input[$field])) {
                $clean[$field] = max($min, min($max, (int) ($input[$field] ?? $default)));
            }
        }

        return $clean;
    }

    /**
     * Recommandations de VM (issue #263), décochées par défaut ; null si un projet ou une zone est mal écrit.
     *
     * @param array<string, mixed> $input
     * @return array<string, int|string>|null
     */
    private static function recommendationSettings(array $input, bool $creation): ?array
    {
        $clean = [];
        if ($creation || isset($input['read_recommendations'])) {
            $clean['read_recommendations'] = (int) (bool) ($input['read_recommendations'] ?? 0);
        }
        $patterns = [
            'reco_projects' => RecommendationPlaces::projectPattern(),
            'reco_zones'    => RecommendationPlaces::ZONE,
        ];
        foreach ($patterns as $field => $pattern) {
            if ($creation || isset($input[$field])) {
                $list = RecommendationPlaces::clean((string) ($input[$field] ?? ''), $pattern);
                if ($list === null) {
                    return null;
                }
                $clean[$field] = $list;
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $clean
     * @return array<string, mixed>|false
     */
    private function validateKey(#[\SensitiveParameter] string $json, array $clean, bool $creation): array|false
    {
        if ($json !== '') {
            try {
                $key = ServiceAccountKey::fromJson($json);
            } catch (GcpException) {
                return $this->refuse(__(
                    'This is not a service account key: paste the whole content of the JSON file downloaded '
                        . 'from Google Cloud.',
                    'finops'
                ));
            }
            $clean['service_key'] = (new GLPIKey())->encrypt($key->toJson());
            $clean['client_email'] = $key->email;

            return $clean;
        }
        if ($creation) {
            return $this->refuse(__('The service account key is required.', 'finops'));
        }
        foreach (['billing_table', 'job_project', 'reco_projects'] as $field) {
            if (isset($clean[$field]) && $clean[$field] !== (string) $this->fields[$field]) {
                return $this->refuse(__(
                    'Not saved: the table or the project changed. Enter the service account key again.',
                    'finops'
                ));
            }
        }

        return $clean;
    }

    private function billingTable(): BillingTable
    {
        return BillingTable::parse((string) $this->fields['billing_table'])
            ?? throw new GcpException(GcpException::R_NOT_FOUND);
    }

    private function key(): ServiceAccountKey
    {
        return ServiceAccountKey::fromJson(
            (string) (new GLPIKey())->decrypt((string) $this->fields['service_key'])
        );
    }

    /**
     * Recommandations de Google sur les machines virtuelles (issue #263), reliées aux ressources déjà
     * importées. N'écrit rien.
     *
     * @param int $calls Appels faits, même en cas d'échec.
     * @return array{rows: list<array<string, mixed>>, rejected: int,
     *     places: list<array{project: string, zone: string}>}
     */
    public function recommendations(int $maxCalls, int &$calls, ?AzureTransport $transport = null): array
    {
        $key = $this->key();
        $machines = new VmResources((int) $this->fields['entities_id']);
        $places = RecommendationPlaces::build(
            (string) $this->fields['reco_projects'],
            (string) $this->fields['reco_zones'],
            $key->project,
            $machines->places()
        );
        $client = new RecommenderClient($transport ?? new GuzzleAzureTransport(), $key, time(), $maxCalls);
        try {
            $parsed = (new RecommendationReader($client))->read($places);
        } finally {
            $calls = $client->calls();
        }

        return [
            'rows' => $machines->link($parsed['rows']), 'rejected' => $parsed['rejected'], 'places' => $places,
        ];
    }

    private function client(?AzureTransport $transport): BigQueryClient
    {
        $key = $this->key();
        $project = (string) $this->fields['job_project'];

        return new BigQueryClient(
            $transport ?? new GuzzleAzureTransport(),
            $key,
            $project !== '' ? $project : $key->project,
            time()
        );
    }

    public function maxBytes(): int
    {
        return max(self::MIN_GIB, min(self::MAX_GIB, (int) $this->fields['max_gib'])) * self::GIB;
    }

    /**
     * Requête, emplacement du jeu de données et volume qu'elle lirait. Refuse une table sans partition
     * par date d'arrivée (timePartitioning sans « field ») : le filtre ne réduirait rien.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private function dryRun(BigQueryClient $client, ?string $today): array
    {
        $table = $this->billingTable();
        $description = $client->table($table);
        $partition = $description['timePartitioning'] ?? null;
        if (!is_array($partition) || (string) ($partition['field'] ?? '') !== '') {
            throw new GcpException(GcpException::R_PARTITION);
        }
        $location = (string) ($description['location'] ?? '');
        $month = BillingQuery::firstMonth($today ?? gmdate('Y-m-d'), max(1, (int) $this->fields['months']));
        $sql = BillingQuery::sql($table, $month);
        $bytes = $client->estimate($sql, $location);
        $this->writeStatus([
            'estimated_bytes' => $bytes,
            'date_estimate'   => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        return [$sql, $location, $bytes];
    }

    /**
     * Volume qu'une lecture lirait, sans la lancer : sert aussi de test de la connexion (clé, lecture de
     * la table, droit de lancer une requête). Gratuit d'après Google, n'importe rien.
     *
     * @return array{ok: bool, message: string, bytes: int, limit: int, over: bool}
     */
    public function estimate(?AzureTransport $transport = null, ?string $today = null): array
    {
        $limit = $this->maxBytes();
        try {
            [, , $bytes] = $this->dryRun($this->client($transport), $today);
        } catch (GcpException $e) {
            return ['ok' => false, 'message' => $e->label(), 'bytes' => 0, 'limit' => $limit, 'over' => false];
        }

        return ['ok' => true, 'message' => '', 'bytes' => $bytes, 'limit' => $limit, 'over' => $bytes > $limit];
    }

    /**
     * Relit les mois de facturation réglés, importe les lignes nouvelles et corrige les montants révisés,
     * sauf dans un mois clos. Une lecture en échec n'écrit aucune ligne. Les mois d'un projet déjà
     * importés d'une autre source (FOCUS, CSV, autre type d'export) sont écartés.
     *
     * @param string|null $today Jour courant UTC (tests).
     * @return array{ok: bool, message: string, created: int, known: int, corrected: int, rejected: int,
     *     frozen: int, skipped: int, bytes: int}
     */
    public function readCosts(?AzureTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $lines = new BillingLines();
        try {
            $client = $this->client($transport);
            [$sql, $location, $bytes] = $this->dryRun($client, $today);
            if ($bytes > $this->maxBytes()) {
                throw new GcpException(GcpException::R_VOLUME);
            }
            $billed = $client->readRows($sql, $location, $this->maxBytes(), $lines->add(...));
        } catch (GcpException $e) {
            $this->readFailed($e->reason, $now);

            return ['ok' => false, 'message' => $e->label(), 'created' => 0, 'known' => 0, 'corrected' => 0,
                'rejected' => 0, 'frozen' => 0, 'skipped' => 0, 'bytes' => 0];
        }
        $parsed = $lines->result();
        $kind = $this->billingTable()->kind();
        $kept = CostImporter::withoutOtherSources(
            $parsed['rows'],
            (int) $this->fields['entities_id'],
            [$kind],
            BillingLines::PROVIDER
        );
        $skipped = count($parsed['rows']) - count($kept);
        $result = $this->importRevised(['rows' => $kept, 'rejected' => $parsed['rejected']], $kind, $now);
        $this->writeStatus(['last_bytes' => $billed]);

        return $result + ['skipped' => $skipped, 'bytes' => $billed];
    }

    /**
     * @param array{bytes: int, limit: int, over: bool, ...} $result
     */
    public static function estimateSummary(array $result): string
    {
        return sprintf(
            $result['over']
                ? __('A read would scan %1$s, more than the limit of %2$s: it will be refused.', 'finops')
                : __('A read would scan %1$s (limit: %2$s). Nothing was read or billed.', 'finops'),
            \Toolbox::getSize($result['bytes']),
            \Toolbox::getSize($result['limit'])
        );
    }

    /**
     * @param array{created: int, known: int, corrected: int, rejected: int, frozen: int, skipped: int,
     *     bytes: int, ...} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [
            sprintf(
                __('Google Cloud read: %1$d new lines, %2$d already known, %3$d amounts corrected.', 'finops'),
                $result['created'],
                $result['known'],
                $result['corrected']
            ),
            sprintf(__('Volume billed by BigQuery: %s.', 'finops'), \Toolbox::getSize($result['bytes'])),
        ];
        if ($result['skipped'] > 0) {
            $parts[] = self::skippedMessage($result['skipped']);
        }
        if ($result['frozen'] > 0) {
            $parts[] = sprintf(_n(
                '%d line belongs to a closed month and was not imported.',
                '%d lines belong to a closed month and were not imported.',
                $result['frozen'],
                'finops'
            ), $result['frozen']);
        }
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(__('Unreadable lines left out: %d.', 'finops'), $result['rejected']);
        }

        return implode(' ', $parts);
    }

    /** Lignes écartées, par l'API comme par fichier. */
    public static function skippedMessage(int $skipped): string
    {
        return sprintf(_n(
            '%d line left out: its month is already imported from another source for the same project.',
            '%d lines left out: their month is already imported from another source for the same project.',
            $skipped,
            'finops'
        ), $skipped);
    }

    /**
     * Requêtes à lancer dans la console de Google pour un import par fichier, avec un nom de table
     * d'exemple à remplacer.
     *
     * @return list<array{detailed: bool, sql: string}>
     */
    public static function exampleQueries(?string $today = null): array
    {
        $queries = [];
        $month = BillingQuery::firstMonth($today ?? gmdate('Y-m-d'), self::DEFAULT_MONTHS);
        foreach (['', '_resource'] as $detail) {
            $name = 'my-project.my_dataset.gcp_billing_export' . $detail . '_v1_XXXXXX_XXXXXX_XXXXXX';
            $table = BillingTable::parse($name);
            if ($table !== null) {
                $queries[] = ['detailed' => $table->detailed, 'sql' => BillingQuery::sql($table, $month)];
            }
        }

        return $queries;
    }

    /**
     * Connexions des entités de la session, sans leur clé (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'billing_table', 'job_project', 'client_email', 'months',
                'max_gib', 'read_recommendations', 'reco_projects', 'reco_zones', 'estimated_bytes',
                'date_estimate', 'last_bytes', 'last_read', 'last_success',
                'last_status AS status', 'last_message', 'service_key'],
            'FROM'   => GcpTables::ACCOUNTS,
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria(GcpTables::ACCOUNTS, '', '', false),
            'ORDER'  => 'name',
        ]);
        foreach ($iterator as $row) {
            $row['keys_set'] = (string) $row['service_key'] !== '';
            $row['entity'] = \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']);
            $table = BillingTable::parse((string) $row['billing_table']);
            $row['detailed'] = $table !== null && $table->detailed;
            $row['estimated'] = $row['estimated_bytes'] !== null;
            $row['over'] = (int) $row['estimated_bytes'] > (int) $row['max_gib'] * self::GIB;
            $row['estimate'] = \Toolbox::getSize((int) $row['estimated_bytes']);
            $row['billed'] = $row['last_bytes'] === null ? '' : \Toolbox::getSize((int) $row['last_bytes']);
            $row['failure'] = $row['status'] === OvhAccount::STATUS_ERROR
                ? (new GcpException((string) $row['last_message']))->label()
                : '';
            unset($row['service_key'], $row['last_message'], $row['estimated_bytes'], $row['last_bytes']);
            $rows[] = $row;
        }

        return $rows;
    }
}
