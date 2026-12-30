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
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Graph\GraphClient;
use GlpiPlugin\Finops\Graph\GraphErrors;
use GlpiPlugin\Finops\Graph\LicenseReader;
use GlpiPlugin\Finops\Install\M365Tables;
use GlpiPlugin\Finops\Install\RecommendationTables;

/**
 * Locataire Microsoft 365 dont les licences sont lues dans Microsoft Graph (issue #172), avec une
 * application de Microsoft Entra ID. Gérer les locataires et tester la connexion exigent le droit de
 * configuration de GLPI ; lancer une lecture, le droit d'import du plugin ; voir le résultat, le droit
 * de lecture.
 *
 * Seuls des nombres sont enregistrés. Compter les licences des comptes désactivés est facultatif
 * (read_disabled) : cette partie demande une permission de plus et son échec ne bloque pas le reste.
 *
 * Aucune ligne de coût n'est créée : une licence déjà présente dans les coûts importés n'est donc
 * jamais comptée deux fois, et aucun mois, clos ou non, ne change.
 */
class M365Tenant extends RecordBase
{
    use ApiAccountInput;
    use EntraPrincipalInput;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [M365Tables::TENANTS . '.client_secret'];

    /** Appels par lecture : jeton, abonnements, pages de comptes désactivés (999 par page). */
    public const MAX_CALLS = 40;

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public const CRON_NAME = 'm365licenses';

    public static function getTypeName($nb = 0)
    {
        return _n('Microsoft 365 tenant', 'Microsoft 365 tenants', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-license';
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input, false);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = $this->validateIdentity($input, $creation, __('Give the tenant a name.', 'finops'));
        $principal = $clean === false ? false : $this->validatePrincipal($input, $creation);
        if ($clean === false || $principal === false) {
            return false;
        }
        if (!$creation && !isset($principal['client_secret']) && $this->principalChanged($principal)) {
            return $this->refuse(__(
                'Not saved: the tenant or the application changed. Enter the client secret again: a saved secret '
                . 'is only used with the application it was entered for.',
                'finops'
            ));
        }
        // Cases à cocher : un champ caché à 0 les accompagne dans le formulaire.
        foreach (['read_disabled', 'is_scheduled'] as $field) {
            if ($creation || isset($input[$field])) {
                $clean[$field] = (int) (bool) ($input[$field] ?? 0);
            }
        }

        return $clean + $principal;
    }

