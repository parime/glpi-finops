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

use CommonGLPI;
use Contract;
use CronTask;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Compat\ReAuthentication;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\TimeCreditTables;
use Session;
use Ticket;
use Ticket_Contract;
use User;

/**
 * Forfait de temps (issue #138) : une période de crédit (dates, heures ou jours achetés, report du
 * reliquat) posée sur un contrat GLPI. Le contrat, sa liaison aux tickets et la durée des tâches
 * restent ceux du cœur ; le plugin ne tient que le crédit, la règle d'arrondi, les seuils d'alerte
 * et les tâches marquées « non décomptées ». Onglet sur la fiche du contrat et sur le ticket ; liste
 * des forfaits dans Gestion > FinOps > Budgets > Forfaits de temps.
 */
class TimeCredit extends RecordBase
{
    use PluginManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Sous-page de l'onglet Budgets (la barre d'onglets est limitée à 7 écrans). */
    public const PAGE = 'timecredit';

    public static function getTypeName($nb = 0)
    {
        return _n('Time credit', 'Time credits', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-hourglass';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(self::PAGE, [], (bool) $full);
    }

    /**
     * @return array<string, string>
     */
    public static function units(): array
    {
        return [
            TimeCreditMath::UNIT_HOUR => __('Hours', 'finops'),
            TimeCreditMath::UNIT_DAY  => __('Days', 'finops'),
        ];
    }

    /**
     * Unité après une quantité (« 12.50 heures »).
     *
     * @return array<string, string>
     */
    public static function unitSuffixes(): array
    {
        return [
            TimeCreditMath::UNIT_HOUR => __('hours', 'finops'),
            TimeCreditMath::UNIT_DAY  => __('days', 'finops'),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function roundings(): array
    {
        $roundings = [0 => __('Exact duration of each task', 'finops')];
        foreach (array_slice(TimeCreditMath::ROUNDINGS, 1) as $minutes) {
            $roundings[$minutes] = sprintf(__('Each task rounded up to %d minutes', 'finops'), $minutes);
        }

        return $roundings;
    }

    /**
     * Statuts : libellé et couleur du badge (_badge.html.twig).
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function statuses(): array
    {
        return [
            TimeCreditMath::STATUS_OVERRUN   => ['label' => __('Overrun', 'finops'), 'kind' => 'danger'],
            TimeCreditMath::STATUS_EXHAUSTED => ['label' => __('Used up', 'finops'), 'kind' => 'danger'],
            TimeCreditMath::STATUS_WARNING   => [
                'label' => __('Warning threshold reached', 'finops'),
                'kind'  => 'warning',
            ],
            TimeCreditMath::STATUS_OK        => ['label' => __('Within the credit', 'finops'), 'kind' => 'ok'],
            TimeCreditMath::STATUS_UNUSED    => ['label' => __('Nothing consumed yet', 'finops'), 'kind' => 'neutral'],
        ];
    }

    /**
     * @return array<string, array{label: string, kind: string}>
     */
    public static function periodStates(): array
    {
        return [
            TimeCreditMath::PERIOD_UPCOMING => ['label' => __('Upcoming', 'finops'), 'kind' => 'info'],
            TimeCreditMath::PERIOD_CURRENT  => ['label' => __('In progress', 'finops'), 'kind' => 'ok'],
            TimeCreditMath::PERIOD_ENDED    => ['label' => __('Ended', 'finops'), 'kind' => 'neutral'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function levels(): array
    {
        return [
            TimeCreditMath::LEVEL_WARNING   => __('Warning threshold reached', 'finops'),
            TimeCreditMath::LEVEL_EXHAUSTED => __('Time credit used up', 'finops'),
        ];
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
     * Valeurs nettoyées et bornées ; les champs absents gardent leur valeur à la modification.
     * L'entité et la récursivité suivent celles du contrat.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = isset($input['id']) ? ['id' => (int) $input['id']] : [];
        if ($creation || isset($input['contracts_id'])) {
            $contract = new Contract();
            if (!$contract->getFromDB((int) ($input['contracts_id'] ?? 0))) {
                return $this->refuse(__('Choose the contract of the time credit.', 'finops'));
            }
            $clean['contracts_id'] = $contract->getID();
            $clean['entities_id'] = (int) $contract->fields['entities_id'];
            $clean['is_recursive'] = (int) $contract->fields['is_recursive'];
            if (trim((string) ($input['name'] ?? '')) === '' && $creation) {
                $input['name'] = (string) $contract->fields['name'];
            }
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse(__('Give the time credit a name.', 'finops'));
            }
        }
        $dates = $this->dates($input, $creation);
        if ($dates === false) {
            return false;
        }
        $clean += $dates;
        if ($creation || isset($input['unit'])) {
            $unit = (string) ($input['unit'] ?? '');
            $clean['unit'] = in_array($unit, TimeCreditMath::UNITS, true) ? $unit : TimeCreditMath::UNIT_HOUR;
        }
        if ($creation || isset($input['quantity'])) {
            $quantity = TimeCreditMath::quantity($input['quantity'] ?? '');
            if ($quantity === null) {
                return $this->refuse(__('Give the number of hours or days bought, above zero.', 'finops'));
            }
            $clean['quantity'] = $quantity;
        }
        if ($creation || isset($input['hours_per_day'])) {
            $clean['hours_per_day'] = TimeCreditMath::hoursPerDay($input['hours_per_day'] ?? 8);
        }
        if ($creation || isset($input['rounding'])) {
            $clean['rounding'] = TimeCreditMath::rounding($input['rounding'] ?? 0);
        }
        if ($creation || isset($input['hourly_rate'])) {
            $rate = str_replace([' ', ','], ['', '.'], (string) ($input['hourly_rate'] ?? ''));
            $clean['hourly_rate'] = is_numeric($rate)
                ? max(0.0, min(CsvCostParser::MAX_AMOUNT, round((float) $rate, 4)))
                : 0.0;
        }
        if ($creation || isset($input['currency'])) {
            $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
            $clean['currency'] = preg_match('/^[A-Z]{3}$/', $currency) === 1
                ? $currency
                : (string) Config::load()['default_currency'];
        }
        foreach (['warning_threshold' => 80, 'critical_threshold' => 100] as $field => $default) {
            if ($creation || isset($input[$field])) {
                $clean[$field] = BudgetMath::threshold($input[$field] ?? null, $default);
            }
        }
        // Cases à cocher : le formulaire envoie toujours 0 ou 1 (champ caché).
        foreach (['carry_over' => 0, 'notify' => 1, 'is_active' => 1] as $field => $default) {
            if (array_key_exists($field, $input)) {
                $clean[$field] = empty($input[$field]) ? 0 : 1;
            } elseif ($creation) {
                $clean[$field] = $default;
            }
        }
        if ($creation || isset($input['users_id'])) {
            $clean['users_id'] = max(0, (int) ($input['users_id'] ?? 0));
        }
        if ($creation || isset($input['comment'])) {
            $clean['comment'] = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 2000);
        }

        return $clean;
    }

    /**
     * Dates de la période : début et fin valides, fin le jour du début ou après.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>|false
     */
    private function dates(array $input, bool $creation): array|false
    {
        if (!$creation && !isset($input['begin_date']) && !isset($input['end_date'])) {
            return [];
        }
        $begin = TimeCreditMath::date($input['begin_date'] ?? ($this->fields['begin_date'] ?? ''));
        $end = TimeCreditMath::date($input['end_date'] ?? ($this->fields['end_date'] ?? ''));
        if ($begin === null || $end === null || $end < $begin) {
            return $this->refuse(
                __('Give the first and last day of the period, the last day after the first.', 'finops')
            );
        }

        return ['begin_date' => $begin, 'end_date' => $end];
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    public function cleanDBonPurge()
    {
        global $DB;

        foreach ([TimeCreditTables::ALERTS, TimeCreditTables::RATES] as $table) {
            $DB->delete($table, ['plugin_finops_timecredits_id' => $this->getID()]);
        }
    }

    /**
     * Forfaits des entités de la session, évalués, les plus urgents d'abord. $status filtre sur un
     * statut, ou 'alert' (seuil atteint, épuisé ou en dépassement) ; $contractId sur un contrat.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(string $status = '', int $contractId = 0, ?string $today = null): array
    {
        global $DB;

        $where = TimeCreditMonitor::sessionWhere();
        if ($contractId > 0) {
            $where['contracts_id'] = $contractId;
        }
        $rows = [];
        $iterator = $DB->request(['FROM' => self::getTable(), 'WHERE' => $where, 'ORDER' => ['begin_date DESC', 'id']]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row, $today);
        }
        $rank = array_flip(TimeCreditMath::STATUSES);
        $period = array_flip([
            TimeCreditMath::PERIOD_CURRENT, TimeCreditMath::PERIOD_UPCOMING, TimeCreditMath::PERIOD_ENDED,
        ]);
        usort($rows, static fn (array $a, array $b): int => [
            $a['is_active'] ? 0 : 1, $period[$a['period_state']], $rank[$a['status']], $a['name'],
        ] <=> [
            $b['is_active'] ? 0 : 1, $period[$b['period_state']], $rank[$b['status']], $b['name'],
        ]);
        if ($status === 'alert') {
            return array_values(array_filter($rows, static fn (array $r): bool => in_array(
                $r['status'],
                [TimeCreditMath::STATUS_WARNING, TimeCreditMath::STATUS_EXHAUSTED, TimeCreditMath::STATUS_OVERRUN],
                true
            )));
        }
        if ($status !== '') {
            return array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === $status));
        }

        return $rows;
    }

    /**
     * Forfaits actifs des contrats liés à un ticket (entités de la session), avec le temps décompté
     * sur ce ticket et ses tâches.
     *
     * @return list<array<string, mixed>>
     */
    public static function forTicket(int $ticketId, ?string $today = null): array
    {
        global $DB;

        $contracts = [];
        $links = $DB->request(['FROM' => Ticket_Contract::getTable(), 'WHERE' => ['tickets_id' => $ticketId]]);
        foreach ($links as $link) {
            $contracts[] = (int) $link['contracts_id'];
        }
        if ($contracts === []) {
            return [];
        }
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['contracts_id' => $contracts, 'is_active' => 1] + TimeCreditMonitor::sessionWhere(),
            'ORDER' => ['begin_date DESC', 'id'],
        ]);
        foreach ($iterator as $row) {
            $tasks = TimeCreditMonitor::tasks($row, $ticketId);
            $item = self::present($row, $today);
            $state = $item['period_state'];
            // Périodes passées sans tâche de ce ticket : sans intérêt sur la fiche du ticket.
            if ($tasks === [] && $state === TimeCreditMath::PERIOD_ENDED) {
                continue;
            }
            $seconds = array_sum(array_column($tasks, 'counted'));
            $item['ticket_consumed'] = TimeCreditMath::fromHours(
                $seconds / 3600,
                (string) $row['unit'],
                (float) $row['hours_per_day']
            );
            $item['ticket_tasks'] = self::presentTasks($tasks);
            $rows[] = $item;
        }

        return $rows;
    }

    /**
     * Nombre de forfaits actifs des contrats liés à un ticket (onglet affiché seulement s'il y en a).
     */
    public static function countForTicket(int $ticketId): int
    {
        global $DB;

        $row = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => self::getTable(),
            'INNER JOIN' => [
                Ticket_Contract::getTable() => ['ON' => [
                    Ticket_Contract::getTable() => 'contracts_id',
                    self::getTable()            => 'contracts_id',
                ]],
            ],
            'WHERE'      => [
                Ticket_Contract::getTable() . '.tickets_id' => $ticketId,
                self::getTable() . '.is_active'             => 1,
            ]
                + TimeCreditMonitor::sessionWhere(),
        ])->current();

        return (int) ($row['cpt'] ?? 0);
    }

    /**
     * Tâches présentées pour les gabarits (durées en heures, technicien, nom et lien du ticket s'il est
     * lisible, sinon son seul numéro, comme LinkedItem).
     *
     * @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    public static function presentTasks(array $tasks): array
    {
        $readable = SupportAccess::readable(
            Ticket::class,
            array_map(static fn (array $task): int => (int) $task['tickets_id'], $tasks)
        );
        $rows = [];
        foreach ($tasks as $task) {
            $ticketId = (int) $task['tickets_id'];
            $shown = isset($readable[$ticketId]);
            $rows[] = [
                'id'         => (int) $task['id'],
                'tickets_id' => $ticketId,
                'ticket'     => $shown ? (string) $task['ticket'] : '#' . $ticketId,
                'ticket_url' => $shown ? Ticket::getFormURLWithID($ticketId) : '',
                'date'       => (string) $task['date'],
                'technician' => (int) $task['users_id_tech'] > 0
                    ? (string) getUserName((int) $task['users_id_tech'])
                    : '',
                'category'   => (int) $task['taskcategories_id'] > 0
                    ? Dropdown::getDropdownName('glpi_taskcategories', (int) $task['taskcategories_id'])
                    : '',
                'hours'      => round((int) $task['seconds'] / 3600, 2),
                'counted'    => round((int) $task['counted'] / 3600, 2),
                'excluded'   => (bool) $task['excluded'],
                'reason'     => (string) $task['reason'],
            ];
        }

        return $rows;
    }

    /**
     * Un forfait présenté pour les gabarits, évalué le jour $today.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row, ?string $today = null): array
    {
        $manager = null;
        if ((int) $row['users_id'] > 0) {
            $user = new User();
            if ($user->getFromDB((int) $row['users_id'])) {
                $manager = [
                    'name' => $user->getFriendlyName(),
                    'url'  => ReAuthentication::canReadUser($user, (int) $user->getID())
                        ? $user->getLinkURL() : '',
                ];
            }
        }
        $contract = null;
        $item = new Contract();
        if ($item->getFromDB((int) $row['contracts_id'])) {
            $contract = LinkedItem::present($item);
        }

        return [
            'id'                 => (int) $row['id'],
            'entities_id'        => (int) $row['entities_id'],
            'entity'             => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'has_children'       => self::hasChildren((int) $row['entities_id']),
            'contracts_id'       => (int) $row['contracts_id'],
            'contract'           => $contract,
            'name'               => (string) $row['name'],
            'begin_date'         => (string) $row['begin_date'],
            'end_date'           => (string) $row['end_date'],
            'unit'               => (string) $row['unit'],
            'unit_suffix'        => self::unitSuffixes()[(string) $row['unit']] ?? '',
            'quantity'           => (float) $row['quantity'],
            'hours_per_day'      => (float) $row['hours_per_day'],
            'rounding'           => (int) $row['rounding'],
            'carry_over'         => (int) $row['carry_over'] === 1,
            'hourly_rate'        => (float) $row['hourly_rate'],
            'currency'           => (string) $row['currency'],
            'warning_threshold'  => (int) $row['warning_threshold'],
            'critical_threshold' => (int) $row['critical_threshold'],
            'notify'             => (int) $row['notify'] === 1,
            'users_id'           => (int) $row['users_id'],
            'manager'            => $manager,
            'is_active'          => (int) $row['is_active'] === 1,
            'comment'            => (string) ($row['comment'] ?? ''),
            'last_check'         => (string) ($row['last_check'] ?? ''),
            'url'                => Menu::url(self::PAGE, ['id' => (int) $row['id']]),
        ] + TimeCreditMonitor::evaluate($row, $today);
    }

    /**
     * L'entité a-t-elle des entités filles ? L'écran dit alors que le forfait ne vaut pas pour elles.
     */
    private static function hasChildren(int $entity): bool
    {
        return countElementsInTable('glpi_entities', ['entities_id' => $entity]) > 0;
    }

    /**
     * Onglet « Forfaits de temps » d'un contrat (toujours, pour en créer un) et d'un ticket (s'il
     * est lié à un contrat qui a un forfait actif).
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item->isNewItem() || !Menu::canView()) {
            return '';
        }
        if ($item instanceof Contract) {
            $count = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(
                    self::getTable(),
                    ['contracts_id' => $item->getID()] + TimeCreditMonitor::sessionWhere()
                )
                : 0;

            $name = self::getTypeName(Session::getPluralNumber());

            return self::createTabEntry($name, $count, static::class, self::getIcon());
        }
        if ($item instanceof Ticket) {
            $count = self::countForTicket($item->getID());

            return $count > 0
                ? self::createTabEntry(self::getTypeName($count), $count, static::class, self::getIcon())
                : '';
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droit du
        // plugin et droit de lire le contrat ou le ticket vérifiés ici.
        $supported = $item instanceof Contract || $item instanceof Ticket;
        if (!Menu::canView() || !$supported || !$item->can($item->getID(), READ)) {
            return false;
        }
        $common = [
            'statuses'      => self::statuses(),
            'period_states' => self::periodStates(),
            'page_url'      => Menu::url(self::PAGE),
            'can_manage'    => self::canCreate(),
        ];
        if ($item instanceof Contract) {
            TemplateRenderer::getInstance()->display('@finops/timecredit_contract_tab.html.twig', $common + [
                'rows'       => self::listing('', $item->getID()),
                'contract'   => ['id' => $item->getID(), 'name' => $item->getName()],
                'has_children' => self::hasChildren((int) $item->fields['entities_id']),
                'can_create' => self::canCreate() && Session::haveAccessToEntity((int) $item->fields['entities_id']),
                'defaults'   => self::defaults(),
                'units'      => self::units(),
                'roundings'  => self::roundings(),
            ]);

            return true;
        }
        TemplateRenderer::getInstance()->display('@finops/timecredit_ticket_tab.html.twig', $common + [
            'rows'       => self::forTicket($item->getID()),
            'tickets_id' => $item->getID(),
        ]);

        return true;
    }

    /**
     * Relevé CSV d'un forfait (toute la période ou un mois) : une ligne par tâche, puis le total.
     * Réglages communs des exports du plugin (point-virgule, virgule décimale, UTF-8 avec BOM) ;
     * cellules neutralisées contre l'injection de formules (AccountingCsv).
     *
     * @param array<string, mixed>       $credit Forfait présenté (present()).
     * @param list<array<string, mixed>> $tasks  Tâches présentées (presentTasks()).
     */
    public static function csv(array $credit, array $tasks): string
    {
        $rows = [];
        foreach ($tasks as $task) {
            $rows[] = [
                (int) $task['tickets_id'], (string) $task['ticket'], (string) $task['date'],
                (string) $task['technician'], (string) $task['category'], (float) $task['hours'],
                (float) $task['counted'], $task['excluded'] ? (string) $task['reason'] : '',
            ];
        }
        $rows[] = [
            '', (string) $credit['name'], '', '', __('Total', 'finops'),
            (float) array_sum(array_column($tasks, 'hours')), (float) array_sum(array_column($tasks, 'counted')), '',
        ];

        return AccountingCsv::build([
            __('Ticket ID', 'finops'), _n('Ticket', 'Tickets', 1), __('Date'), __('Technician'),
            __('Task category', 'finops'), __('Duration (hours)', 'finops'), __('Counted (hours)', 'finops'),
            __('Not counted because', 'finops'),
        ], $rows, AccountingCsv::DEFAULTS);
    }

    /**
     * Valeurs proposées pour un nouveau forfait.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'begin_date' => date('Y-m-01'),
            'end_date'   => date('Y-12-31'),
            'currency'   => (string) Config::load()['default_currency'],
        ];
    }

    /**
     * Tâche automatique « timecreditalerts » (Configuration > Actions automatiques).
     *
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === TimeCreditMonitor::CRON_NAME
            ? ['description' => __(
                'Compares each time credit with the duration of the tasks and sends the alerts',
                'finops'
            )]
            : [];
    }

    public static function cronTimecreditalerts(CronTask $task): int
    {
        $result = TimeCreditMonitor::check();
        $task->addVolume($result['alerts']);
        if ($result['checked'] === 0) {
            return 0;
        }
        $task->log(sprintf(
            __('%1$d time credits checked, %2$d new alerts', 'finops'),
            $result['checked'],
            $result['alerts']
        ));

        return 1;
    }
}
