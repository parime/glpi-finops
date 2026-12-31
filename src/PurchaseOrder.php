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
use CommonDBTM;
use CommonGLPI;
use DbUtils;
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Log;
use Session;
use Supplier;

/**
 * Commande imputée à un budget de GLPI ou de FinOps (issue #140), Gestion > FinOps > Budgets > Commandes. À ne
 * pas confondre avec les engagements des fournisseurs de cloud (réservations, plans d'économies, issue #20).
 *
 * Désactivée par défaut : tant que le réglage n'est pas activé, aucune commande n'est visible ni comptée. Le droit
 * UPDATE du plugin crée et modifie, PURGE supprime. Le contenu (lignes, budget, fournisseur) ne change qu'au
 * brouillon ; l'étape ne change que par apply(), jamais par le formulaire ni par l'API.
 */
class PurchaseOrder extends RecordBase
{
    use PluginManagedRights {
        canCreate as private hasCreateRight;
        canUpdate as private hasUpdateRight;
        canPurge as private hasPurgeRight;
    }

    public const RIGHTNAME = Menu::RIGHTNAME;

    public function __construct()
    {
        parent::__construct();
        // Propriété typée sous GLPI 12 seulement : donnée ici plutôt que redéclarée.
        $this->dohistory = true;
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Purchase order', 'Purchase orders', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-shopping-cart';
    }

    public static function enabled(): bool
    {
        return Config::load()['purchase_orders'] === '1';
    }

    public static function canView(): bool
    {
        return Menu::canView() && self::enabled();
    }

    public static function canCreate(): bool
    {
        return self::hasCreateRight() && self::enabled();
    }

    public static function canUpdate(): bool
    {
        return self::hasUpdateRight() && self::enabled();
    }

    public static function canPurge(): bool
    {
        return self::hasPurgeRight() && self::enabled();
    }

    /** Une commande engagée ou soldée ne se supprime pas : elle s'annule, ou reste au budget. */
    public function canPurgeItem(): bool
    {
        return parent::canPurgeItem()
            && in_array($this->fields['state'] ?? '', [PurchaseMath::DRAFT, PurchaseMath::CANCELLED], true);
    }