    /**
     * Le secret enregistré reste lié à son locataire et à son application. Son serveur ne change
     * jamais : GraphClient ne l'envoie qu'à login.microsoftonline.com.
     *
     * @param array<string, string> $principal
     */
    private function principalChanged(array $principal): bool
    {
        foreach (['tenant_id', 'client_id'] as $field) {
            if (isset($principal[$field]) && $principal[$field] !== (string) ($this->fields[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /** Les licences et leurs recommandations suivent l'entité du locataire. */
    public function post_updateItem($history = true) // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    {
        global $DB;

        parent::post_updateItem($history);
        if (in_array('entities_id', $this->updates, true)) {
            $entity = ['entities_id' => (int) $this->fields['entities_id']];
            $DB->update(M365Tables::LICENSES, $entity, ['plugin_finops_m365tenants_id' => $this->getID()]);
            $DB->update(RecommendationTables::RECOMMENDATIONS, $entity, $this->recommendationsWhere());
        }
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $DB->delete(M365Tables::LICENSES, ['plugin_finops_m365tenants_id' => $this->getID()]);
        $DB->delete(RecommendationTables::RECOMMENDATIONS, $this->recommendationsWhere());
    }

    /**
     * @return array<string, int|string>
     */
    private function recommendationsWhere(): array
    {
        return ['source' => M365Savings::SOURCE, 'source_id' => (int) $this->getID()];
    }

    private function client(?AzureTransport $transport): GraphClient
    {
        return new GraphClient(
            $transport ?? new GuzzleAzureTransport(),
            (string) $this->fields['tenant_id'],
            (string) $this->fields['client_id'],
            (string) (new GLPIKey())->decrypt((string) $this->fields['client_secret']),
            self::MAX_CALLS
        );
    }

    /**
     * Lit les licences du locataire. Une lecture en échec garde les nombres précédents et la date de
     * la dernière lecture réussie. Le nombre de licences des comptes désactivés devient inconnu quand
     * il n'est pas lu : une ancienne valeur n'est jamais présentée comme actuelle.
     *
     * @return array{ok: bool, message: string, products: int, rejected: int, disabled: string, calls: int}
     *     disabled : motif traduit de la partie facultative non lue, '' sinon.
     */
    public function readLicenses(?AzureTransport $transport = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $client = null;
        try {
            $client = $this->client($transport);
            $reader = new LicenseReader($client);
            $read = $reader->skus();
        } catch (AzureException $e) {
            $this->writeStatus([
                'last_read' => $now, 'last_status' => self::STATUS_ERROR, 'last_message' => $e->reason,
            ]);

            return ['ok' => false, 'message' => GraphErrors::label($e->reason), 'products' => 0, 'rejected' => 0,
                'disabled' => '', 'calls' => $client?->calls() ?? 0];
        }
        $disabled = null;
        $reason = '';
        if (!empty($this->fields['read_disabled'])) {
            try {
                $disabled = $reader->disabledCounts();
            } catch (AzureException $e) {
                $reason = $e->reason;
            }
        }
        M365License::store($this, $read['skus'], $disabled, $read['rejected'] === 0);
        $this->writeStatus([
            'last_read'        => $now,
            'last_success'     => $now,
            'last_status'      => self::STATUS_OK,
            'last_message'     => '',
            'disabled_status'  => match (true) {
                $reason !== ''     => self::STATUS_ERROR,
                $disabled !== null => self::STATUS_OK,
                default            => '',
            },
            'disabled_message' => $reason,
        ]);
        M365Savings::sync($this);

        return [
            'ok'       => true,
            'message'  => '',
            'products' => count($read['skus']),
            'rejected' => $read['rejected'],
            'disabled' => $reason === '' ? '' : GraphErrors::disabledLabel($reason),
            'calls'    => $client->calls(),
        ];
    }

    /**
     * Vérifie l'application et ses permissions, sans rien enregistrer.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?AzureTransport $transport = null): array
    {
        try {
            $reader = new LicenseReader($this->client($transport));
            $reader->skus();
        } catch (AzureException $e) {
            return ['ok' => false, 'message' => GraphErrors::label($e->reason)];
        }
        if (!empty($this->fields['read_disabled'])) {
            try {
                $reader->checkDisabledUsers();
            } catch (AzureException $e) {
                return ['ok' => false, 'message' => GraphErrors::disabledLabel($e->reason)];
            }
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(array $values): void
    {
        global $DB;

        $DB->update(M365Tables::TENANTS, $values, ['id' => $this->getID()]);
        $this->fields = $values + $this->fields;
    }

    /**
     * Bilan traduit d'une lecture réussie.
     *
     * @param array{products: int, rejected: int, disabled: string, calls: int} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [sprintf(
            _n('Microsoft 365: %d product read.', 'Microsoft 365: %d products read.', $result['products'], 'finops'),
            $result['products']
        )];
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(_n(
                '%d product left out: incomplete answer.',
                '%d products left out: incomplete answer.',
                $result['rejected'],
                'finops'
            ), $result['rejected']);
        }
        if ($result['disabled'] !== '') {
            $parts[] = $result['disabled'];
        }
        $parts[] = sprintf(_n('%d call made.', '%d calls made.', $result['calls'], 'finops'), $result['calls']);

        return implode(' ', $parts);
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Reads the Microsoft 365 licenses of the tenants marked for it', 'finops')]
            : [];
    }

    /** Tâche planifiée, désactivée à l'installation : lit les locataires cochés « lecture planifiée ». */
    public static function cronM365licenses(CronTask $task): int
    {
        global $DB;

        $read = 0;
        $iterator = $DB->request([
            'SELECT' => 'id', 'FROM' => M365Tables::TENANTS, 'WHERE' => ['is_scheduled' => 1], 'ORDER' => 'id',
        ]);
        foreach ($iterator as $row) {
            $tenant = new self();
            if (!$tenant->getFromDB((int) $row['id'])) {
                continue;
            }
            $result = $tenant->readLicenses();
            $read++;
            $task->addVolume($result['products']);
            $task->log(sprintf(
                '%s: %s',
                (string) $tenant->fields['name'],
                $result['ok'] ? self::readSummary($result) : $result['message']
            ));
        }

        return $read > 0 ? 1 : 0;
    }

    /**
     * Locataires des entités de la session, sans le secret (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => M365Tables::TENANTS,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(M365Tables::TENANTS, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $status = (string) $row['last_status'];
            $rows[] = [
                'id'            => (int) $row['id'],
                'name'          => (string) $row['name'],
                'entities_id'   => (int) $row['entities_id'],
                'entity'        => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'tenant_id'     => (string) $row['tenant_id'],
                'client_id'     => (string) $row['client_id'],
                'keys_set'      => (string) $row['client_secret'] !== '',
                'read_disabled' => (bool) $row['read_disabled'],
                'is_scheduled'  => (bool) $row['is_scheduled'],
                'last_read'     => (string) $row['last_read'],
                'last_success'  => (string) $row['last_success'],
                'status'        => $status,
                'failure'       => $status === self::STATUS_ERROR
                    ? GraphErrors::label((string) $row['last_message'])
                    : '',
                'disabled_failure' => (string) $row['disabled_status'] === self::STATUS_ERROR
                    ? GraphErrors::disabledLabel((string) $row['disabled_message'])
                    : '',
            ];
        }

        return $rows;
    }
}
