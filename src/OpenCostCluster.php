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
use GlpiPlugin\Finops\Install\OpenCostTables;
use GlpiPlugin\Finops\OpenCost\AllocationReader;
use GlpiPlugin\Finops\OpenCost\HttpOpenCostTransport;
use GlpiPlugin\Finops\OpenCost\OpenCostClient;
use GlpiPlugin\Finops\OpenCost\OpenCostException;
use GlpiPlugin\Finops\OpenCost\OpenCostTransport;
use GlpiPlugin\Finops\Sangfor\ScpClient;
use Session;

/**
 * Cluster Kubernetes lu par OpenCost (issue #131). Gérer les clusters exige le droit de configuration
 * de GLPI ; lancer une lecture, le droit d'import du plugin ; voir la répartition, le droit de lecture.
 *
 * Double compte : par défaut (MODE_SPLIT), les coûts lus ne font que répartir ceux des nœuds, déjà
 * importés d'un fournisseur : aucune ligne de coût n'est créée. Ils ne sont ajoutés (MODE_COUNT) que
 * si l'administrateur déclare que le cluster n'est facturé nulle part ailleurs.
 *
 * Seuls des jours terminés (UTC) sont lus, une seule fois (read_until), et additionnés au mois : la
 * durée de conservation de Prometheus ne fait donc perdre aucun jour déjà lu. Un mois clos ne change
 * plus : ni ses coûts, ni les réglages qui lui sont appliqués (gardés avec le mois).
 *
 * @phpstan-import-type Item from AllocationReader
 */
class OpenCostCluster extends RecordBase
{
    use ConfigManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Colonne chiffrée par GLPIKey, déclarée dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [OpenCostTables::CLUSTERS . '.token'];

    public const MIN_MONTHS = 1;
    public const MAX_MONTHS = 12;

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public const CRON_NAME = 'opencostallocation';

    /** Réglages gardés avec chaque mois. */
    private const MONTH_SETTINGS = ['billing_mode', 'idle_mode', 'billed_scope', 'billed_value', 'currency'];

    /** Coûts qui paient les nœuds du cluster. */
    public const SCOPES = [
        AllocationMath::SHARED_NONE, CostBudget::SCOPE_PROVIDER, CostBudget::SCOPE_ACCOUNT,
        AllocationMath::DIMENSION_SERVICE, CostBudget::SCOPE_TAG,
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('Kubernetes cluster (OpenCost)', 'Kubernetes clusters (OpenCost)', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-topology-star-3';
    }

    /**
     * Listes du formulaire.
     *
     * @return array{modes: array<string, string>, idle: array<string, string>, scopes: array<string, string>,
     *     min_months: int, max_months: int}
     */
    public static function options(): array
    {
        return [
            'modes'      => [
                OpenCostMath::MODE_SPLIT => __(
                    'Its nodes are already in the imported costs: only split them',
                    'finops'
                ),
                OpenCostMath::MODE_COUNT => __('It is billed nowhere else: add its costs to the totals', 'finops'),
            ],
            'idle'       => [
                OpenCostMath::IDLE_SEPARATE => __('Shown separately', 'finops'),
                OpenCostMath::IDLE_SHARED   => __(
                    'Shared between the namespaces, in proportion to their cost',
                    'finops'
                ),
            ],
            'scopes'     => array_intersect_key(
                [AllocationMath::SHARED_NONE => __('Not chosen yet', 'finops')] + ChargebackRule::sharedScopes(),
                array_flip(self::SCOPES)
            ),
            'min_months' => self::MIN_MONTHS,
            'max_months' => self::MAX_MONTHS,
        ];
    }

    /** Lancer une lecture : droit d'import du plugin. */
    public static function canLaunchRead(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, CREATE);
    }