    /**
     * Statuts montrés : libellé et couleur du badge (_badge.html.twig).
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function statuses(): array
    {
        return [
            PurchaseMath::DRAFT     => ['label' => __('Draft', 'finops'), 'kind' => 'neutral'],
            PurchaseMath::APPROVED  => ['label' => __('Approved', 'finops'), 'kind' => 'info'],
            PurchaseMath::SENT      => ['label' => __('Sent to the supplier', 'finops'), 'kind' => 'info'],
            PurchaseMath::PARTIAL   => ['label' => __('Partly received', 'finops'), 'kind' => 'warning'],
            PurchaseMath::RECEIVED  => ['label' => __('Received', 'finops'), 'kind' => 'ok'],
            PurchaseMath::CLOSED    => ['label' => __('Settled', 'finops'), 'kind' => 'ok'],
            PurchaseMath::CANCELLED => ['label' => __('Cancelled', 'finops'), 'kind' => 'neutral'],
        ];
    }

    /**
     * Rapprochement des factures : libellé et couleur du badge.
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function billings(): array
    {
        return [
            PurchaseMath::BILL_NONE    => ['label' => __('Not invoiced', 'finops'), 'kind' => 'neutral'],
            PurchaseMath::BILL_PARTIAL => ['label' => __('Partly invoiced', 'finops'), 'kind' => 'info'],
            PurchaseMath::BILL_MATCH   => ['label' => __('Invoiced as ordered', 'finops'), 'kind' => 'ok'],
            PurchaseMath::BILL_OVER    => ['label' => __('Invoiced above the order', 'finops'), 'kind' => 'danger'],
        ];
    }

    public function rawSearchOptions()
    {
        return [
            ['id' => 'common', 'name' => self::getTypeName(2)],
            ['id' => '1', 'table' => self::getTable(), 'field' => 'name', 'name' => __('Name'),
                'datatype' => 'itemlink', 'massiveaction' => false],
            ['id' => '2', 'table' => self::getTable(), 'field' => 'number', 'massiveaction' => false,
                'name' => __('Order number'), 'datatype' => 'string'],
            ['id' => '3', 'table' => self::getTable(), 'field' => 'order_date', 'massiveaction' => false,
                'name' => __('Order date'), 'datatype' => 'date'],
            ['id' => '4', 'table' => self::getTable(), 'field' => 'expected_date', 'massiveaction' => false,
                'name' => __('Expected delivery', 'finops'), 'datatype' => 'date'],
            ['id' => '5', 'table' => 'glpi_suppliers', 'field' => 'name', 'massiveaction' => false,
                'name' => Supplier::getTypeName(1), 'datatype' => 'dropdown'],
            ['id' => '6', 'table' => 'glpi_budgets', 'field' => 'name', 'massiveaction' => false,
                'name' => __('GLPI budget', 'finops'), 'datatype' => 'dropdown'],
            ['id' => '7', 'table' => CostBudget::getTable(), 'field' => 'name', 'massiveaction' => false,
                'name' => __('FinOps budget', 'finops'), 'datatype' => 'dropdown'],
            ['id' => '8', 'table' => self::getTable(), 'field' => 'currency', 'massiveaction' => false,
                'name' => __('Currency', 'finops'), 'datatype' => 'string'],
            ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename', 'massiveaction' => false,
                'name' => __('Entity'), 'datatype' => 'dropdown'],
        ];
    }

    public function prepareInputForAdd($input)
    {
        return $this->validated($input, true);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validated($input, false);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validated(array $input, bool $creation): array|false
    {
        try {
            return $this->validate($input, $creation);
        } catch (PurchaseException $e) {
            Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);

            return false;
        }
    }

    /**
     * Champs connus seulement, selon l'étape : tout au brouillon, les repères tant que la commande est ouverte,
     * le commentaire ensuite. L'étape, la demande d'achat et l'entité ne se changent pas ici.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validate(array $input, bool $creation): array
    {
        $state = $creation ? PurchaseMath::DRAFT : (string) $this->fields['state'];
        $given = static fn (string $key): bool => $creation || array_key_exists($key, $input);
        $text = static fn (string $key, int $max = 255): string => is_scalar($input[$key] ?? '')
            ? CsvCostParser::clean((string) ($input[$key] ?? ''), $max) : '';
        $clean = $creation
            ? ['entities_id' => (int) ($input['entities_id'] ?? 0), 'state' => $state]
            : ['id' => (int) $this->fields['id']];
        if ($given('comment')) {
            $clean['comment'] = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 5000);
        }
        if ($state === PurchaseMath::CLOSED || $state === PurchaseMath::CANCELLED) {
            return $clean;
        }
        if ($given('name')) {
            $clean['name'] = $text('name');
            if ($clean['name'] === '') {
                throw new PurchaseException(__('Say what is ordered: the name of the order is empty.', 'finops'));
            }
        }
        if ($given('number')) {
            $clean['number'] = $text('number', 100);
        }
        if ($given('expected_date')) {
            $clean['expected_date'] = self::date($input['expected_date'] ?? '');
        }
        if ($state !== PurchaseMath::DRAFT) {
            return $clean;
        }

        return $clean + $this->validateDraft($input, $creation, $given);
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): bool $given
     * @return array<string, mixed>
     */
    private function validateDraft(array $input, bool $creation, callable $given): array
    {
        $clean = [];
        $entity = (int) ($creation ? $input['entities_id'] ?? 0 : $this->fields['entities_id']);
        if ($given('order_date')) {
            $clean['order_date'] = self::date($input['order_date'] ?? '');
        }
        if ($given('users_id')) {
            $clean['users_id'] = max(0, (int) ($input['users_id'] ?? 0));
        }
        if ($given('is_imported')) {
            $clean['is_imported'] = empty($input['is_imported']) ? 0 : 1;
        }
        if ($given('suppliers_id')) {
            $supplier = (int) ($input['suppliers_id'] ?? 0);
            // Le fournisseur déjà choisi se garde, même devenu illisible pour la personne qui modifie.
            if ($supplier > 0 && $supplier !== (int) ($this->fields['suppliers_id'] ?? 0)) {
                self::requireFor(new Supplier(), $supplier, $entity);
            }
            $clean['suppliers_id'] = max(0, $supplier);
        }
        if ($given('target')) {
            $clean += $this->target(is_string($input['target'] ?? null) ? $input['target'] : '', $entity);
        }
        if ($given('currency')) {
            $clean['currency'] = RecommendationMath::currency($input['currency'] ?? '') ?: ($creation
                ? Config::nativeCurrency()
                : (string) $this->fields['currency']);
            // Une demande validée porte sur un montant : sa devise ne change plus.
            if ((int) ($this->fields['tickets_id'] ?? 0) > 0) {
                $clean['currency'] = (string) $this->fields['currency'];
            }
        }

        return $clean;
    }

