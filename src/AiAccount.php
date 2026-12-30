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
use GlpiPlugin\Finops\Ai\AiCostReader;
use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Ai\AiProvider;
use GlpiPlugin\Finops\Ai\AiTransport;
use GlpiPlugin\Finops\Ai\AnthropicProvider;
use GlpiPlugin\Finops\Ai\HttpAiTransport;
use GlpiPlugin\Finops\Ai\OpenAiProvider;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AiTables;
use GlpiPlugin\Finops\Install\CostTables;
use Session;

/**
 * Compte d'un fournisseur d'IA générative (issue #171). La clé d'administration est chiffrée par GLPI
 * et jamais réaffichée ; laissée vide à la modification, elle est gardée. Gérer les comptes exige le
 * droit de configuration de GLPI ; lancer une lecture, le droit d'import du plugin.
 */
class AiAccount extends RecordBase
{
    use ConfigManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [AiTables::ACCOUNTS . '.admin_key'];
    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;
    private const CHUNK = 500;

    public static function getTypeName($nb = 0)
    {
        return _n('Generative AI account', 'Generative AI accounts', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-sparkles';
    }

    /**
     * @return array<string, AiProvider>
     */
    private static function providers(): array
    {
        return ['openai' => new OpenAiProvider(), 'anthropic' => new AnthropicProvider()];
    }

    /**
     * Fournisseurs proposés (noms de marque).
     *
     * @return array<string, string>
     */
    public static function providerNames(): array
    {
        return array_map(static fn (AiProvider $provider): string => $provider->label(), self::providers());
    }

    public function prepareInputForAdd($input)
    {
        return $this->validate($input + ['entities_id' => 0, 'name' => '', 'provider' => '', 'months' => 3], true);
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
        $clean = array_map('intval', array_intersect_key($input, ['id' => true, 'entities_id' => true]));
        $error = '';
        if (isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) $input['name']);
            $error = $clean['name'] === '' ? __('Give the account a name.', 'finops') : '';
        }
        if (isset($input['months'])) {
            $clean['months'] = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) $input['months']));
        }
        if (isset($input['provider'])) {
            $clean['provider'] = (string) $input['provider'];
            if (!isset(self::providers()[$clean['provider']])) {
                $error = __('Choose an AI provider of the list.', 'finops');
            }
        }
        $secret = trim((string) ($input['admin_key'] ?? ''));
        if ($secret !== '') {
            if (preg_match('/^[A-Za-z0-9_\-]{20,512}$/', $secret) !== 1) {
                $error = __('An administration key only contains letters, digits, hyphens and underscores.', 'finops');
            }
            $clean['admin_key'] = (new GLPIKey())->encrypt($secret);
        } elseif ($creation) {
            $error = $error ?: __('The administration key is required.', 'finops');
        } elseif (($clean['provider'] ?? $this->fields['provider']) !== $this->fields['provider']) {
            // La clé enregistrée n'est jamais envoyée à un autre fournisseur.
            $error = __('Not saved: the provider changed. Enter the administration key of the new one.', 'finops');
        }
        if ($error !== '') {
            Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);

            return false;
        }

        return $clean;
    }

    /**
     * Lit les coûts des jours terminés (UTC) et importe les lignes nouvelles. Un montant révisé par le
     * fournisseur corrige la ligne déjà importée, sauf dans un mois clos. Une lecture en échec n'écrit
     * aucune ligne et garde la date de la dernière lecture réussie.
     *
     * @param string|null $today Jour courant UTC (tests).
     * @return array{ok: bool, message: string, created: int, known: int, corrected: int, without_key: int,
     *     rejected: int}
     */
    public function readCosts(?AiTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $today ??= gmdate('Y-m-d');
        $result = ['ok' => false, 'message' => '', 'created' => 0, 'known' => 0, 'corrected' => 0,
            'without_key' => 0, 'rejected' => 0];
        $back = max(self::MIN_MONTHS, (int) $this->fields['months']) - 1;
        $start = gmdate('Y-m-d', (int) strtotime(substr($today, 0, 7) . '-01T00:00:00Z -' . $back . ' months'));
        try {
            $provider = self::providers()[$this->fields['provider']] ?? throw new AiException(AiException::R_KEY);
            $parsed = (new AiCostReader(
                $provider,
                $transport ?? new HttpAiTransport(),
                (string) (new GLPIKey())->decrypt((string) $this->fields['admin_key'])
            ))->read($start, $today, (string) $this->getID());
        } catch (AiException $e) {
            $this->writeStatus([
                'last_read' => $now, 'last_status' => OvhAccount::STATUS_ERROR, 'last_message' => $e->reason,
            ]);

            return ['message' => $e->label()] + $result;
        }
        $entity = (int) $this->fields['entities_id'];
        $corrected = $this->correct($parsed['rows'], $entity);
        $parsed['rows'] = array_values(array_filter(
            $parsed['rows'],
            static fn (array $row): bool => (float) $row['cost'] !== 0.0
        ));
        $import = (new CostImporter())->import(
            ['rows' => $parsed['rows'], 'rejected' => $parsed['rejected']],
            $entity,
            (string) $this->fields['name'],
            $provider->key()
        );
        $this->writeStatus([
            'last_read' => $now, 'last_success' => $now, 'last_status' => OvhAccount::STATUS_OK,
            'last_message' => '', 'plugin_finops_costimports_id' => $import['import'],
        ]);

        return ['ok' => true, 'created' => $import['created'], 'known' => $import['known'],
            'corrected' => $corrected, 'without_key' => $parsed['without_key'],
            'rejected' => $parsed['rejected']] + $result;
    }

    /**
     * Met à jour le montant des lignes déjà importées que le fournisseur a révisé (les mois clos ne
     * bougent pas).
     *
     * @param list<array<string, string>> $rows
     */
    private function correct(array $rows, int $entity): int
    {
        global $DB;

        $closed = ClosedMonth::months($entity);
        $corrected = 0;
        foreach (array_chunk(array_column($rows, 'cost', 'source_key'), self::CHUNK, true) as $costs) {
            $iterator = $DB->request([
                'SELECT' => ['id', 'source_key', 'usage_month', 'cost'],
                'FROM'   => CostTables::LINES,
                'WHERE'  => ['entities_id' => $entity, 'source_key' => array_keys($costs)],
            ]);
            foreach ($iterator as $line) {
                $cost = $costs[$line['source_key']];
                if ((string) $line['cost'] !== $cost && !isset($closed[$line['usage_month']])) {
                    $DB->update(CostTables::LINES, ['cost' => $cost], ['id' => (int) $line['id']]);
                    $corrected++;
                }
            }
        }

        return $corrected;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(array $values): void
    {
        global $DB;

        $DB->update(AiTables::ACCOUNTS, $values, ['id' => (int) $this->getID()]);
        $this->fields = $values + $this->fields;
    }

    /**
     * Message d'une lecture réussie : lignes créées, connues, corrigées, et ce que le fournisseur n'a
     * pas ventilé.
     *
     * @param array{created: int, known: int, corrected: int, without_key: int, rejected: int, ...} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = [sprintf(
            __('AI provider read: %1$d new lines, %2$d already known, %3$d amounts corrected.', 'finops'),
            $result['created'],
            $result['known'],
            $result['corrected']
        )];
        if ($result['without_key'] > 0) {
            $parts[] = sprintf(
                __('Lines the provider gives without an API key: %d.', 'finops'),
                $result['without_key']
            );
        }
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(__('Unreadable lines left out: %d.', 'finops'), $result['rejected']);
        }

        return implode(' ', $parts);
    }

    /**
     * Comptes des entités de la session, sans leur clé (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $names = self::providerNames();
        $rows = [];
        foreach (
            $DB->request([
                'FROM'  => AiTables::ACCOUNTS,
                'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(AiTables::ACCOUNTS, '', '', false),
                'ORDER' => 'name',
            ]) as $row
        ) {
            $failed = $row['last_status'] === OvhAccount::STATUS_ERROR;
            $rows[] = [
                'keys_set'       => (string) $row['admin_key'] !== '',
                'provider_label' => $names[$row['provider']] ?? '',
                'entity'         => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'status'         => (string) $row['last_status'],
                'failure'        => $failed ? (new AiException((string) $row['last_message']))->label() : '',
            ] + array_intersect_key($row, array_flip(
                ['id', 'name', 'entities_id', 'provider', 'months', 'last_read', 'last_success']
            ));
        }

        return $rows;
    }
}
