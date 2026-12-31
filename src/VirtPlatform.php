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
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\VirtualTables;
use GlpiPlugin\Finops\Sangfor\ScpClient;
use GlpiPlugin\Finops\Virtual\HttpVirtTransport;
use GlpiPlugin\Finops\Virtual\Machines;
use GlpiPlugin\Finops\Virtual\PriceGrid;
use GlpiPlugin\Finops\Virtual\ProxmoxReader;
use GlpiPlugin\Finops\Virtual\VirtException;
use GlpiPlugin\Finops\Virtual\VirtReader;
use GlpiPlugin\Finops\Virtual\VirtTransport;
use GlpiPlugin\Finops\Virtual\VmCsv;
use GlpiPlugin\Finops\Virtual\VsphereReader;

/**
 * Plateforme de virtualisation sur site (issue #10) : coût = allocation x prix unitaire, une ligne par
 * machine et par jour lu. Gérer les plateformes et leurs prix exige le droit de configuration de GLPI ;
 * lancer une lecture, le droit d'import du plugin ; voir l'inventaire, le droit de lecture du plugin.
 *
 * - Un jour qui n'a pas été lu n'a pas de coût : il est annoncé, jamais estimé.
 * - Relire le même jour corrige les montants sans doublon ; un mois clos ne change pas.
 * - Un prix absent n'est pas un prix nul : la machine est signalée et n'a pas de ligne de coût.
 * - L'identifiant et le secret sont chiffrés, jamais réaffichés, et liés à leur serveur.
 *
 * @phpstan-import-type Vm from Machines
 * @phpstan-import-type PricedVm from Machines
 * @phpstan-type Result array{ok: bool, message: string, day: string, vms: int, created: int, known: int,
 *     corrected: int, frozen: int, unpriced: int, unread: int, rejected: int}
 */
class VirtPlatform extends RecordBase
{
    use ApiAccountInput;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonnes chiffrées par GLPIKey, déclarées dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [VirtualTables::PLATFORMS . '.login', VirtualTables::PLATFORMS . '.secret'];

    /** Types de plateforme : aussi le fournisseur des lignes de coût et la clé de la source. */
    public const KIND_PROXMOX = 'proxmox';
    public const KIND_HYPERV = 'hyperv';
    public const KIND_VMWARE = 'vmware';

    public const SCOPE_HOST = 'host';
    public const SCOPE_CLUSTER = 'cluster';

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';
    public const CRON_NAME = 'virtplatforms';

    public static function getTypeName($nb = 0)
    {
        return _n('Virtualization platform', 'Virtualization platforms', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-stack-2';
    }

    /**
     * Description de chaque type : nom du produit (invariable), lecture par API, par fichier CSV, port par
     * défaut, notion de cluster (un cluster Proxmox VE est la plateforme entière), et un fichier par hôte ou
     * pour toute la plateforme.
     *
     * @return array<string, array{label: string, api: bool, file: bool, port: string, clusters: bool,
     *     per_host: bool}>
     */
    public static function kinds(): array
    {
        return [
            self::KIND_PROXMOX => ['label' => 'Proxmox VE', 'api' => true, 'file' => false, 'port' => '8006',
                'clusters' => false, 'per_host' => false],
            self::KIND_HYPERV  => ['label' => 'Hyper-V', 'api' => false, 'file' => true, 'port' => '',
                'clusters' => true, 'per_host' => true],
            self::KIND_VMWARE  => ['label' => 'VMware vSphere', 'api' => true, 'file' => true, 'port' => '443',
                'clusters' => true, 'per_host' => false],
        ];
    }

    /**
     * @return array{label: string, api: bool, file: bool, port: string, clusters: bool, per_host: bool}
     */
    private function kind(): array
    {
        return self::kinds()[(string) $this->fields['kind']]
            ?? ['label' => '', 'api' => false, 'file' => false, 'port' => '', 'clusters' => false,
                'per_host' => false];
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input, false);
    }