    /**
     * Budget choisi, « core_12 » (GLPI) ou « finops_5 » ; vide : aucun.
     *
     * @return array{budgets_id: int, plugin_finops_costbudgets_id: int}
     */
    private function target(string $key, int $entity): array
    {
        $none = ['budgets_id' => 0, 'plugin_finops_costbudgets_id' => 0];
        if ($key === '' || $key === '0') {
            return $none;
        }
        $id = (int) preg_replace('/^\D+/', '', $key);
        $core = str_starts_with($key, PurchaseBudget::KEY_CORE);
        $field = $core ? 'budgets_id' : 'plugin_finops_costbudgets_id';
        if ($id !== (int) ($this->fields[$field] ?? 0)) {
            self::requireFor($core ? new Budget() : new CostBudget(), $id, $entity);
        }

        return [$field => $id] + $none;
    }

    /** L'élément doit être lisible et valoir pour l'entité de la commande. */
    private static function requireFor(CommonDBTM $item, int $id, int $entity): void
    {
        if ($id <= 0 || !$item->can($id, READ) || !PurchaseBudget::covers($item->fields, $entity)) {
            throw new PurchaseException(sprintf(
                __('%s: choose one that you can read and that applies to the entity of the order.', 'finops'),
                $item::getTypeName(1)
            ));
        }
    }

    /** Date AAAA-MM-JJ, ou la chaîne « NULL » que GLPI enregistre comme une date vide. */
    private static function date(mixed $value): string
    {
        return (is_string($value) ? CsvCostParser::parseDate($value) : null) ?? 'NULL';
    }

    public function cleanDBonPurge()
    {
        global $DB;

        foreach (
            [PurchaseTables::ITEMS, PurchaseTables::INVOICES, PurchaseTables::RECEIPTS, PurchaseTables::LINES] as $table
        ) {
            $DB->delete($table, ['plugin_finops_purchaseorders_id' => $this->getID()]);
        }
    }

    /** Budget de GLPI ou de FinOps supprimé : ses commandes et ses estimations restent, sans budget. */
    public static function forgetBudget(CommonDBTM $budget): void
    {
        global $DB;

        $field = $budget instanceof CostBudget ? 'plugin_finops_costbudgets_id' : 'budgets_id';
        $DB->update(PurchaseTables::ORDERS, [$field => 0], [$field => (int) $budget->getID()]);
        EstimateStore::forgetBudget($budget);
    }

    /**
     * Change d'étape. L'appelant a vérifié le droit UPDATE sur la commande.
     *
     * @throws PurchaseException
     */
    public function apply(string $action, ?string $today = null): void
    {
        $this->exclusively(function () use ($action, $today): void {
            $this->move($action, $today ?? date('Y-m-d'));
        });
    }

