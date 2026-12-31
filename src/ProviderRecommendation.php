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

use CommonDBTM;
use CronTask;
use DbUtils;
use Glpi\Application\View\TemplateRenderer;
use GLPIKey;
use GlpiPlugin\Finops\Aws\AwsException;
use GlpiPlugin\Finops\Aws\CeTransport;
use GlpiPlugin\Finops\Aws\CohRecommendationReader;
use GlpiPlugin\Finops\Aws\CostOptimizationHubClient;
use GlpiPlugin\Finops\Aws\GuzzleCeTransport;
use GlpiPlugin\Finops\Azure\AdvisorReader;
use GlpiPlugin\Finops\Azure\AzureException;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\CostDetailsClient;
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\AwsTables;
use GlpiPlugin\Finops\Install\AzureTables;
use GlpiPlugin\Finops\Gcp\BillingLines;
use GlpiPlugin\Finops\Gcp\GcpException;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\GcpTables;
use GlpiPlugin\Finops\Install\RecommendationTables;
use Session;
use Ticket;
use User;

/**
 * Recommandations d'économies des fournisseurs (issue #132), lues en lecture seule d'AWS Cost
 * Optimization Hub, d'Azure Advisor et de Google Cloud Recommender (#263) avec les identifiants des comptes
 * AWS (#3), des abonnements Azure (#4) et des connexions Google Cloud (#5) où la case « lire les
 * recommandations » est cochée.
 *
 * Chaque recommandation est rattachée à la ressource FinOps de même fournisseur et de même
 * identifiant dans l'entité du compte (et donc à l'actif GLPI qui lui est lié), et suivie dans
 * GLPI : à étudier, retenue, écartée avec un motif. Un ticket est proposé, jamais créé tout seul ;
 * rien n'est appliqué chez le fournisseur. Les économies sont données par devise, jamais
 * additionnées entre devises.
 *
 * Droits : lire, droit READ du plugin et entités de la session ; changer le statut, droit UPDATE du
 * plugin et entité de la recommandation ; lancer une lecture, droit d'import (CREATE) du plugin et
 * entité du compte ; ticket, droit de créer un ticket.
 */
