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

use Budget;
use CommonGLPI;
use CronTask;
use DbUtils;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Compat\ReAuthentication;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\BudgetTables;
use Session;
use User;

/**
 * Budget FinOps (issue #9) : un montant par période (mois, trimestre, année) pour une portée (une
 * entité, un fournisseur, un compte, un centre de coût ou une étiquette), comparé aux coûts importés.
 * Donnée de gestion saisie par le métier dans Gestion > FinOps > Budgets (droit UPDATE du plugin pour
 * créer et modifier, PURGE pour supprimer) ; les seuils par défaut se règlent dans la configuration.
 *
 * Un budget peut être rattaché à un budget natif de GLPI (Gestion > Budgets) : le budget natif reste
 * l'enveloppe financière, le budget FinOps en suit la consommation cloud ; il reçoit un onglet FinOps.
 */
class CostBudget extends RecordBase
{
    use PluginManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;

    public const SCOPE_ENTITY = 'entity';
    public const SCOPE_PROVIDER = 'provider';
    public const SCOPE_ACCOUNT = 'account';
    public const SCOPE_COST_CENTER = 'cost_center';
    public const SCOPE_TAG = 'tag';
    public const SCOPES = [
        self::SCOPE_ENTITY, self::SCOPE_PROVIDER, self::SCOPE_ACCOUNT, self::SCOPE_COST_CENTER, self::SCOPE_TAG,
    ];

    public const MAX_AMOUNT = CsvCostParser::MAX_AMOUNT;

    /** Statuts du filtre « en risque ». */
    public const AT_RISK = [BudgetMath::STATUS_COMMITTED, BudgetMath::STATUS_WARNING, BudgetMath::STATUS_AT_RISK];