    private function move(string $action, string $today): void
    {
        global $DB;

        $rule = PurchaseMath::ACTIONS[$action] ?? null;
        $summary = PurchaseReport::summary($this->fields);
        if ($rule === null || !in_array($action, PurchaseMath::actions($summary['state'], $summary['touched']), true)) {
            throw new PurchaseException(__('This action is no longer possible: the order has changed.', 'finops'));
        }
        $values = ['state' => $rule['to']];
        if ($action === 'approve') {
            if ($summary['lines'] === 0) {
                throw new PurchaseException(__('Add at least one line before approving the order.', 'finops'));
            }
            PurchaseRequest::requireApproval($this->fields, $summary['amount']);
            if (empty($this->fields['order_date'])) {
                $values['order_date'] = $today;
            }
        }
        $DB->update(PurchaseTables::ORDERS, $values + [
            'date_mod' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $this->getID()]);
        $this->getFromDB($this->getID());
        $this->note(sprintf(__('New status: %s', 'finops'), self::statuses()[$rule['to']]['label']));
    }

    /** Ligne dans l'historique de GLPI de la commande. */
    public function note(string $message): void
    {
        Log::history($this->getID(), self::class, [0, '', $message], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
    }

    /**
     * Exécute une écriture seule sur cette commande : deux personnes, ou un double clic, ne reçoivent pas deux
     * fois la même quantité. La commande est relue avant l'opération.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws PurchaseException
     */
    public function exclusively(callable $operation): mixed
    {
        global $DB;

        $lock = 'finops_order_' . $this->getID();
        if (!$DB->getLock($lock)) {
            throw new PurchaseException(__('Someone else is changing this order: try again in a moment.', 'finops'));
        }
        try {
            $this->getFromDB($this->getID());

            return $operation();
        } finally {
            $DB->releaseLock($lock);
        }
    }

    /** @throws PurchaseException */
    public function requireState(string ...$states): void
    {
        if (!in_array($this->fields['state'], $states, true)) {
            throw new PurchaseException(__('This action is no longer possible: the order has changed.', 'finops'));
        }
    }

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        if (!$this->isNewItem()) {
            $this->addStandardTab(self::class, $tabs, $options);
            $this->addStandardTab(Document_Item::class, $tabs, $options);
            $this->addStandardTab(Log::class, $tabs, $options);
        }

        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        PurchasePage::order($this, (int) $ID, $options);

        return true;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canView() || !$item instanceof CommonDBTM || $item->isNewItem()) {
            return '';
        }
        if ($item instanceof Supplier) {
            $count = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(self::getTable(), ['suppliers_id' => $item->getID()]
                    + (new DbUtils())->getEntitiesRestrictCriteria(self::getTable()))
                : 0;

            return self::createTabEntry(self::getTypeName(2), $count, self::class, self::getIcon());
        }
        $states = [PurchaseMath::CLOSED, ...PurchaseMath::OPEN];
        if (!$item instanceof self || !in_array($item->fields['state'], $states, true)) {
            return '';
        }

        return [
            1 => self::createTabEntry(__('Receipts', 'finops'), 0, self::class, 'ti ti-package'),
            2 => self::createTabEntry(__('Invoices', 'finops'), 0, self::class, 'ti ti-file-invoice'),
        ];
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droits vérifiés ici.
        if (!self::canView() || !$item instanceof CommonDBTM || !$item->can($item->getID(), READ)) {
            return false;
        }
        if ($item instanceof Supplier) {
            TemplateRenderer::getInstance()->display('@finops/purchase_supplier_tab.html.twig', [
                'rows'     => PurchaseReport::rows(['supplier' => $item->getID()]),
                'statuses' => self::statuses(),
                'billings' => self::billings(),
                'page_url' => Menu::url(Menu::TAB_PURCHASES),
            ]);

            return true;
        }
        if (!$item instanceof self) {
            return false;
        }
        (int) $tabnum === 2 ? PurchasePage::invoices($item) : PurchasePage::receipts($item);

        return true;
    }
}
