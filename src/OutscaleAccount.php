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

use GLPIKey;
use GlpiPlugin\Finops\Aws\CeTransport;
use GlpiPlugin\Finops\Aws\CostExplorerClient;
use GlpiPlugin\Finops\Aws\GuzzleCeTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\OutscaleTables;
use GlpiPlugin\Finops\Outscale\OutscaleCostReader;
use GlpiPlugin\Finops\Outscale\OutscaleException;

/**
 * Compte OUTSCALE lu par l'action ReadConsumptionAccount (issue #28). L'identifiant de clé d'accès et la
 * clé secrète sont chiffrés par GLPI et jamais réaffichés ; laissés vides à la modification, ils sont
 * gardés tant que la région, donc le serveur, ne change pas. Gérer les comptes exige le droit de
 * configuration de GLPI ; lancer une lecture, le droit d'import.
 */
class OutscaleAccount extends RecordBase
{
    use ApiAccountInput;
    use ApiAccountListing;
    use RevisedCostImport;

    public const RIGHTNAME = Menu::RIGHTNAME;

    public const SECRETS = ['access_key_id', 'secret_key'];
    /** Colonnes chiffrées par GLPIKey, déclarées dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [
        OutscaleTables::ACCOUNTS . '.access_key_id',
        OutscaleTables::ACCOUNTS . '.secret_key',
    ];
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;

    public static function getTypeName($nb = 0)
    {
        return _n('OUTSCALE account', 'OUTSCALE accounts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-cloud-lock';
    }

    /**
     * Régions publiques d'OUTSCALE, pour le formulaire.
     *
     * @return array<string, string>
     */
    public static function regions(): array
    {
        return array_combine(OutscaleCostReader::REGIONS, OutscaleCostReader::REGIONS);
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
        if ($creation || isset($input['linked_accounts'])) {
            $clean['linked_accounts'] = (int) (bool) ($input['linked_accounts'] ?? 0);
        }
        if ($creation || isset($input['region'])) {
            $clean['region'] = (string) ($input['region'] ?? '');
            if (!in_array($clean['region'], OutscaleCostReader::REGIONS, true)) {
                return $this->refuse(__('Choose a region of the list.', 'finops'));
            }
        }
        $keys = $this->validateKeys($input, $creation, $clean['region'] ?? (string) ($this->fields['region'] ?? ''));

        return $keys === false ? false : $clean + $keys;
    }

    /**
     * Les deux clés ensemble, ou aucune pour garder celles enregistrées, liées à leur région.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>|false
     */
    private function validateKeys(array $input, bool $creation, string $region): array|false
    {
        $access = trim((string) ($input['access_key_id'] ?? ''));
        $secret = trim((string) ($input['secret_key'] ?? ''));
        if ($access === '' && $secret === '' && !$creation) {
            $saved = OutscaleCostReader::url((string) $this->fields['region']);

            return SecretBinding::sameServer($saved, OutscaleCostReader::url($region))
                ? []
                : $this->refuse(__('Not saved: the region changed. Enter its two keys again.', 'finops'));
        }
        if ($access === '' || $secret === '') {
            return $this->refuse(__('Enter the access key ID and the secret key together.', 'finops'));
        }
        if (preg_match(CostExplorerClient::ACCESS_KEY_PATTERN, $access) !== 1) {
            return $this->refuse(__('An access key ID has 16 to 128 letters, digits or underscores.', 'finops'));
        }
        if (preg_match(CostExplorerClient::SECRET_PATTERN, $secret) !== 1) {
            return $this->refuse(__('A secret access key has at least 16 characters, without spaces.', 'finops'));
        }
        $key = new GLPIKey();

        return ['access_key_id' => $key->encrypt($access), 'secret_key' => $key->encrypt($secret)];
    }

    private function reader(?CeTransport $transport): OutscaleCostReader
    {
        $key = new GLPIKey();

        return new OutscaleCostReader(
            $transport ?? new GuzzleCeTransport(),
            (string) $this->fields['region'],
            (string) $key->decrypt((string) $this->fields['access_key_id']),
            (string) $key->decrypt((string) $this->fields['secret_key']),
            (bool) $this->fields['linked_accounts']
        );
    }

    /**
     * Demande la journée d'hier, sans rien importer.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?CeTransport $transport = null): array
    {
        try {
            $this->reader($transport)->test(gmdate('Y-m-d'));
        } catch (OutscaleException $e) {
            return ['ok' => false, 'message' => $e->label()];
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Lit le mois en cours et les précédents, importe les lignes nouvelles et corrige les montants
     * changés, sauf dans un mois clos. Une lecture en échec n'écrit aucune ligne.
     *
     * @param string|null $today Jour courant UTC (tests).
     * @return array{ok: bool, message: string, created: int, known: int, corrected: int, rejected: int,
     *     until: string}
     */
    public function readCosts(?CeTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        try {
            $parsed = $this->reader($transport)->read(
                max(self::MIN_MONTHS, (int) $this->fields['months']),
                $today ?? gmdate('Y-m-d')
            );
        } catch (OutscaleException $e) {
            $this->readFailed($e->reason, $now);

            return ['ok' => false, 'message' => $e->label(), 'until' => '']
                + array_fill_keys(['created', 'known', 'corrected', 'rejected'], 0);
        }

        return $this->importRevised($parsed, OutscaleCostReader::PROVIDER, $now) + ['until' => $parsed['until']];
    }

    /**
     * @param array{created: int, known: int, corrected: int, rejected: int, until: string, ...} $result
     */
    public static function readSummary(array $result): string
    {
        $summary = sprintf(
            __('OUTSCALE read up to %1$s: %2$d new lines, %3$d already known, %4$d amounts corrected.', 'finops'),
            \Html::convDate($result['until']),
            $result['created'],
            $result['known'],
            $result['corrected']
        );

        return $result['rejected'] === 0 ? $summary : $summary . ' ' . sprintf(
            __('Lines left out because OUTSCALE gives no price for them: %d.', 'finops'),
            $result['rejected']
        );
    }

    /**
     * Comptes des entités de la session, sans leurs clés (seulement leur présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        return self::accountRows(
            ['region', 'linked_accounts'],
            self::SECRETS,
            static fn (string $reason): string => (new OutscaleException($reason))->label()
        );
    }
}