class ProviderRecommendation extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public const SOURCE_AWS = 'aws_coh';
    public const SOURCE_AZURE = 'azure_advisor';
    public const SOURCE_GCP = 'gcp_recommender';
    public const SOURCES = [
        self::SOURCE_AWS   => AwsTables::ACCOUNTS,
        self::SOURCE_AZURE => AzureTables::SUBSCRIPTIONS,
        self::SOURCE_GCP   => GcpTables::ACCOUNTS,
    ];

    /** Service de chaque fournisseur (nom propre) et son icône. */
    private const SERVICES = [
        self::SOURCE_AWS   => ['AWS Cost Optimization Hub', 'ti ti-brand-aws'],
        self::SOURCE_AZURE => ['Azure Advisor', 'ti ti-brand-azure'],
        self::SOURCE_GCP   => ['Google Cloud Recommender', 'ti ti-brand-google'],
    ];

    /** Icône de chaque fournisseur (valeur enregistrée). */
    private const PROVIDER_ICONS = [
        'aws'                  => 'ti ti-brand-aws',
        'azure'                => 'ti ti-brand-azure',
        BillingLines::PROVIDER => 'ti ti-brand-google',
        M365Savings::PROVIDER  => 'ti ti-license',
    ];

    /** Appels par lecture : pages de Cost Optimization Hub ; jeton puis pages d'Azure Advisor. */
    public const AWS_MAX_CALLS = 10;
    public const AZURE_MAX_CALLS = 21;
    /** Google : deux recommandeurs par zone, et des pages, sous le quota gratuit de 100 appels par jour. */
    public const GCP_MAX_CALLS = 45;

    public const MAX_REASON = 2000;
    public const MAX_ROWS = 500;

    public const READ_OK = 'ok';
    public const READ_ERROR = 'error';

    public const CRON_NAME = 'providerrecommendations';

    public static function getTypeName($nb = 0)
    {
        return _n('Provider recommendation', 'Provider recommendations', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-pig-money';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_RECOMMENDATIONS, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** Lancer une lecture : droit d'import du plugin. */
    public static function canLaunchRead(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    /** Proposer un ticket : droit de créer des tickets dans GLPI. */
    public static function canPropose(): bool
    {
        return (bool) Session::haveRight(Ticket::$rightname, CREATE);
    }

    /**
     * Libellés, icônes et couleurs des états affichés.
     *
     * @return array<string, array{label: string, icon: string, kind: string}>
     */
    public static function states(): array
    {
        return [
            RecommendationMath::STATUS_REVIEW    => [
                'label' => __('To review', 'finops'), 'icon' => 'ti ti-eye', 'kind' => 'warning',
            ],
            RecommendationMath::STATUS_ACCEPTED  => [
                'label' => __('Accepted', 'finops'), 'icon' => 'ti ti-thumb-up', 'kind' => 'info',
            ],
            RecommendationMath::STATE_ACHIEVED   => [
                'label' => __('Achieved', 'finops'), 'icon' => 'ti ti-circle-check', 'kind' => 'ok',
            ],
            RecommendationMath::STATUS_DISMISSED => [
                'label' => __('Dismissed', 'finops'), 'icon' => 'ti ti-ban', 'kind' => 'neutral',
            ],
            RecommendationMath::STATE_GONE       => [
                'label' => __('No longer proposed', 'finops'), 'icon' => 'ti ti-archive', 'kind' => 'neutral',
            ],
        ];
    }

    /**
     * Sources lues : comptes AWS, abonnements Azure et connexions Google Cloud des entités de la session, avec la case
     * « lire les recommandations » et l'état de leur dernière lecture (aucun secret).
     *
     * @return list<array<string, mixed>>
     */
    public static function sources(): array
    {
        global $DB;

        $sources = [];
        foreach (self::SOURCES as $source => $table) {
            if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'read_recommendations')) {
                continue;
            }
            $iterator = $DB->request([
                'FROM'  => $table,
                'WHERE' => ['read_recommendations' => 1]
                    + (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
                'ORDER' => 'name',
            ]);
            foreach ($iterator as $row) {
                $error = (string) $row['reco_status'] === self::READ_ERROR;
                $sources[] = [
                    'source'    => $source,
                    'id'        => (int) $row['id'],
                    'name'      => (string) $row['name'],
                    'entity'    => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                    'provider'  => self::SERVICES[$source][0],
                    'icon'      => self::SERVICES[$source][1],
                    'last_read' => (string) ($row['reco_last_read'] ?? ''),
                    'status'    => (string) $row['reco_status'],
                    'count'     => (int) $row['reco_count'],
                    'failure'   => $error ? self::failureLabel($source, (string) $row['reco_message']) : '',
                ];
            }
        }

        return $sources;
    }

    /** Message traduit du dernier échec enregistré d'une source. */
    public static function failureLabel(string $source, string $reason): string
    {
        return match ($source) {
            self::SOURCE_AWS => (new AwsException($reason))->label(),
            self::SOURCE_GCP => GcpException::fromSaved($reason)->label(),
            default          => (new AzureException($reason))->label(),
        };
    }

    /** Compte vide de la source demandée, à charger ; null si la source est inconnue. */
    public static function sourceItem(string $source): AwsAccount|AzureSubscription|GcpAccount|null
    {
        return match ($source) {
            self::SOURCE_AWS   => new AwsAccount(),
            self::SOURCE_AZURE => new AzureSubscription(),
            self::SOURCE_GCP   => new GcpAccount(),
            default            => null,
        };
    }

    /**
     * Lit les recommandations d'un compte, selon son fournisseur.
     *
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    public static function read(AwsAccount|AzureSubscription|GcpAccount $item): array
    {
        return match (true) {
            $item instanceof AwsAccount => self::readAws($item),
            $item instanceof GcpAccount => self::readGcp($item),
            default                     => self::readAzure($item),
        };
    }

    /**
     * Lit les recommandations d'une connexion Google Cloud (Recommender, issue #263).
     *
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    public static function readGcp(GcpAccount $account, ?AzureTransport $transport = null): array
    {
        $calls = 0;
        try {
            $parsed = $account->recommendations(self::GCP_MAX_CALLS, $calls, $transport);
        } catch (GcpException $e) {
            return self::failed(self::SOURCE_GCP, $account, $e->saved(), $e->label(), $calls);
        }

        return self::succeeded(
            self::SOURCE_GCP,
            $account,
            $parsed,
            $calls,
            self::notRead((int) $account->getID(), $parsed['places'])
        );
    }

    /**
     * Recommandations de Google déjà connues dans un projet ou une zone qui n'est plus interrogé : personne
     * ne sait si elles tiennent encore, elles ne doivent pas passer pour réalisées.
     *
     * @param list<array{project: string, zone: string}> $places
     * @return list<string> Identifiants du fournisseur.
     */
    private static function notRead(int $sourceId, array $places): array
    {
        global $DB;

        $read = array_map(static fn (array $place): string => $place['project'] . '/' . $place['zone'], $places);
        $left = [];
        $iterator = $DB->request([
            'SELECT' => ['external_id', 'account', 'region'],
            'FROM'   => RecommendationTables::RECOMMENDATIONS,
            'WHERE'  => ['source' => self::SOURCE_GCP, 'source_id' => $sourceId, 'is_active' => 1],
        ]);
        foreach ($iterator as $row) {
            if (!in_array($row['account'] . '/' . $row['region'], $read, true)) {
                $left[] = (string) $row['external_id'];
            }
        }

        return $left;
    }

    /**
     * Lit les recommandations d'un compte AWS (Cost Optimization Hub).
     *
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    public static function readAws(AwsAccount $account, ?CeTransport $transport = null): array
    {
        $client = null;
        try {
            $key = new GLPIKey();
            $client = new CostOptimizationHubClient(
                $transport ?? new GuzzleCeTransport(),
                (string) $key->decrypt((string) $account->fields['access_key_id']),
                (string) $key->decrypt((string) $account->fields['secret_access_key']),
                self::AWS_MAX_CALLS
            );
            $parsed = (new CohRecommendationReader($client))->read();
        } catch (AwsException $e) {
            return self::failed(self::SOURCE_AWS, $account, $e->reason, $e->label(), $client?->calls() ?? 0);
        }

        return self::succeeded(self::SOURCE_AWS, $account, $parsed, $client->calls());
    }

    /**
     * Lit les recommandations de coût d'un abonnement Azure (Azure Advisor).
     *
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    public static function readAzure(AzureSubscription $subscription, ?AzureTransport $transport = null): array
    {
        $client = null;
        try {
            $client = new CostDetailsClient(
                $transport ?? new GuzzleAzureTransport(),
                (string) $subscription->fields['tenant_id'],
                (string) $subscription->fields['client_id'],
                (string) (new GLPIKey())->decrypt((string) $subscription->fields['client_secret']),
                (string) $subscription->fields['subscription_id'],
                self::AZURE_MAX_CALLS
            );
            $parsed = (new AdvisorReader($client, (string) $subscription->fields['subscription_id']))->read();
        } catch (AzureException $e) {
            return self::failed(self::SOURCE_AZURE, $subscription, $e->reason, $e->label(), $client?->calls() ?? 0);
        }

        return self::succeeded(self::SOURCE_AZURE, $subscription, $parsed, $client->calls());
    }

    /**
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    private static function failed(string $source, CommonDBTM $item, string $reason, string $label, int $calls): array
    {
        self::writeReadStatus($source, (int) $item->getID(), [
            'reco_last_read' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'reco_status'    => self::READ_ERROR,
            'reco_message'   => $reason,
        ]);

        return ['ok' => false, 'message' => $label, 'created' => 0, 'updated' => 0, 'closed' => 0, 'rejected' => 0,
            'calls' => $calls];
    }

    /**
     * @param array{rows: list<array<string, mixed>>, rejected: int, ...} $parsed
     * @param list<string> $unverified Voir sync().
     * @return array{ok: bool, message: string, created: int, updated: int, closed: int, rejected: int, calls: int}
     */
    private static function succeeded(
        string $source,
        CommonDBTM $item,
        array $parsed,
        int $calls,
        array $unverified = []
    ): array {
        $entity = (int) $item->fields['entities_id'];
        $result = self::sync($source, (int) $item->getID(), $entity, $parsed['rows'], $unverified);
        self::writeReadStatus($source, (int) $item->getID(), [
            'reco_last_read' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'reco_status'    => self::READ_OK,
            'reco_message'   => '',
            'reco_count'     => count($parsed['rows']),
        ]);

        return ['ok' => true, 'message' => ''] + $result + ['rejected' => $parsed['rejected'], 'calls' => $calls];
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function writeReadStatus(string $source, int $id, array $values): void
    {
        global $DB;

        $DB->update(self::SOURCES[$source], $values, ['id' => $id]);
    }

    /**
     * Enregistre les recommandations lues d'une source : nouvelles ajoutées, connues mises à jour
     * (le suivi dans GLPI est gardé), absentes de la lecture marquées « plus proposées ». Chaque
     * recommandation est rattachée à la ressource FinOps de même identifiant dans l'entité.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $unverified Identifiants absents de $rows faute d'avoir été vérifiés : laissés tels quels.
     * @return array{created: int, updated: int, closed: int}
     */
    public static function sync(
        string $source,
        int $sourceId,
        int $entity,
        array $rows,
        array $unverified = []
    ): array {
        global $DB;

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $known = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'external_key', 'is_active'],
            'FROM'   => RecommendationTables::RECOMMENDATIONS,
            'WHERE'  => ['source' => $source, 'source_id' => $sourceId],
        ]);
        foreach ($iterator as $row) {
            $known[(string) $row['external_key']] = (int) $row['id'];
        }
        $resources = self::resourcesFor($entity, $rows);
        $created = 0;
        $updated = 0;
        $seen = array_fill_keys(array_map(RecommendationMath::key(...), $unverified), true);
        foreach ($rows as $row) {
            $key = RecommendationMath::key((string) $row['external_id']);
            $seen[$key] = true;
            $resource = 0;
            foreach ((array) $row['resources'] as $candidate) {
                $resource = $resources[$row['provider'] . "\x1F" . mb_strtolower((string) $candidate)] ?? 0;
                if ($resource > 0) {
                    break;
                }
            }
            $values = [
                'entities_id'                => $entity,
                'external_id'                => (string) $row['external_id'],
                'provider'                   => (string) $row['provider'],
                'account'                    => (string) $row['account'],
                'region'                     => (string) $row['region'],
                'resource'                   => mb_substr((string) $row['resource'], 0, 255),
                'resource_type'              => (string) $row['resource_type'],
                'action'                     => (string) $row['action'],
                'summary'                    => (string) $row['summary'],
                'target'                     => (string) $row['target'],
                'effort'                     => (string) $row['effort'],
                'monthly_savings'            => $row['monthly_savings'] === ''
                    ? null
                    : (string) $row['monthly_savings'],
                'currency'                   => (string) $row['currency'],
                'provider_status'            => (string) $row['provider_status'],
                'refreshed'                  => $row['refreshed'] === '' ? null : (string) $row['refreshed'],
                'is_active'                  => 1,
                'last_seen'                  => $now,
                'plugin_finops_resources_id' => $resource,
                'date_mod'                   => $now,
            ];
            if (isset($known[$key])) {
                $DB->update(RecommendationTables::RECOMMENDATIONS, $values, ['id' => $known[$key]]);
                $updated++;
                continue;
            }
            $DB->insert(RecommendationTables::RECOMMENDATIONS, $values + [
                'source'        => $source,
                'source_id'     => $sourceId,
                'external_key'  => $key,
                'first_seen'    => $now,
                'status'        => RecommendationMath::STATUS_REVIEW,
                'date_creation' => $now,
            ]);
            $created++;
        }
        $gone = array_values(array_diff_key($known, $seen));
        $closed = 0;
        if ($gone !== []) {
            $closed = countElementsInTable(RecommendationTables::RECOMMENDATIONS, ['id' => $gone, 'is_active' => 1]);
            $DB->update(RecommendationTables::RECOMMENDATIONS, ['is_active' => 0, 'date_mod' => $now], ['id' => $gone]);
        }

        return ['created' => $created, 'updated' => $updated, 'closed' => $closed];
    }

    /**
     * Ressources FinOps de l'entité citées par les recommandations, par « fournisseur, identifiant
     * en minuscules » (identifiants Azure de casse variable, ARN ou identifiant court chez AWS).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, int>
     */
    private static function resourcesFor(int $entity, array $rows): array
    {
        global $DB;

        $byProvider = [];
        foreach ($rows as $row) {
            foreach ((array) $row['resources'] as $candidate) {
                $byProvider[(string) $row['provider']][] = (string) $candidate;
            }
        }
        $map = [];
        foreach ($byProvider as $provider => $candidates) {
            foreach (array_chunk(array_values(array_unique($candidates)), 500) as $chunk) {
                $iterator = $DB->request([
                    'SELECT' => ['id', 'resource'],
                    'FROM'   => CostTables::RESOURCES,
                    'WHERE'  => ['entities_id' => $entity, 'provider' => $provider, 'resource' => $chunk],
                ]);
                foreach ($iterator as $resource) {
                    $map[$provider . "\x1F" . mb_strtolower((string) $resource['resource'])] = (int) $resource['id'];
                }
            }
        }

        return $map;
    }

    /**
     * Recommandations des entités de la session, avec leur état, leur ressource, leur actif et leur
     * ticket, les plus grandes économies d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(string $state = '', string $provider = ''): array
    {
        global $DB;

        $table = RecommendationTables::RECOMMENDATIONS;
        $where = (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false);
        if ($provider !== '') {
            $where[$table . '.provider'] = $provider;
        }
        $rows = [];
        $users = [];
        $iterator = $DB->request([
            'SELECT'    => [
                $table . '.*',
                'r.resource AS finops_resource',
                'r.itemtype AS asset_itemtype',
                'r.items_id AS asset_items_id',
            ],
            'FROM'      => $table,
            'LEFT JOIN' => [
                CostTables::RESOURCES . ' AS r' => ['ON' => [$table => 'plugin_finops_resources_id', 'r' => 'id']],
            ],
            'WHERE'     => $where,
            'ORDER'     => [$table . '.monthly_savings DESC', $table . '.id'],
        ]);
        foreach ($iterator as $row) {
            $rowState = RecommendationMath::state(
                (string) $row['status'],
                (bool) $row['is_active'],
                (string) $row['provider_status']
            );
            if ($state !== '' && $rowState !== $state) {
                continue;
            }
            $userId = (int) $row['users_id'];
            if ($userId > 0 && !isset($users[$userId])) {
                $user = new User();
                $users[$userId] = $user->getFromDB($userId) ? $user->getFriendlyName() : '';
            }
            $rows[] = self::present($row, $rowState, $users[$userId] ?? '');
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row, string $state, string $user): array
    {
        $asset = null;
        if (!empty($row['asset_itemtype']) && (int) $row['asset_items_id'] > 0) {
            $item = getItemForItemtype((string) $row['asset_itemtype']);
            if ($item instanceof CommonDBTM && $item->getFromDB((int) $row['asset_items_id'])) {
                $asset = [
                    'type' => $item::getTypeName(1),
                    'icon' => $item::getIcon(),
                ] + LinkedItem::present($item);
            }
        }
        $ticket = null;
        if ((int) $row['tickets_id'] > 0) {
            $item = new Ticket();
            if ($item->getFromDB((int) $row['tickets_id'])) {
                $ticket = ['id' => (int) $row['tickets_id']] + LinkedItem::present($item);
            }
        }
        $resourceId = (int) $row['plugin_finops_resources_id'];
        $refreshed = (string) ($row['refreshed'] ?? '');
        $provider = (string) $row['provider'];
        $licenses = $provider === M365Savings::PROVIDER;
        // Licences Microsoft 365 (issue #172) : constat écrit dans la langue du lecteur.
        $texts = $licenses
            ? M365Savings::texts((string) $row['action'], (int) $row['target'])
            : ['summary' => (string) $row['summary'], 'target' => (string) $row['target']];
        $page = $licenses ? Menu::url(Menu::TAB_M365) : '';

        return [
            'id'              => (int) $row['id'],
            'source'          => (string) $row['source'],
            'source_id'       => (int) $row['source_id'],
            'external_id'     => (string) $row['external_id'],
            'provider'        => $provider,
            'provider_label'  => $licenses ? 'Microsoft 365' : $provider,
            'icon'            => self::PROVIDER_ICONS[$provider] ?? 'ti ti-cloud',
            'entity'          => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'account'         => (string) $row['account'],
            'region'          => (string) $row['region'],
            'resource'        => (string) $row['resource'],
            'resource_type'   => (string) $row['resource_type'],
            'action'          => (string) $row['action'],
            'summary'         => $texts['summary'],
            'action_label'    => self::actionLabel((string) $row['provider'], (string) $row['action']),
            'target'          => RecommendationMath::distinctTarget($texts['summary'], $texts['target']),
            'effort'          => (string) $row['effort'],
            'effort_label'    => self::levelLabel((string) $row['provider'], (string) $row['effort']),
            'effort_kind'     => RecommendationMath::levelKind((string) $row['provider'], (string) $row['effort']),
            'refreshed_label' => $refreshed === '' ? '' : (string) \Html::convDateTime($refreshed),
            'monthly_savings' => $row['monthly_savings'] === null ? '' : (string) $row['monthly_savings'],
            'currency'        => (string) $row['currency'],
            'provider_status' => (string) $row['provider_status'],
            'provider_status_label' => self::providerStatusLabel((string) $row['provider_status']),
            'refreshed'       => (string) ($row['refreshed'] ?? ''),
            'state'           => $state,
            'status'          => (string) $row['status'],
            'reason'          => (string) ($row['status_reason'] ?? ''),
            'user'            => $user,
            'status_date'     => (string) ($row['status_date'] ?? ''),
            'resource_url'    => $resourceId > 0 ? Menu::url(Menu::TAB_RESOURCES, ['id' => $resourceId]) : $page,
            'asset'           => $asset,
            'ticket'          => $ticket,
        ];
    }

    /**
     * Libellé de l'action : les valeurs actionType d'AWS sont traduites (liste de la documentation
     * ListRecommendations) ; l'identifiant recommendationTypeId d'Azure est un GUID sans intérêt
     * pour l'utilisateur, il n'est pas affiché.
     */
    private static function actionLabel(string $provider, string $action): string
    {
        if (!in_array($provider, ['aws', BillingLines::PROVIDER], true)) {
            return '';
        }
        $labels = [
            // Google Cloud (recommenderSubtype).
            'STOP_VM'                   => __('Stop', 'finops'),
            'CHANGE_MACHINE_TYPE'       => __('Resize', 'finops'),
            // AWS (actionType).
            'Rightsize'                 => __('Resize', 'finops'),
            'Stop'                      => __('Stop', 'finops'),
            'Upgrade'                   => __('Upgrade to a newer generation', 'finops'),
            'PurchaseSavingsPlans'      => __('Purchase a Savings Plan', 'finops'),
            'PurchaseReservedInstances' => __('Purchase reserved instances', 'finops'),
            'MigrateToGraviton'         => __('Migrate to Graviton', 'finops'),
            'Delete'                    => __('Delete', 'finops'),
            'ScaleIn'                   => __('Scale in', 'finops'),
        ];

        return $labels[$action] ?? $action;
    }

    /** Statut d'Azure Advisor (recommendationStatus) ou de Google Cloud (stateInfo.state), traduit. */
    private static function providerStatusLabel(string $status): string
    {
        $labels = [
            'New'       => __('New', 'finops'),
            'Postponed' => __('Postponed', 'finops'),
            'Dismissed' => __('Dismissed', 'finops'),
            'Completed' => __('Completed', 'finops'),
            'ACTIVE'    => __('New', 'finops'),
            'CLAIMED'   => __('In progress', 'finops'),
            'SUCCEEDED' => __('Completed', 'finops'),
            'FAILED'    => __('Failed', 'finops'),
            'DISMISSED' => __('Dismissed', 'finops'),
        ];

        return $labels[$status] ?? $status;
    }

    /** Effort (AWS), impact (Azure) ou priorité (Google Cloud, P1 à P4), traduit ; valeur inconnue telle quelle. */
    private static function levelLabel(string $provider, string $level): string
    {
        if ($level === '' || $level === 'PRIORITY_UNSPECIFIED') {
            return '';
        }
        if ($provider === BillingLines::PROVIDER) {
            return sprintf(__('Priority: %s', 'finops'), $level);
        }
        $labels = [
            'VeryLow'  => __('Very low', 'finops'),
            'Low'      => __('Low', 'finops'),
            'Medium'   => __('Medium', 'finops'),
            'High'     => __('High', 'finops'),
            'VeryHigh' => __('Very high', 'finops'),
        ];
        $label = $labels[$level] ?? $level;

        return $provider === 'aws'
            ? sprintf(__('Effort: %s', 'finops'), $label)
            : sprintf(__('Impact: %s', 'finops'), $label);
    }

    /**
     * Totaux par devise et nombre de recommandations par état, dans les entités de la session.
     *
     * @return array{identified: array<string, float>, achieved: array<string, float>, counts: array<string, int>}
     */
    public static function summary(): array
    {
        global $DB;

        $table = RecommendationTables::RECOMMENDATIONS;
        $rows = [];
        $counts = array_fill_keys(RecommendationMath::STATES, 0);
        $iterator = $DB->request([
            'SELECT' => ['status', 'is_active', 'provider_status', 'monthly_savings', 'currency', 'source',
                'source_id', 'resource'],
            'FROM'   => $table,
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', false),
        ]);
        foreach ($iterator as $row) {
            $state = RecommendationMath::state(
                (string) $row['status'],
                (bool) $row['is_active'],
                (string) $row['provider_status']
            );
            $counts[$state]++;
            $rows[] = [
                'state'           => $state,
                'monthly_savings' => $row['monthly_savings'] === null ? '' : (string) $row['monthly_savings'],
                'currency'        => (string) $row['currency'],
                // Google propose à la fois d'arrêter et de réduire une même machine : une seule économie.
                'exclusive'       => (string) $row['source'] === self::SOURCE_GCP
                    ? $row['source_id'] . '|' . $row['resource']
                    : '',
            ];
        }

        return RecommendationMath::totals($rows) + ['counts' => $counts];
    }

    /**
     * Change le suivi d'une recommandation. Refusé sans droit de la modifier (droit UPDATE et
     * entité), pour un statut inconnu, ou pour « écartée » sans motif.
     *
     * @return string message d'erreur, '' si enregistré
     */
    public static function setStatus(int $id, string $status, string $reason): string
    {
        $item = new self();
        if (!$item->can($id, UPDATE)) {
            return __('You are not allowed to change this recommendation.', 'finops');
        }
        if (!in_array($status, RecommendationMath::STATUSES, true)) {
            return __('Unknown status.', 'finops');
        }
        $reason = trim(mb_substr($reason, 0, self::MAX_REASON));
        if ($status === RecommendationMath::STATUS_DISMISSED && $reason === '') {
            return __('Explain why the recommendation is dismissed.', 'finops');
        }
        $saved = $item->update([
            'id'            => $id,
            'status'        => $status,
            'status_reason' => $reason,
            'users_id'      => (int) Session::getLoginUserID(),
            'status_date'   => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        return $saved ? '' : __('The status could not be saved.', 'finops');
    }

    public function prepareInputForUpdate($input)
    {
        // Seul le suivi dans GLPI change par l'interface ; le reste vient du fournisseur.
        $allowed = ['id', 'status', 'status_reason', 'users_id', 'status_date', 'tickets_id'];
        $input = array_intersect_key($input, array_flip($allowed));
        $input['date_mod'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        return $input;
    }

    /**
     * Crée le ticket proposé pour une recommandation, à la demande de l'utilisateur ; un ticket déjà
     * relié est réutilisé. Refusé sans lecture de la recommandation ou sans droit de créer un ticket.
     *
     * @return array{id: int, created: bool, error: string}
     */
    public static function proposeTicket(int $id): array
    {
        global $CFG_GLPI;

        $refused = static fn (string $error): array => ['id' => 0, 'created' => false, 'error' => $error];
        $item = new self();
        if (!$item->can($id, READ) || !self::canPropose()) {
            return $refused(__('You are not allowed to create a ticket for this recommendation.', 'finops'));
        }
        $existing = (int) $item->fields['tickets_id'];
        $ticket = new Ticket();
        if ($existing > 0 && $ticket->getFromDB($existing) && empty($ticket->fields['is_deleted'])) {
            return ['id' => $existing, 'created' => false, 'error' => ''];
        }
        $entity = (int) $item->fields['entities_id'];
        if (!Session::haveAccessToEntity($entity)) {
            $entity = (int) Session::getActiveEntity();
        }
        $row = self::present($item->fields + ['asset_itemtype' => null, 'asset_items_id' => 0], '', '');
        $ticketsId = (int) (new Ticket())->add([
            'name'        => sprintf(
                __('Savings recommendation: %1$s (%2$s)', 'finops'),
                $row['resource'] !== '' ? $row['resource'] : $row['account'],
                $row['provider_label']
            ),
            'content'     => TemplateRenderer::getInstance()->render('@finops/ticket_recommendation.html.twig', [
                'row' => $row,
                'url' => (string) $CFG_GLPI['url_base'] . Menu::url(Menu::TAB_RECOMMENDATIONS, [], false),
            ]),
            'type'        => Ticket::DEMAND_TYPE,
            'entities_id' => $entity,
            '_users_id_requester' => (int) Session::getLoginUserID(),
        ]);
        if ($ticketsId <= 0) {
            return $refused(__('The ticket could not be created.', 'finops'));
        }
        $item->update(['id' => $id, 'tickets_id' => $ticketsId]);

        return ['id' => $ticketsId, 'created' => true, 'error' => ''];
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __(
                'Reads the savings recommendations of the cloud accounts marked for it',
                'finops'
            )]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les recommandations des comptes dont la case
     * « lire les recommandations » est cochée.
     */
    public static function cronProviderrecommendations(CronTask $task): int
    {
        global $DB;

        $read = 0;
        $volume = 0;
        foreach (self::SOURCES as $source => $table) {
            if (!$DB->fieldExists($table, 'read_recommendations')) {
                continue;
            }
            $iterator = $DB->request(['FROM' => $table, 'WHERE' => ['read_recommendations' => 1], 'ORDER' => 'id']);
            foreach ($iterator as $row) {
                $item = self::sourceItem($source);
                if ($item === null || !$item->getFromDB((int) $row['id'])) {
                    continue;
                }
                $result = self::read($item);
                $read++;
                $volume += $result['created'] + $result['updated'];
                $task->log(sprintf(
                    '%s: %s',
                    (string) $row['name'],
                    $result['ok'] ? self::readSummary($result) : $result['message']
                ));
            }
        }
        $task->addVolume($volume);

        return $read > 0 ? 1 : 0;
    }

    /**
     * Bilan traduit d'une lecture réussie.
     *
     * @param array{created: int, updated: int, closed: int, rejected: int, calls: int} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [sprintf(
            __('Recommendations read: %1$d new, %2$d updated, %3$d no longer proposed.', 'finops'),
            $result['created'],
            $result['updated'],
            $result['closed']
        )];
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(_n(
                '%d recommendation left out: incomplete answer.',
                '%d recommendations left out: incomplete answer.',
                $result['rejected'],
                'finops'
            ), $result['rejected']);
        }
        $parts[] = sprintf(_n('%d call made.', '%d calls made.', $result['calls'], 'finops'), $result['calls']);

        return implode(' ', $parts);
    }
}
