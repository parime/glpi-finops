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
use GlpiPlugin\Finops\Ai\AiTransport;
use GlpiPlugin\Finops\Ai\HttpAiTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\ScalewayTables;
use GlpiPlugin\Finops\Scaleway\ScalewayCostReader;
use GlpiPlugin\Finops\Scaleway\ScalewayException;

/**
 * Organisation Scaleway lue par l'API Billing (issue #27). La clé secrète est chiffrée par GLPI et
 * jamais réaffichée ; laissée vide à la modification, elle est gardée tant que l'organisation ne change
 * pas. Gérer les comptes exige le droit de configuration de GLPI ; lancer une lecture, le droit d'import.
 */
class ScalewayAccount extends RecordBase
{
    use ApiAccountInput;
    use RevisedCostImport;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [ScalewayTables::ACCOUNTS . '.secret_key'];
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;
    /** Identifiant d'organisation et clé secrète : des UUID (scaleway-sdk-go, validation/is.go). */
    private const UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD';

    public static function getTypeName($nb = 0)
    {
        return _n('Scaleway account', 'Scaleway accounts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-cloud-computing';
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
        $clean = $this->validateIdentity($input, $creation, __('Give the account a name.', 'finops'));
        if ($clean === false) {
            return false;
        }
        if ($creation || isset($input['months'])) {
            $clean['months'] = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) ($input['months'] ?? 3)));
        }
        if ($creation || isset($input['organization'])) {
            $clean['organization'] = strtolower(trim((string) ($input['organization'] ?? '')));
            if (preg_match(self::UUID, $clean['organization']) !== 1) {
                return $this->refuse(
                    __('The Organization ID has 36 characters: digits, letters a to f and hyphens.', 'finops')
                );
            }
        }
        $secret = trim((string) ($input['secret_key'] ?? ''));
        if ($secret !== '') {
            if (preg_match(self::UUID, $secret) !== 1) {
                return $this->refuse(__(
                    'This is not a Scaleway secret key: enter the secret key, not the access key that starts with SCW.',
                    'finops'
                ));
            }
            $clean['secret_key'] = (new GLPIKey())->encrypt($secret);
        } elseif ($creation) {
            return $this->refuse(__('The secret key is required.', 'finops'));
        } elseif (isset($clean['organization']) && $clean['organization'] !== $this->fields['organization']) {
            return $this->refuse(
                __('Not saved: the organization changed. Enter the secret key of the new one.', 'finops')
            );
        }

        return $clean;
    }

    private function reader(?AiTransport $transport): ScalewayCostReader
    {
        return new ScalewayCostReader(
            $transport ?? new HttpAiTransport(),
            (string) $this->fields['organization'],
            (string) (new GLPIKey())->decrypt((string) $this->fields['secret_key'])
        );
    }

    /**
     * Demande une ligne du mois en cours, sans rien importer.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?AiTransport $transport = null): array
    {
        try {
            $this->reader($transport)->test(gmdate('Y-m'));
        } catch (ScalewayException $e) {
            return ['ok' => false, 'message' => $e->label()];
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Lit le mois en cours et les précédents, importe les lignes nouvelles et corrige les montants
     * changés, sauf dans un mois clos. Une lecture en échec n'écrit aucune ligne.
     *
     * @param string|null $today Jour courant UTC (tests).
     * @return array{ok: bool, message: string, created: int, known: int, corrected: int, rejected: int}
     */
    public function readCosts(?AiTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        try {
            $parsed = $this->reader($transport)->read(
                max(self::MIN_MONTHS, (int) $this->fields['months']),
                $today ?? gmdate('Y-m-d')
            );
        } catch (ScalewayException $e) {
            $this->readFailed($e->reason, $now);

            return ['ok' => false, 'message' => $e->label(), 'created' => 0, 'known' => 0, 'corrected' => 0,
                'rejected' => 0];
        }

        return $this->importRevised($parsed, ScalewayCostReader::PROVIDER, $now);
    }

    /**
     * @param array{created: int, known: int, corrected: int, rejected: int, ...} $result
     */
    public static function readSummary(array $result): string
    {
        $summary = sprintf(
            __('Scaleway read: %1$d new lines, %2$d already known, %3$d amounts corrected.', 'finops'),
            $result['created'],
            $result['known'],
            $result['corrected']
        );

        return $result['rejected'] === 0
            ? $summary
            : $summary . ' ' . sprintf(__('Unreadable lines left out: %d.', 'finops'), $result['rejected']);
    }

    /**
     * Comptes des entités de la session, sans leur clé (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'organization', 'months', 'last_read', 'last_success',
                'last_status AS status', 'last_message', 'secret_key'],
            'FROM'   => ScalewayTables::ACCOUNTS,
            'WHERE'  => (new DbUtils())->getEntitiesRestrictCriteria(ScalewayTables::ACCOUNTS, '', '', false),
            'ORDER'  => 'name',
        ]);
        foreach ($iterator as $row) {
            $row['keys_set'] = (string) $row['secret_key'] !== '';
            $row['entity'] = \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']);
            $row['failure'] = $row['status'] === OvhAccount::STATUS_ERROR
                ? (new ScalewayException((string) $row['last_message']))->label()
                : '';
            unset($row['secret_key'], $row['last_message']);
            $rows[] = $row;
        }

        return $rows;
    }
}