    public function cleanDBonPurge()
    {
        global $DB;

        foreach ([VirtualTables::PRICES, VirtualTables::VMS, VirtualTables::DAYS] as $table) {
            $DB->delete($table, [VirtualTables::FOREIGN_KEY => (int) $this->getID()]);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = $this->validateIdentity($input, $creation, __('Give the platform a name.', 'finops'));
        if ($clean === false) {
            return false;
        }
        if ($creation) {
            $clean['kind'] = (string) ($input['kind'] ?? '');
            if (!isset(self::kinds()[$clean['kind']])) {
                return $this->refuse(__('Choose the type of platform.', 'finops'));
            }
        } elseif (
            isset($clean['entities_id']) && $clean['entities_id'] !== (int) $this->fields['entities_id']
            && countElementsInTable(VirtualTables::DAYS, [VirtualTables::FOREIGN_KEY => (int) $this->getID()]) > 0
        ) {
            return $this->refuse(__(
                'The entity cannot change once costs have been read: add another platform instead.',
                'finops'
            ));
        }
        $prices = $this->cleanPrices($input, $creation);
        if ($prices === false) {
            return false;
        }
        $clean += $prices;
        if ($creation || isset($input['currency'])) {
            $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
            $clean['currency'] = preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : Config::defaultCurrency();
        }
        $kind = (string) ($clean['kind'] ?? $this->fields['kind']);

        return self::kinds()[$kind]['api'] ? $this->validateAccess($kind, $input, $clean, $creation) : $clean;
    }

    /**
     * Prix saisis : un champ vide est un prix absent (NULL), 0 un prix nul.
     *
     * @param array<string, mixed> $input
     * @return array<string, string|null>|false
     */
    private function cleanPrices(array $input, bool $all): array|false
    {
        $clean = [];
        foreach (PriceGrid::FIELDS as $field) {
            if ($all || isset($input[$field])) {
                $clean[$field] = PriceGrid::parse((string) ($input[$field] ?? ''));
                if ($clean[$field] === false) {
                    return $this->refuse(__('Each price is a positive number, or 0.', 'finops'));
                }
            }
        }

        return $clean;
    }

    /**
     * Adresse, options de lecture, identifiant et secret d'une plateforme lue par API.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $clean
     * @return array<string, mixed>|false
     */
    private function validateAccess(string $kind, array $input, array $clean, bool $creation): array|false
    {
        // Plateforme lue seulement par fichier : ni adresse, ni compte.
        $access = trim(implode('', array_map(
            static fn (string $field): string => (string) ($input[$field] ?? ''),
            ['api_host', 'login', 'secret']
        )));
        if (
            self::kinds()[$kind]['file'] && $access === ''
            && ($creation || (string) $this->fields['url'] === '')
        ) {
            return ['is_scheduled' => 0] + $clean;
        }
        // Nom et port envoyés séparément par le formulaire, comme pour Sangfor SCP (issue #48).
        if ($creation || isset($input['api_host']) || isset($input['api_port'])) {
            $clean['url'] = ScpClient::urlFromParts(
                (string) ($input['api_host'] ?? ''),
                (string) ($input['api_port'] ?? '')
            );
            if ($clean['url'] === null) {
                return $this->refuse(__(
                    'The address of the platform is its name or IP address, and an optional port, without path.',
                    'finops'
                ));
            }
        }
        // Cases à cocher : absentes du formulaire quand elles ne sont pas cochées.
        foreach (['allow_self_signed', 'is_scheduled'] as $field) {
            if ($creation || isset($input['_form'])) {
                $clean[$field] = !empty($input[$field]) ? 1 : 0;
            }
        }
        $login = trim((string) ($input['login'] ?? ''));
        if ($login !== '' && $kind === self::KIND_PROXMOX && preg_match(ProxmoxReader::TOKEN_ID, $login) !== 1) {
            return $this->refuse(__('Write the token ID as user@realm!token (for example glpi@pve!finops).', 'finops'));
        }
        foreach (['login' => $login, 'secret' => (string) ($input['secret'] ?? '')] as $field => $value) {
            if (trim($value) === '') {
                if ($creation) {
                    return $this->refuse(__('The account and its secret are required.', 'finops'));
                }
                continue;
            }
            if (strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return $this->refuse(__('The account or its secret is too long or not printable.', 'finops'));
            }
            $clean[$field] = (new GLPIKey())->encrypt($value);
        }
        if (!$creation && !$this->keepsLogin($clean)) {
            return $this->refuse(__(
                'Not saved: the server address or the certificate check changed. Enter the account and its secret '
                . 'again: a saved login is only used with the server it was entered for.',
                'finops'
            ));
        }

        return $clean;
    }

    /**
     * L'identifiant et le secret enregistrés restent liés à leur serveur : même adresse et certificat
     * toujours vérifié, ou les deux saisis de nouveau.
     *
     * @param array<string, mixed> $clean valeurs à enregistrer
     */
    private function keepsLogin(array $clean): bool
    {
        if (isset($clean['login'], $clean['secret'])) {
            return true;
        }
        $saved = (string) ($this->fields['url'] ?? '');
        $unchecked = !empty($clean['allow_self_signed']) && empty($this->fields['allow_self_signed']);

        return !$unchecked && SecretBinding::sameServer($saved, (string) ($clean['url'] ?? $saved));
    }

    /**
     * Prix propres à un hôte ou à un cluster ; les prix laissés vides viennent de la grille plus générale.
     * Enregistrer de nouveau le même nom remplace ses prix. L'appelant a vérifié le droit de modifier la
     * plateforme.
     *
     * @param array<string, mixed> $input scope, name et PriceGrid::FIELDS.
     */
    public function savePrice(array $input): bool
    {
        global $DB;

        $scopes = $this->kind()['clusters'] ? [self::SCOPE_HOST, self::SCOPE_CLUSTER] : [self::SCOPE_HOST];
        $scope = (string) ($input['scope'] ?? '');
        $name = CsvCostParser::clean((string) ($input['name'] ?? ''));
        if (!in_array($scope, $scopes, true) || $name === '') {
            return $this->refuse(__('Give the name of the host or of the cluster.', 'finops'));
        }
        $prices = $this->cleanPrices($input, true);
        if ($prices === false) {
            return false;
        }
        if (array_filter($prices, static fn (?string $price): bool => $price !== null) === []) {
            return $this->refuse(__('Give at least one price.', 'finops'));
        }
        $where = [VirtualTables::FOREIGN_KEY => (int) $this->getID(), 'scope' => $scope, 'name' => $name];

        return (bool) $DB->updateOrInsert(VirtualTables::PRICES, $prices + $where, $where);
    }

    /** L'appelant a vérifié le droit de modifier la plateforme. */
    public function deletePrice(int $id): void
    {
        global $DB;

        $DB->delete(VirtualTables::PRICES, ['id' => $id, VirtualTables::FOREIGN_KEY => (int) $this->getID()]);
    }

    /**
     * Prix propres à un hôte ou à un cluster de la plateforme.
     *
     * @return list<array<string, mixed>>
     */
    public function prices(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM'  => VirtualTables::PRICES,
            'WHERE' => [VirtualTables::FOREIGN_KEY => (int) $this->getID()],
            'ORDER' => ['scope', 'name'],
        ])));
    }

    /**
     * Hôtes et clusters du dernier inventaire, proposés à la saisie des prix.
     *
     * @return list<string>
     */
    private function knownNames(bool $clusters): array
    {
        global $DB;

        $names = [];
        foreach ($clusters ? ['host', 'cluster'] : ['host'] as $column) {
            $iterator = $DB->request([
                'SELECT'   => [$column],
                'DISTINCT' => true,
                'FROM'     => VirtualTables::VMS,
                'WHERE'    => [VirtualTables::FOREIGN_KEY => (int) $this->getID(), 'NOT' => [$column => '']],
                'ORDER'    => $column,
            ]);
            foreach ($iterator as $row) {
                $names[] = (string) $row[$column];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Prix d'une machine : ceux de son hôte, sinon de son cluster, sinon de la plateforme, champ par champ.
     *
     * @return callable(array{host: string, cluster: string, ...}): PriceGrid
     */
    private function grids(): callable
    {
        $grids = [];
        foreach ($this->prices() as $row) {
            $grids[$row['scope'] . '|' . mb_strtolower((string) $row['name'])] = PriceGrid::fromRow($row);
        }
        $default = PriceGrid::fromRow($this->fields);
        $none = new PriceGrid(null, null, null);

        return static fn (array $vm): PriceGrid
            => ($grids[self::SCOPE_HOST . '|' . mb_strtolower($vm['host'])] ?? $none)
                ->orElse($grids[self::SCOPE_CLUSTER . '|' . mb_strtolower($vm['cluster'])] ?? $none)
                ->orElse($default);
    }

    private function reader(?VirtTransport $transport): VirtReader
    {
        $key = new GLPIKey();
        $transport ??= new HttpVirtTransport((bool) $this->fields['allow_self_signed']);
        $access = [
            $transport,
            (string) $this->fields['url'],
            (string) $key->decrypt((string) $this->fields['login']),
            (string) $key->decrypt((string) $this->fields['secret']),
        ];

        return match ((string) $this->fields['kind']) {
            self::KIND_PROXMOX => new ProxmoxReader(...$access),
            self::KIND_VMWARE  => new VsphereReader(...$access),
            default            => throw new VirtException(VirtException::R_CONFIG),
        };
    }

    /**
     * Teste la connexion : rien n'est écrit.
     *
     * @return array{ok: bool, message: string, vms: int}
     */
    public function test(?VirtTransport $transport = null): array
    {
        try {
            return ['ok' => true, 'message' => '', 'vms' => $this->reader($transport)->count()];
        } catch (VirtException $e) {
            return ['ok' => false, 'message' => $e->label(), 'vms' => 0];
        }
    }

    /**
     * Lit la plateforme pour aujourd'hui. Une lecture en échec n'écrit ni inventaire ni coût et garde la
     * date de la dernière lecture réussie.
     *
     * @param string|null $today Jour de la lecture (tests).
     * @return Result
     */
    public function read(?VirtTransport $transport = null, ?string $today = null): array
    {
        $day = $today ?? substr(self::now(), 0, 10);
        try {
            $vms = $this->reader($transport)->machines();
        } catch (VirtException $e) {
            $this->writeStatus([
                'last_read' => self::now(), 'last_status' => self::STATUS_ERROR, 'last_message' => $e->reason,
            ]);

            return self::failed($e->label(), $day);
        }

        return $this->store($vms, $day, null, (string) $this->fields['name']);
    }

    /**
     * Lit un inventaire CSV déposé (déjà contrôlé par UploadedCsv), produit par la commande donnée à l'écran.
     * Le coût est celui du jour où la commande a été lancée. Un fichier refusé n'écrit rien.
     *
     * @param string|null $today Jour courant (tests).
     * @return Result
     */
    public function importFile(string $path, string $filename, ?string $today = null): array
    {
        if (!$this->kind()['file']) {
            return self::failed((new VirtException(VirtException::R_CONFIG))->label(), '');
        }
        $file = VmCsv::parseFile($path, Config::maxUploadBytes(), $today ?? substr(self::now(), 0, 10));
        if ($file['error'] !== '') {
            return self::failed($file['error'], '');
        }
        $result = $this->store(
            $file['vms'],
            $file['day'],
            $this->kind()['per_host'] ? $file['hosts'] : null,
            CsvCostParser::clean($filename)
        );
        $result['rejected'] = $file['rejected'];

        return $result;
    }

    /**
     * @return Result
     */
    private static function failed(string $message, string $day): array
    {
        return ['ok' => false, 'message' => $message, 'day' => $day, 'vms' => 0, 'created' => 0, 'known' => 0,
            'corrected' => 0, 'frozen' => 0, 'unpriced' => 0, 'unread' => 0, 'rejected' => 0];
    }

    /**
     * Écrit les coûts d'un jour, l'inventaire et le jour lu.
     *
     * @param list<Vm> $vms
     * @param list<string>|null $hosts Hôtes couverts par la lecture ; null : toute la plateforme.
     * @param string $label Nom montré dans le journal des imports.
     * @return Result
     */
    private function store(array $vms, string $day, ?array $hosts, string $label): array
    {
        $id = (int) $this->getID();
        $entity = (int) $this->fields['entities_id'];
        $kind = (string) $this->fields['kind'];
        $priced = Machines::price($vms, $id, $this->grids());
        $rows = Machines::costRows(
            $priced,
            $kind,
            $this->kind()['label'],
            (string) $this->fields['name'],
            $id,
            (string) $this->fields['currency'],
            $day
        );
        $parsed = ['rows' => $rows, 'rejected' => 0];
        $importer = new CostImporter();
        $corrected = $importer->correct($rows, $entity);
        $preview = $importer->preview($parsed, $entity);
        $import = $preview['new'] > 0 ? $importer->import($parsed, $entity, $label, $kind) : null;
        if ($rows !== [] && $preview['frozen'] === 0) {
            $costed = array_values(array_filter($priced, static fn (array $vm): bool => $vm['monthly'] !== null));
            $keys = [];
            foreach ($rows as $i => $row) {
                $keys[$hosts === null ? '' : $costed[$i]['host']] = $row['source_key'];
            }
            $this->markDay($day, $keys);
        }
        $this->storeInventory($priced, $day, $hosts);
        $this->writeStatus([
            'last_read' => self::now(), 'last_success' => self::now(), 'last_status' => self::STATUS_OK,
            'last_message' => '',
        ]);
        $unread = count(array_filter($priced, static fn (array $vm): bool => !$vm['readable']));

        return [
            'ok'        => true,
            'message'   => '',
            'day'       => $day,
            'vms'       => count($priced),
            'created'   => $import['created'] ?? 0,
            'known'     => $import['known'] ?? $preview['known'],
            'corrected' => $corrected,
            'frozen'    => $preview['frozen'],
            'unpriced'  => count($priced) - count($rows) - $unread,
            'unread'    => $unread,
            'rejected'  => 0,
        ];
    }

    /**
     * Retient qu'un jour a été lu, avec l'import qui porte ses lignes : si cet import est supprimé, le jour
     * redevient un jour sans coût.
     *
     * @param array<string, string> $keys Clé d'une ligne de coût du jour, par hôte lu ('' : plateforme entière).
     */
    private function markDay(string $day, array $keys): void
    {
        global $DB;

        $read = $this->daysRead();
        foreach ($keys as $host => $key) {
            if (in_array($day, $read[$host] ?? [], true)) {
                continue;
            }
            $line = $DB->request([
                'SELECT' => ['plugin_finops_costimports_id'],
                'FROM'   => CostTables::LINES,
                'WHERE'  => ['entities_id' => (int) $this->fields['entities_id'], 'source_key' => $key],
                'LIMIT'  => 1,
            ])->current();
            $where = [
                VirtualTables::FOREIGN_KEY => (int) $this->getID(), 'host' => (string) $host, 'usage_date' => $day,
            ];
            $DB->updateOrInsert(
                VirtualTables::DAYS,
                ['plugin_finops_costimports_id' => (int) ($line['plugin_finops_costimports_id'] ?? 0)] + $where,
                $where
            );
        }
    }

    /**
     * Jours lus de chaque hôte ('' : plateforme entière) dont l'import existe toujours, dans l'ordre.
     *
     * @return array<string, list<string>>
     */
    private function daysRead(): array
    {
        global $DB;

        $days = VirtualTables::DAYS;
        $iterator = $DB->request([
            'SELECT'     => [$days . '.usage_date', $days . '.host'],
            'FROM'       => $days,
            'INNER JOIN' => [CostTables::IMPORTS => [
                'ON' => [$days => 'plugin_finops_costimports_id', CostTables::IMPORTS => 'id'],
            ]],
            'WHERE'      => [$days . '.' . VirtualTables::FOREIGN_KEY => (int) $this->getID()],
            'ORDER'      => [$days . '.host', $days . '.usage_date'],
        ]);

        $read = [];
        foreach ($iterator as $row) {
            $read[(string) $row['host']][] = (string) $row['usage_date'];
        }

        return $read;
    }

    /**
     * Remplace l'inventaire par celui qui vient d'être lu, sauf s'il est plus ancien que celui enregistré.
     *
     * @param list<PricedVm> $vms
     * @param list<string>|null $hosts Hôtes couverts par la lecture ; null : toute la plateforme.
     */
    private function storeInventory(array $vms, string $day, ?array $hosts): void
    {
        global $DB;

        $platform = [VirtualTables::FOREIGN_KEY => (int) $this->getID()];
        $scope = $hosts === null
            ? $platform
            : $platform + ['OR' => ['host' => $hosts, 'ref' => array_column($vms, 'ref')]];
        $newer = ['usage_date' => ['>', $day]];
        if (countElementsInTable(VirtualTables::VMS, $scope + $newer) > 0) {
            return;
        }
        $DB->beginTransaction();
        try {
            $DB->delete(VirtualTables::VMS, $scope);
            foreach ($vms as $vm) {
                $DB->insert(VirtualTables::VMS, $platform + [
                    'entities_id'   => (int) $this->fields['entities_id'],
                    'ref'           => $vm['ref'],
                    'uuid'          => $vm['uuid'],
                    'resource'      => $vm['resource'],
                    'name'          => $vm['name'],
                    'type'          => $vm['type'],
                    'power'         => $vm['power'],
                    'host'          => $vm['host'],
                    'cluster'       => $vm['cluster'],
                    'vcpu'          => $vm['vcpu'],
                    'memory_mb'     => $vm['memory_mb'],
                    'disk_mb'       => $vm['disk_mb'],
                    'unknown_disks' => $vm['unknown_disks'],
                    'is_readable'   => (int) $vm['readable'],
                    'monthly_cost'  => $vm['monthly'] === null ? null : number_format($vm['monthly'], 6, '.', ''),
                    'usage_date'    => $day,
                ]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

    private static function now(): string
    {
        return (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(array $values): void
    {
        global $DB;

        $DB->update(VirtualTables::PLATFORMS, $values, ['id' => (int) $this->getID()]);
        $this->fields = $values + $this->fields;
    }

    /**
     * @param Result $result
     */
    public static function summary(array $result): string
    {
        $parts = [sprintf(
            __(
                'Reading of %1$s: %2$d machines, %3$d new cost lines, %4$d already known, %5$d amounts corrected.',
                'finops'
            ),
            \Html::convDate($result['day']),
            $result['vms'],
            $result['created'],
            $result['known'],
            $result['corrected']
        )];
        if ($result['unpriced'] > 0) {
            $parts[] = sprintf(_n(
                '%d machine has no cost: a price is missing.',
                '%d machines have no cost: a price is missing.',
                $result['unpriced'],
                'finops'
            ), $result['unpriced']);
        }
        if ($result['unread'] > 0) {
            $parts[] = sprintf(_n(
                '%d machine has no cost: its allocations could not be read.',
                '%d machines have no cost: their allocations could not be read.',
                $result['unread'],
                'finops'
            ), $result['unread']);
        }
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(_n(
                '%d line of the file was rejected (invalid date, no host, no identifier or duplicate).',
                '%d lines of the file were rejected (invalid date, no host, no identifier or duplicate).',
                $result['rejected'],
                'finops'
            ), $result['rejected']);
        }
        if ($result['frozen'] > 0) {
            $parts[] = sprintf(_n(
                '%d line belongs to a closed month and was not imported.',
                '%d lines belong to a closed month and were not imported.',
                $result['frozen'],
                'finops'
            ), $result['frozen']);
        }

        return implode(' ', $parts);
    }

    /**
     * Plateformes des entités de la session, sans identifiant ni secret (seulement leur présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => VirtualTables::PLATFORMS,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(VirtualTables::PLATFORMS, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $platform = new self();
            $platform->fields = $row;
            $rows[] = $platform->present();
        }

        return $rows;
    }

    /**
     * Plateforme présentée aux gabarits, sans identifiant ni secret.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $row = $this->fields;
        $kind = $this->kind();
        $address = ScpClient::urlParts((string) $row['url']);
        $where = [VirtualTables::FOREIGN_KEY => (int) $row['id']];
        $failed = (string) $row['last_status'] === self::STATUS_ERROR;

        return [
            'id'                => (int) $row['id'],
            'kind'              => (string) $row['kind'],
            'product'           => $kind['label'],
            'api'               => $kind['api'],
            'file'              => $kind['file'],
            'clusters'          => $kind['clusters'],
            'name'              => (string) $row['name'],
            'entities_id'       => (int) $row['entities_id'],
            'entity'            => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'url'               => (string) $row['url'],
            'api_host'          => $address['host'],
            'api_port'          => $address['port'],
            'allow_self_signed' => (bool) $row['allow_self_signed'],
            'is_scheduled'      => (bool) $row['is_scheduled'],
            'currency'          => (string) $row['currency'],
            'keys_set'          => (string) $row['login'] !== '' && (string) $row['secret'] !== '',
            'prices'            => $this->prices(),
            'known_names'       => $this->knownNames($kind['clusters']),
            'vm_count'          => countElementsInTable(VirtualTables::VMS, $where),
            'last_read'         => (string) $row['last_read'],
            'last_success'      => (string) $row['last_success'],
            'status'            => (string) $row['last_status'],
            'failure'           => $failed ? (new VirtException((string) $row['last_message']))->label() : '',
        ] + array_intersect_key($row, array_flip(PriceGrid::FIELDS));
    }

    /**
     * Dernier inventaire de la plateforme (déjà vérifiée par l'appelant), avec l'actif rattaché ou proposé
     * de chaque machine, et les jours lus.
     *
     * @param string|null $today Jour courant (tests).
     * @return array{vms: list<array<string, mixed>>, totals: array<string, float|int>, day: string,
     *     coverage: list<array{month: string, host: string, read: int, missing: list<string>}>}
     */
    public function inventory(?string $today = null): array
    {
        global $DB;

        $vms = array_values(iterator_to_array($DB->request([
            'FROM'  => VirtualTables::VMS,
            'WHERE' => [VirtualTables::FOREIGN_KEY => (int) $this->getID()],
            'ORDER' => 'name',
        ])));
        $links = VmLinks::resolve(array_map(static fn (array $vm): array => [
            'resource' => (string) $vm['resource'], 'uuid' => (string) $vm['uuid'], 'name' => (string) $vm['name'],
        ], $vms), (int) $this->fields['entities_id'], (string) $this->fields['kind']);
        $totals = ['vcpu' => 0, 'memory_mb' => 0, 'disk_mb' => 0, 'cost' => 0.0, 'linked' => 0, 'without_cost' => 0];
        foreach ($vms as $i => $vm) {
            $vms[$i] = $links[$i] + $vm;
            foreach (['vcpu', 'memory_mb', 'disk_mb'] as $field) {
                $totals[$field] += (int) $vm[$field];
            }
            $totals['cost'] += (float) $vm['monthly_cost'];
            $totals['linked'] += $links[$i]['linked'] !== '' ? 1 : 0;
            $totals['without_cost'] += $vm['monthly_cost'] === null ? 1 : 0;
        }

        return [
            'vms'      => $vms,
            'totals'   => $totals,
            'day'      => $vms === [] ? '' : (string) max(array_column($vms, 'usage_date')),
            'coverage' => $this->coverage($today ?? substr(self::now(), 0, 10)),
        ];
    }

    /**
     * Jours avec un coût et jours sans coût du mois courant et du mois précédent, à partir du premier jour lu.
     * Avec un fichier par hôte, chaque hôte a ses jours : le jour d'un hôte oublié n'est pas passé sous silence.
     *
     * @return list<array{month: string, host: string, read: int, missing: list<string>}>
     */
    private function coverage(string $today): array
    {
        $coverage = [];
        $current = new \DateTimeImmutable(substr($today, 0, 7) . '-01');
        foreach ($this->daysRead() as $host => $read) {
            foreach ([$current, $current->modify('-1 month')] as $date) {
                $month = $date->format('Y-m');
                if (substr($read[0], 0, 7) <= $month) {
                    $coverage[] = [
                        'month'   => $month,
                        'host'    => (string) $host,
                        'read'    => count(array_filter(
                            $read,
                            static fn (string $day): bool => str_starts_with($day, $month)
                        )),
                        'missing' => Machines::missingDays($read, $month, $read[0], $today),
                    ];
                }
            }
        }

        return $coverage;
    }

    /**
     * Prix actuels d'une ressource du dernier inventaire et jours sans coût d'un mois (issue #13) ; null si
     * aucune plateforme ne la connaît plus. L'appelant a vérifié l'entité de la ressource.
     *
     * @return array{grid: PriceGrid, missing: list<string>}|null
     */
    public static function pricing(string $kind, int $entity, string $resource, string $month, string $today): ?array
    {
        global $DB;

        $vms = VirtualTables::VMS;
        $platforms = VirtualTables::PLATFORMS;
        $vm = $DB->request([
            'SELECT'     => [$vms . '.host', $vms . '.cluster', $vms . '.' . VirtualTables::FOREIGN_KEY],
            'FROM'       => $vms,
            'INNER JOIN' => [$platforms => ['ON' => [$vms => VirtualTables::FOREIGN_KEY, $platforms => 'id']]],
            'WHERE'      => [
                $platforms . '.kind'        => $kind,
                $platforms . '.entities_id' => $entity,
                $vms . '.resource'          => $resource,
            ],
            'ORDER'      => [$vms . '.usage_date DESC', $vms . '.id DESC'],
            'LIMIT'      => 1,
        ])->current();
        $platform = new self();
        if ($vm === null || !$platform->getFromDB((int) $vm[VirtualTables::FOREIGN_KEY])) {
            return null;
        }
        $host = (string) $vm['host'];
        $days = $platform->daysRead();
        $read = $days[$host] ?? $days[''] ?? [];

        return [
            'grid'    => $platform->grids()(['host' => $host, 'cluster' => (string) $vm['cluster']]),
            'missing' => $read === [] ? [] : Machines::missingDays($read, $month, $read[0], $today),
        ];
    }

    /**
     * Rattache une machine de l'inventaire à un ordinateur, par sa ressource. Faux si la machine ou la
     * ressource n'existe pas, ou si un droit manque.
     */
    public static function linkVm(int $vmId, int $computerId): bool
    {
        global $DB;

        $vm = $DB->request(['FROM' => VirtualTables::VMS, 'WHERE' => ['id' => $vmId], 'LIMIT' => 1])->current();
        $platform = new self();

        return $vm !== null && $platform->can((int) $vm[VirtualTables::FOREIGN_KEY], READ)
            && VmLinks::link(
                (int) $platform->fields['entities_id'],
                (string) $platform->fields['kind'],
                (string) $vm['resource'],
                $computerId
            );
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Reads every day the virtualization platforms marked for it', 'finops')]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les plateformes cochées « lecture planifiée ».
     */
    public static function cronVirtplatforms(CronTask $task): int
    {
        global $DB;

        $read = 0;
        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => VirtualTables::PLATFORMS,
            'WHERE'  => ['is_scheduled' => 1],
            'ORDER'  => 'id',
        ]);
        foreach ($iterator as $row) {
            $platform = new self();
            if (!$platform->getFromDB((int) $row['id'])) {
                continue;
            }
            $result = $platform->read();
            $message = $result['ok'] ? self::summary($result) : $result['message'];
            $task->log($platform->fields['name'] . ': ' . $message);
            $read += $result['ok'] ? 1 : 0;
        }
        $task->addVolume($read);

        return $read > 0 ? 1 : 0;
    }
}