    public static function getTypeName($nb = 0)
    {
        return _n('Budget', 'Budgets', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-wallet';
    }

    /**
     * Les liens de GLPI vers cet objet ouvrent la page Budgets du plugin, sur le budget demandé.
     *
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_BUDGETS, [], (bool) $full);
    }

    /**
     * @return array<string, string>
     */
    public static function scopes(): array
    {
        return [
            self::SCOPE_ENTITY      => __('Whole entity', 'finops'),
            self::SCOPE_PROVIDER    => __('Provider', 'finops'),
            self::SCOPE_ACCOUNT     => __('Account', 'finops'),
            self::SCOPE_COST_CENTER => __('Cost center', 'finops'),
            self::SCOPE_TAG         => __('Tag (key=value)', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function periods(): array
    {
        return [
            BudgetMath::PERIOD_MONTH   => __('Monthly', 'finops'),
            BudgetMath::PERIOD_QUARTER => __('Quarterly', 'finops'),
            BudgetMath::PERIOD_YEAR    => __('Yearly', 'finops'),
        ];
    }

    /**
     * Statuts : libellé et couleur du badge (_badge.html.twig).
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function statuses(): array
    {
        return [
            BudgetMath::STATUS_EXCEEDED => ['label' => __('Exceeded', 'finops'), 'kind' => 'danger'],
            BudgetMath::STATUS_COMMITTED => [
                'label' => __('Exceeded by the purchase orders', 'finops'),
                'kind'  => 'danger',
            ],
            BudgetMath::STATUS_WARNING  => ['label' => __('Warning threshold reached', 'finops'), 'kind' => 'warning'],
            BudgetMath::STATUS_AT_RISK  => [
                'label' => __('At risk: projection above budget', 'finops'),
                'kind'  => 'warning',
            ],
            BudgetMath::STATUS_OK       => ['label' => __('Within budget', 'finops'), 'kind' => 'ok'],
            BudgetMath::STATUS_NO_DATA  => ['label' => __('No cost in this period', 'finops'), 'kind' => 'neutral'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function levels(): array
    {
        return [
            BudgetMath::LEVEL_WARNING    => __('Warning threshold reached', 'finops'),
            BudgetMath::LEVEL_EXCEEDED   => __('Budget exceeded', 'finops'),
            BudgetMath::LEVEL_PROJECTION => __('Projection above budget', 'finops'),
            BudgetMath::LEVEL_COMMITTED  => __('Exceeded by the purchase orders', 'finops'),
        ];
    }

    public function prepareInputForAdd($input)
    {
        $clean = $this->validate($input, true);

        return $clean === false ? false : $clean;
    }

    public function prepareInputForUpdate($input)
    {
        $clean = $this->validate($input, false);

        return $clean === false ? false : $clean;
    }

    /**
     * Valeurs nettoyées et bornées ; les champs absents gardent leur valeur à la modification.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $config = Config::load();
        $clean = [];
        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }
        if ($creation || isset($input['entities_id'])) {
            $clean['entities_id'] = (int) ($input['entities_id'] ?? 0);
        }
        if ($creation || array_key_exists('is_recursive', $input)) {
            $clean['is_recursive'] = empty($input['is_recursive']) ? 0 : 1;
        }
        if ($creation || isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) ($input['name'] ?? ''));
            if ($clean['name'] === '') {
                return $this->refuse(__('Give the budget a name.', 'finops'));
            }
        }
        if ($creation || isset($input['scope_type'])) {
            $scope = (string) ($input['scope_type'] ?? '');
            $clean['scope_type'] = in_array($scope, self::SCOPES, true) ? $scope : self::SCOPE_ENTITY;
        }
        if ($creation || isset($input['scope_value']) || isset($clean['scope_type'])) {
            $scope = (string) ($clean['scope_type'] ?? $this->fields['scope_type'] ?? self::SCOPE_ENTITY);
            $value = CsvCostParser::clean((string) ($input['scope_value'] ?? $this->fields['scope_value'] ?? ''));
            if ($scope === self::SCOPE_ENTITY) {
                $value = '';
            } elseif ($value === '') {
                return $this->refuse(
                    __('Give the provider, account, cost center or tag the budget applies to.', 'finops')
                );
            } elseif ($scope === self::SCOPE_TAG && !str_contains(trim($value, '='), '=')) {
                return $this->refuse(__('A tag scope is written key=value.', 'finops'));
            }
            $clean['scope_value'] = $value;
        }
        if ($creation || isset($input['period'])) {
            $period = (string) ($input['period'] ?? '');
            $clean['period'] = in_array($period, BudgetMath::PERIODS, true) ? $period : BudgetMath::PERIOD_MONTH;
        }
        if ($creation || isset($input['amount'])) {
            $amount = str_replace([' ', ','], ['', '.'], (string) ($input['amount'] ?? ''));
            if (!is_numeric($amount) || (float) $amount <= 0 || (float) $amount > self::MAX_AMOUNT) {
                return $this->refuse(__('Give a budget amount above zero.', 'finops'));
            }
            $clean['amount'] = round((float) $amount, 4);
        }
        if ($creation || isset($input['currency'])) {
            $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
            $clean['currency'] = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : $config['default_currency'];
        }
        if ($creation || isset($input['warning_threshold'])) {
            $clean['warning_threshold'] = BudgetMath::threshold(
                $input['warning_threshold'] ?? null,
                (int) $config['budget_warning']
            );
        }
        if ($creation || isset($input['critical_threshold'])) {
            $clean['critical_threshold'] = BudgetMath::threshold(
                $input['critical_threshold'] ?? null,
                (int) $config['budget_critical']
            );
        }
        // Cases à cocher : le formulaire envoie toujours 0 ou 1 (champ caché) ; absentes, elles
        // valent 1 à la création.
        if (array_key_exists('alert_projection', $input)) {
            $clean['alert_projection'] = empty($input['alert_projection']) ? 0 : 1;
        } elseif ($creation) {
            $clean['alert_projection'] = 1;
        }
        if ($creation || isset($input['budgets_id'])) {
            $clean['budgets_id'] = max(0, (int) ($input['budgets_id'] ?? 0));
        }
        if ($creation || isset($input['users_id'])) {
            $clean['users_id'] = max(0, (int) ($input['users_id'] ?? 0));
        }
        if (array_key_exists('is_active', $input)) {
            $clean['is_active'] = empty($input['is_active']) ? 0 : 1;
        } elseif ($creation) {
            $clean['is_active'] = 1;
        }
        if ($creation || isset($input['comment'])) {
            $clean['comment'] = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 2000);
        }

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $DB->delete(BudgetTables::ALERTS, ['plugin_finops_costbudgets_id' => $this->getID()]);
        // Lien vers les tickets proposés ; les tickets eux-mêmes restent dans GLPI.
        $DB->delete(BudgetTables::TICKETS, ['plugin_finops_costbudgets_id' => $this->getID()]);
        PurchaseOrder::forgetBudget($this);
    }

    /**
     * Budgets des entités de la session (budgets récursifs des entités parentes compris), avec leur
     * consommation, leur projection et leur statut pour la période en cours. $status filtre sur un
     * statut (ou 'risk' : seuil atteint ou projection au-dessus du budget).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(string $status = '', ?string $today = null): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(self::getTable(), '', '', true),
            'ORDER' => ['name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row, $today);
        }
        usort($rows, static function (array $a, array $b): int {
            $rank = array_flip([
                BudgetMath::STATUS_EXCEEDED, BudgetMath::STATUS_COMMITTED, BudgetMath::STATUS_WARNING,
                BudgetMath::STATUS_AT_RISK, BudgetMath::STATUS_OK, BudgetMath::STATUS_NO_DATA,
            ]);

            return [$a['is_active'] ? 0 : 1, $rank[$a['status']], $a['name']]
                <=> [$b['is_active'] ? 0 : 1, $rank[$b['status']], $b['name']];
        });
        if ($status === 'risk') {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $r): bool => in_array($r['status'], self::AT_RISK, true)
            ));
        } elseif ($status !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === $status));
        }

        return $rows;
    }

    /**
     * Budgets rattachés à un budget natif de GLPI, dans les entités de la session.
     *
     * @return list<array<string, mixed>>
     */
    public static function forCoreBudget(int $budgetsId): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['budgets_id' => $budgetsId]
                + (new DbUtils())->getEntitiesRestrictCriteria(self::getTable(), '', '', true),
            'ORDER' => ['name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row);
        }

        return $rows;
    }

    /**
     * Un budget présenté pour les gabarits, évalué sur la période en cours.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row, ?string $today = null): array
    {
        $evaluation = BudgetMonitor::evaluate($row, $today);
        $owner = null;
        if ((int) $row['users_id'] > 0) {
            $user = new User();
            if ($user->getFromDB((int) $row['users_id'])) {
                $owner = [
                    'name' => $user->getFriendlyName(),
                    'url'  => ReAuthentication::canReadUser($user, (int) $user->getID())
                        ? $user->getLinkURL() : '',
                ];
            }
        }
        $core = null;
        if ((int) $row['budgets_id'] > 0) {
            $budget = new Budget();
            if ($budget->getFromDB((int) $row['budgets_id'])) {
                $core = LinkedItem::present($budget);
            }
        }

        return [
            'id'                 => (int) $row['id'],
            'entities_id'        => (int) $row['entities_id'],
            'entity'             => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'is_recursive'       => (int) $row['is_recursive'] === 1,
            'name'               => (string) $row['name'],
            'scope_type'         => (string) $row['scope_type'],
            'scope_value'        => (string) $row['scope_value'],
            'scope_label'        => self::scopes()[(string) $row['scope_type']] ?? (string) $row['scope_type'],
            'period'             => (string) $row['period'],
            'period_label'       => self::periods()[(string) $row['period']] ?? (string) $row['period'],
            'amount'             => (float) $row['amount'],
            'currency'           => (string) $row['currency'],
            'warning_threshold'  => (int) $row['warning_threshold'],
            'critical_threshold' => (int) $row['critical_threshold'],
            'alert_projection'   => (int) $row['alert_projection'] === 1,
            'budgets_id'         => (int) $row['budgets_id'],
            'core_budget'        => $core,
            'users_id'           => (int) $row['users_id'],
            'owner'              => $owner,
            'is_active'          => (int) $row['is_active'] === 1,
            'comment'            => (string) ($row['comment'] ?? ''),
            'last_status'        => (string) $row['last_status'],
            'last_check'         => (string) ($row['last_check'] ?? ''),
            'url'                => Menu::url(Menu::TAB_BUDGETS, ['id' => (int) $row['id']]),
            'open_tickets'       => BudgetTicket::openCount((int) $row['id']),
        ] + $evaluation;
    }

    /**
     * Onglet FinOps d'un budget natif de GLPI : les budgets FinOps qui lui sont rattachés.
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Budget || $item->isNewItem() || !Menu::canView()) {
            return '';
        }
        $count = $_SESSION['glpishow_count_on_tabs']
            ? countElementsInTable(self::getTable(), ['budgets_id' => $item->getID()]
                + (new DbUtils())->getEntitiesRestrictCriteria(self::getTable(), '', '', true))
            : 0;

        return self::createTabEntry(Menu::getTypeName(), $count, static::class, Menu::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droit du
        // plugin et droit de lire le budget natif vérifiés ici.
        if (!$item instanceof Budget || !Menu::canView() || !$item->can($item->getID(), READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@finops/budget_core_tab.html.twig', [
            'rows'        => self::forCoreBudget($item->getID()),
            'statuses'    => self::statuses(),
            'budgets_url' => Menu::url(Menu::TAB_BUDGETS),
            // Commandes imputées à ce budget (issue #140).
            'figures'     => PurchaseOrder::canView() ? PurchaseBudget::forCoreBudget($item) : null,
            'orders'      => PurchaseReport::rows(['target' => PurchaseBudget::KEY_CORE . $item->getID()]),
            'order_statuses' => PurchaseOrder::statuses(),
            'billings'    => PurchaseOrder::billings(),
        ]);

        return true;
    }

    /**
     * Tâche automatique « budgetalerts » (Configuration > Actions automatiques).
     *
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === BudgetMonitor::CRON_NAME
            ? ['description' => __('Compares each budget with the imported costs and sends the alerts', 'finops')]
            : [];
    }

    public static function cronBudgetalerts(CronTask $task): int
    {
        $result = BudgetMonitor::check();
        $task->addVolume($result['alerts']);
        if ($result['checked'] === 0) {
            return 0;
        }
        $task->log(sprintf(
            __('%1$d budgets checked, %2$d new alerts', 'finops'),
            $result['checked'],
            $result['alerts']
        ));

        return 1;
    }
}
