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

use NotificationTarget;

/**
 * Notification GLPI des alertes de budget (issue #9) : seuil d'alerte atteint, budget
 * dépassé par le réalisé ou par les commandes, projection au-dessus du budget, déclenchés par BudgetMonitor. Modèle et
 * destinataires réglables dans Configuration > Notifications ; cible propre « Responsable du
 * budget » en plus de celles du cœur.
 *
 * @extends NotificationTarget<CostBudget>
 */
class NotificationTargetCostBudget extends NotificationTarget
{
    /** Cible propre au plugin (hors de la plage du cœur) : le responsable du budget (champ users_id). */
    public const TARGET_OWNER = 9001;

    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        $events = [];
        foreach (BudgetMonitor::EVENTS as $event) {
            $events[$event] = BudgetMonitor::eventName($event);
        }

        return $events;
    }

    /**
     * @param string $event
     */
    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::TARGET_OWNER, __('Budget owner', 'finops'));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public function addSpecificTargets($data, $options)
    {
        if ((int) ($data['items_id'] ?? 0) === self::TARGET_OWNER) {
            $this->addUserByField('users_id', true);
        }
    }

    /**
     * @param string               $event
     * @param array<string, mixed> $options
     */
    public function addDataForTemplate($event, $options = [])
    {
        $fields = $this->obj instanceof CostBudget ? $this->obj->fields : [];
        if ($fields === []) {
            return;
        }
        $evaluation = is_array($options['evaluation'] ?? null)
            ? $options['evaluation']
            : BudgetMonitor::evaluate($fields);
        $scope = CostBudget::scopes()[(string) $fields['scope_type']] ?? (string) $fields['scope_type'];
        if ((string) $fields['scope_value'] !== '') {
            $scope .= ' ' . $fields['scope_value'];
        }
        $this->data['##budget.action##'] = BudgetMonitor::eventName($event);
        $this->data['##budget.name##'] = (string) $fields['name'];
        $this->data['##budget.scope##'] = $scope;
        $this->data['##budget.periodlabel##'] = CostBudget::periods()[(string) $fields['period']] ?? '';
        $this->data['##budget.period##'] = (string) $evaluation['period_key'];
        $this->data['##budget.entity##'] = \Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##budget.amount##'] = self::amount((float) $fields['amount']);
        $this->data['##budget.currency##'] = (string) $fields['currency'];
        $this->data['##budget.consumed##'] = self::amount((float) $evaluation['consumed']);
        $this->data['##budget.committed##'] = self::amount((float) $evaluation['committed']);
        $this->data['##budget.remaining##'] = self::amount((float) $evaluation['remaining']);
        $this->data['##budget.ratio##'] = (string) (int) $evaluation['ratio'];
        $this->data['##budget.projected##'] = $evaluation['projected'] === null
            ? '-'
            : self::amount((float) $evaluation['projected']);
        // Adresse complète de la page Budgets du plugin, sur ce budget (url_base de GLPI).
        global $CFG_GLPI;
        $this->data['##budget.url##'] = (string) $CFG_GLPI['url_base']
            . Menu::url(Menu::TAB_BUDGETS, ['id' => (int) $fields['id']], false);

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public function getTags()
    {
        $tags = [
            'budget.action'      => _n('Event', 'Events', 1),
            'budget.name'        => __('Name'),
            'budget.scope'       => __('Scope', 'finops'),
            'budget.periodlabel' => __('Period', 'finops'),
            'budget.period'      => __('Current period', 'finops'),
            'budget.entity'      => __('Entity'),
            'budget.amount'      => __('Budget amount', 'finops'),
            'budget.currency'    => __('Currency', 'finops'),
            'budget.consumed'    => __('Consumed', 'finops'),
            'budget.committed'   => __('Committed amount', 'finops'),
            'budget.remaining'   => __('Available', 'finops'),
            'budget.ratio'       => __('Consumed (%)', 'finops'),
            'budget.projected'   => __('Projection at the end of the period', 'finops'),
            'budget.url'         => __('URL'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }

    private static function amount(float $value): string
    {
        return number_format($value, 2, '.', ' ');
    }
}