    public function prepareInputForAdd($input)
    {
        return $this->validate($input, true);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input, false);
    }

    /**
     * Les réglages changés s'appliquent aux mois non clos ; leurs lignes de coût sont refaites.
     */
    public function post_updateItem($history = true) // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    {
        parent::post_updateItem($history);
        if (array_intersect(self::MONTH_SETTINGS, $this->updates) !== []) {
            $this->applySettings();
        }
    }

    /**
     * Un cluster dont un mois est clos ne se supprime pas tant que ce mois n'est pas rouvert : sa
     * répartition disparaîtrait.
     */
    public function canPurgeItem(): bool
    {
        return parent::canPurgeItem() && !$this->hasClosedMonth();
    }

    public function hasClosedMonth(): bool
    {
        foreach ($this->months() as $month) {
            if ($month['closed']) {
                return true;
            }
        }

        return false;
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $ids = array_column($this->months(), 'id');
        if ($ids !== []) {
            $DB->delete(OpenCostTables::ALLOCATIONS, ['plugin_finops_opencostmonths_id' => $ids]);
            $DB->delete(OpenCostTables::MONTHS, ['id' => $ids]);
        }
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
            if (!$creation && $clean['entities_id'] !== (int) $this->fields['entities_id'] && $this->months() !== []) {
                return $this->refuse(__(
                    'The entity cannot change once costs have been read: add another cluster instead.',
                    'finops'
                ));
            }
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse(__('Give the cluster a name.', 'finops'));
            }
        }
        // Nom et port envoyés séparément par le formulaire, comme pour Sangfor SCP (issue #48).
        $split = isset($input['api_host']) || isset($input['api_port']);
        if ($split || $creation || isset($input['url'])) {
            $clean['url'] = $split
                ? ScpClient::urlFromParts((string) ($input['api_host'] ?? ''), (string) ($input['api_port'] ?? ''))
                : ScpClient::normalizeUrl((string) ($input['url'] ?? ''));
            if ($clean['url'] === null) {
                return $this->refuse(__(
                    'The address of OpenCost is https:// followed by its name or IP address, and an '
                    . 'optional port, without path.',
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
        if ($creation || isset($input['months'])) {
            $clean['months'] = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) ($input['months'] ?? 1)));
        }
        if ($creation || isset($input['currency'])) {
            $clean['currency'] = strtoupper(trim((string) ($input['currency'] ?? '')));
            if (preg_match('/^[A-Z]{3}$/', $clean['currency']) !== 1) {
                return $this->refuse(
                    __('Give the currency of OpenCost as a three-letter code (EUR, USD...).', 'finops')
                );
            }
        }
        $token = trim((string) ($input['token'] ?? ''));
        if ($token !== '') {
            if (preg_match('/^[\x21-\x7E]{1,4096}$/', $token) !== 1) {
                return $this->refuse(__('The token is too long or contains spaces.', 'finops'));
            }
            $clean['token'] = (new GLPIKey())->encrypt($token);
        } elseif ($creation || !empty($input['_clear_token'])) {
            $clean['token'] = '';
        }
        if (!$creation && !$this->keepsToken($clean)) {
            return $this->refuse(__(
                'Not saved: the server address or the certificate check changed. Enter the token again, or '
                . 'delete it: a saved token is only used with the server it was entered for.',
                'finops'
            ));
        }

        return $this->validateBilling($input, $clean, $creation);
    }

    /**
     * Choix contre le double compte, et coûts qui paient les nœuds.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $clean
     * @return array<string, mixed>|false
     */
    private function validateBilling(array $input, array $clean, bool $creation): array|false
    {
        $lists = [
            'billing_mode' => [OpenCostMath::MODES, OpenCostMath::MODE_SPLIT],
            'idle_mode'    => [OpenCostMath::IDLE_MODES, OpenCostMath::IDLE_SEPARATE],
            'billed_scope' => [self::SCOPES, AllocationMath::SHARED_NONE],
        ];
        foreach ($lists as $field => [$allowed, $default]) {
            if ($creation || isset($input[$field])) {
                $value = (string) ($input[$field] ?? $default);
                $clean[$field] = in_array($value, $allowed, true) ? $value : $default;
            }
        }
        if ($creation || isset($input['billed_value'])) {
            $clean['billed_value'] = CsvCostParser::clean((string) ($input['billed_value'] ?? ''));
        }
        $scope = (string) ($clean['billed_scope'] ?? $this->fields['billed_scope'] ?? '');
        $value = (string) ($clean['billed_value'] ?? $this->fields['billed_value'] ?? '');
        if ($scope === AllocationMath::SHARED_NONE) {
            return $clean;
        }
        if ($value === '') {
            return $this->refuse(__('Write the provider, account, service or tag that pays for the nodes.', 'finops'));
        }
        if ($scope === CostBudget::SCOPE_TAG && preg_match('/^[^=]*[^=\s][^=]*=.*\S/', $value) !== 1) {
            return $this->refuse(__('Write the tag as key=value.', 'finops'));
        }

        return $clean;
    }

    /**
     * Le jeton enregistré reste lié à son serveur : même adresse et certificat toujours vérifié, ou
     * jeton saisi de nouveau ou supprimé.
     *
     * @param array<string, mixed> $clean valeurs à enregistrer
     */
    private function keepsToken(array $clean): bool
    {
        if (isset($clean['token']) || (string) ($this->fields['token'] ?? '') === '') {
            return true;
        }
        $saved = (string) ($this->fields['url'] ?? '');
        $unchecked = !empty($clean['allow_self_signed']) && empty($this->fields['allow_self_signed']);

        return !$unchecked && SecretBinding::sameServer($saved, (string) ($clean['url'] ?? $saved));
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    /**
     * Mois lus, du plus récent au plus ancien : closed, clos par l'export comptable ; is_final, tous ses
     * jours ont été demandés.
     *
     * @return list<array<string, mixed>>
     */
    public function months(): array
    {
        global $DB;

        $closed = ClosedMonth::months((int) ($this->fields['entities_id'] ?? 0));
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => OpenCostTables::MONTHS,
            'WHERE' => ['plugin_finops_opencostclusters_id' => (int) $this->getID()],
            'ORDER' => 'usage_month DESC',
        ]);
        foreach ($iterator as $row) {
            $month = (string) $row['usage_month'];
            $rows[] = [
                'closed'   => isset($closed[$month]),
                'is_final' => (string) ($this->fields['read_until'] ?? '') >= OpenCostMath::nextMonth($month),
            ] + $row;
        }

        return $rows;
    }

    /**
     * Coûts lus d'un ou plusieurs mois (identifiants de MONTHS).
     *
     * @param list<int> $monthIds
     * @return array<int, array<string, Item>>
     */
    public static function items(array $monthIds): array
    {
        global $DB;

        if ($monthIds === []) {
            return [];
        }
        $items = [];
        $iterator = $DB->request([
            'FROM'  => OpenCostTables::ALLOCATIONS,
            'WHERE' => ['plugin_finops_opencostmonths_id' => $monthIds],
            'ORDER' => ['cost DESC', 'id'],
        ]);
        foreach ($iterator as $row) {
            $items[(int) $row['plugin_finops_opencostmonths_id']][(string) $row['alloc_key']] = [
                'kind'            => (string) $row['kind'],
                'cluster'         => (string) $row['cluster'],
                'namespace'       => (string) $row['namespace'],
                'controller_kind' => (string) $row['controller_kind'],
                'controller'      => (string) $row['controller'],
                'cost'            => (float) $row['cost'],
            ];
        }

        return $items;
    }

    /**
     * Lit les jours terminés pas encore lus. Chaque période lue est enregistrée d'un bloc avec
     * read_until : un échec garde les jours déjà lus et la lecture suivante reprend au même endroit.
     * Les jours d'un mois clos ne sont ni demandés ni ajoutés.
     *
     * @return array{ok: bool, message: string, days: int, created: int, rejected: int}
     */
    public function readCosts(?OpenCostTransport $transport = null, ?string $today = null): array
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $today ??= gmdate('Y-m-d');
        $start = (string) ($this->fields['read_until'] ?? '');
        if ($start === '') {
            $back = max(self::MIN_MONTHS, min(self::MAX_MONTHS, (int) $this->fields['months'])) - 1;
            $start = (new \DateTimeImmutable(substr($today, 0, 7) . '-01'))
                ->modify('-' . $back . ' months')->format('Y-m-d');
        }
        $closed = ClosedMonth::months((int) $this->fields['entities_id']);
        $days = 0;
        $rejected = 0;
        $status = ['last_read' => $now, 'last_success' => $now, 'last_status' => self::STATUS_OK, 'last_message' => ''];
        $message = '';
        try {
            $client = new OpenCostClient(
                $transport ?? new HttpOpenCostTransport((bool) $this->fields['allow_self_signed']),
                (string) $this->fields['url'],
                (string) $this->fields['token'] === ''
                    ? ''
                    : (string) (new GLPIKey())->decrypt((string) $this->fields['token'])
            );
            foreach (OpenCostMath::chunks($start, $today) as [$from, $to]) {
                $read = isset($closed[substr($from, 0, 7)])
                    ? null
                    : AllocationReader::sum($client->dailyAllocations($from, $to));
                $this->store($from, $to, $read, $now);
                $days += $read['days'] ?? 0;
                $rejected += $read['rejected'] ?? 0;
            }
        } catch (OpenCostException $e) {
            $status = ['last_read' => $now, 'last_status' => self::STATUS_ERROR, 'last_message' => $e->reason];
            $message = $e->label();
        }
        $created = $this->postLines();
        $this->writeStatus($status);

        return ['ok' => $message === '', 'message' => $message, 'days' => $days, 'created' => $created,
            'rejected' => $rejected];
    }

    /**
     * Ajoute une période lue à son mois et avance read_until, d'un seul bloc. Si une autre lecture a
     * avancé entre-temps, rien n'est écrit.
     *
     * @param array{items: array<string, Item>, days: int, rejected: int}|null $read null : mois clos.
     */
    private function store(string $from, string $to, ?array $read, string $now): void
    {
        global $DB;

        $where = ['id' => (int) $this->getID()];
        $DB->beginTransaction();
        try {
            // La modification verrouille la ligne : une autre lecture attend ici, puis voit la nouvelle date.
            $DB->update(OpenCostTables::CLUSTERS, ['last_read' => $now], $where);
            $saved = $DB->request([
                'SELECT' => ['read_until'], 'FROM' => OpenCostTables::CLUSTERS, 'WHERE' => $where,
            ])->current();
            if ($saved === null || (string) $saved['read_until'] !== (string) ($this->fields['read_until'] ?? '')) {
                throw new OpenCostException(OpenCostException::R_BUSY);
            }
            $DB->update(OpenCostTables::CLUSTERS, ['read_until' => $to], $where);
            if ($read !== null) {
                $this->addToMonth(substr($from, 0, 7), $to, $read, $now);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        $this->fields['read_until'] = $to;
    }

    /**
     * @param array{items: array<string, Item>, days: int, rejected: int} $read
     */
    private function addToMonth(string $month, string $to, array $read, string $now): void
    {
        global $DB;

        $where = ['plugin_finops_opencostclusters_id' => (int) $this->getID(), 'usage_month' => $month];
        $row = $DB->request(['FROM' => OpenCostTables::MONTHS, 'WHERE' => $where, 'LIMIT' => 1])->current();
        $values = ['days' => (int) ($row['days'] ?? 0) + $read['days'], 'date_mod' => $now];
        if ($row === null) {
            $DB->insert(OpenCostTables::MONTHS, $where + $values + $this->monthSettings()
                + ['entities_id' => (int) $this->fields['entities_id']]);
            $id = (int) $DB->insertId();
        } else {
            $id = (int) $row['id'];
            $DB->update(OpenCostTables::MONTHS, $values, ['id' => $id]);
        }
        $known = self::items([$id])[$id] ?? [];
        foreach ($read['items'] as $key => $item) {
            $cost = number_format(min(($known[$key]['cost'] ?? 0.0) + $item['cost'], 1.0e12), 6, '.', '');
            if (isset($known[$key])) {
                $DB->update(OpenCostTables::ALLOCATIONS, ['cost' => $cost], [
                    'plugin_finops_opencostmonths_id' => $id, 'alloc_key' => $key,
                ]);
                continue;
            }
            $DB->insert(OpenCostTables::ALLOCATIONS, [
                'plugin_finops_opencostmonths_id' => $id, 'alloc_key' => $key, 'cost' => $cost,
            ] + $item);
        }
        $lastDay = (new \DateTimeImmutable($to))->modify('-1 day')->format('Y-m-d');
        foreach (OpenCostMath::byNamespace($read['items']) as $namespace) {
            if ($namespace['kind'] === AllocationReader::KIND_WORKLOAD) {
                $this->seeNamespace($namespace['cluster'], $namespace['namespace'], $month . '-01', $lastDay, $now);
            }
        }
    }

    /**
     * Ressource du namespace, qui porte son rattachement à une application, dans les deux modes.
     */
    private function seeNamespace(string $cluster, string $namespace, string $first, string $last, string $now): void
    {
        global $DB;

        $where = [
            'entities_id' => (int) $this->fields['entities_id'],
            'provider'    => OpenCostMath::PROVIDER,
            'resource'    => OpenCostMath::resource((int) $this->getID(), $cluster, $namespace),
        ];
        $values = [
            'account'   => (string) $this->fields['name'],
            'service'   => $namespace,
            'last_seen' => $last,
            'tags'      => CsvCostParser::parseTags((string) json_encode([OpenCostMath::TAG => $namespace])),
            'date_mod'  => $now,
        ];
        if (countElementsInTable(CostTables::RESOURCES, $where) > 0) {
            $DB->update(CostTables::RESOURCES, $values, $where);
            return;
        }
        $DB->insert(CostTables::RESOURCES, $where + $values + ['first_seen' => $first, 'date_creation' => $now]);
    }

    /**
     * @return array<string, string>
     */
    private function monthSettings(): array
    {
        $settings = [];
        foreach (self::MONTH_SETTINGS as $field) {
            $settings[$field] = (string) $this->fields[$field];
        }

        return $settings;
    }

    /**
     * Crée les lignes de coût des mois terminés, seulement si le cluster n'est facturé nulle part
     * ailleurs. Une ligne déjà créée ne l'est pas deux fois.
     */
    private function postLines(): int
    {
        $months = array_filter($this->months(), static fn (array $month): bool
            => $month['billing_mode'] === OpenCostMath::MODE_COUNT && $month['is_final'] && !$month['closed']);
        $items = self::items(array_map(static fn (array $month): int => (int) $month['id'], array_values($months)));
        $rows = [];
        foreach ($months as $month) {
            array_push($rows, ...OpenCostMath::costRows(
                $items[(int) $month['id']] ?? [],
                (string) $month['idle_mode'],
                (string) $month['currency'],
                (string) $this->fields['name'],
                (int) $this->getID(),
                (string) $month['usage_month']
            ));
        }
        $entity = (int) $this->fields['entities_id'];
        $importer = new CostImporter();
        $parsed = ['rows' => $rows, 'rejected' => 0];
        if ($rows === [] || $importer->preview($parsed, $entity)['new'] === 0) {
            return 0;
        }

        return $importer->import($parsed, $entity, (string) $this->fields['name'], OpenCostMath::PROVIDER)['created'];
    }

    /**
     * Applique les réglages aux mois non clos : lignes de coût d'avant retirées, puis recréées si le
     * cluster n'est facturé nulle part ailleurs. Passer à la répartition ne laisse donc aucun double.
     */
    private function applySettings(): void
    {
        global $DB;

        $clusterId = (int) $this->getID();
        $open = array_filter($this->months(), static fn (array $month): bool => !$month['closed']);
        $items = self::items(array_map(static fn (array $month): int => (int) $month['id'], array_values($open)));
        $DB->beginTransaction();
        try {
            foreach ($open as $month) {
                $keys = array_map(
                    static fn (string $key): string
                        => OpenCostMath::lineKey($clusterId, (string) $month['usage_month'], $key),
                    array_map('strval', array_keys($items[(int) $month['id']] ?? []))
                );
                foreach (array_chunk($keys, 500) as $chunk) {
                    $DB->delete(CostTables::LINES, [
                        'entities_id' => (int) $month['entities_id'],
                        'provider'    => OpenCostMath::PROVIDER,
                        'source_key'  => $chunk,
                    ]);
                }
                $DB->update(OpenCostTables::MONTHS, $this->monthSettings(), ['id' => (int) $month['id']]);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        $this->postLines();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeStatus(array $values): void
    {
        global $DB;

        $DB->update(OpenCostTables::CLUSTERS, $values, ['id' => (int) $this->getID()]);
        $this->fields = $values + $this->fields;
    }

    /** Message traduit du dernier échec enregistré. */
    public static function failureLabel(string $reason): string
    {
        return (new OpenCostException($reason))->label();
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Reads the Kubernetes costs of the OpenCost clusters marked for it', 'finops')]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les clusters cochés « lecture planifiée ».
     */
    public static function cronOpencostallocation(CronTask $task): int
    {
        global $DB;

        $read = 0;
        $iterator = $DB->request([
            'SELECT' => ['id'], 'FROM' => OpenCostTables::CLUSTERS, 'WHERE' => ['is_scheduled' => 1], 'ORDER' => 'id',
        ]);
        foreach ($iterator as $row) {
            $cluster = new self();
            if (!$cluster->getFromDB((int) $row['id'])) {
                continue;
            }
            $result = $cluster->readCosts();
            $read++;
            $task->addVolume($result['days']);
            $task->log(sprintf('%s: %s', (string) $cluster->fields['name'], self::readSummary($result)));
        }

        return $read > 0 ? 1 : 0;
    }

    /**
     * Bilan traduit d'une lecture.
     *
     * @param array{ok: bool, message: string, days: int, created: int, rejected: int} $result
     */
    public static function readSummary(array $result): string
    {
        $parts = $result['ok']
            ? []
            : [sprintf(__('OpenCost read failed, the days already read are kept: %s', 'finops'), $result['message'])];
        $parts[] = sprintf(
            __('OpenCost read: %1$d days with costs, %2$d new cost lines.', 'finops'),
            $result['days'],
            $result['created']
        );
        if ($result['rejected'] > 0) {
            $parts[] = sprintf(
                _n('%d unreadable cost left out.', '%d unreadable costs left out.', $result['rejected'], 'finops'),
                $result['rejected']
            );
        }

        return implode(' ', $parts);
    }

    /**
     * Clusters des entités de la session, sans le jeton (seulement sa présence).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => OpenCostTables::CLUSTERS,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(OpenCostTables::CLUSTERS, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $address = ScpClient::urlParts((string) $row['url']);
            $rows[] = [
                'id'                => (int) $row['id'],
                'name'              => (string) $row['name'],
                'entities_id'       => (int) $row['entities_id'],
                'entity'            => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'url'               => (string) $row['url'],
                'api_host'          => $address['host'],
                'api_port'          => $address['port'],
                'token_set'         => (string) $row['token'] !== '',
                'allow_self_signed' => (bool) $row['allow_self_signed'],
                'billing_mode'      => (string) $row['billing_mode'],
                'idle_mode'         => (string) $row['idle_mode'],
                'billed_scope'      => (string) $row['billed_scope'],
                'billed_value'      => (string) $row['billed_value'],
                'currency'          => (string) $row['currency'],
                'months'            => (int) $row['months'],
                'is_scheduled'      => (bool) $row['is_scheduled'],
                'read_until'        => (string) ($row['read_until'] ?? ''),
                'last_read'         => (string) $row['last_read'],
                'last_success'      => (string) $row['last_success'],
                'status'            => (string) $row['last_status'],
                'failure'           => (string) $row['last_status'] === self::STATUS_ERROR
                    ? self::failureLabel((string) $row['last_message'])
                    : '',
            ];
        }

        return $rows;
    }
}
