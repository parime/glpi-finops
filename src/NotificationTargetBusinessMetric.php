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
 * Notification GLPI des alertes de coût unitaire (issue #167). Modèle et destinataires réglables
 * dans Configuration > Notifications.
 *
 * @extends NotificationTarget<BusinessMetric>
 */
class NotificationTargetBusinessMetric extends NotificationTarget
{
    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        $events = [];
        foreach (UnitCostMonitor::EVENTS as $event) {
            $events[$event] = UnitCostMonitor::eventName($event);
        }

        return $events;
    }

    /**
     * @param string               $event
     * @param array<string, mixed> $options
     */
    public function addDataForTemplate($event, $options = [])
    {
        $fields = $this->obj instanceof BusinessMetric ? $this->obj->fields : [];
        $month = is_array($options['month'] ?? null) ? $options['month'] : null;
        if ($fields === [] || $month === null) {
            return;
        }
        global $CFG_GLPI;

        $currency = (string) $fields['currency'];
        $this->data['##unitcost.action##'] = UnitCostMonitor::eventName($event);
        $this->data['##unitcost.name##'] = (string) $fields['name'];
        $this->data['##unitcost.unit##'] = (string) $fields['unit'];
        $this->data['##unitcost.entity##'] = \Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##unitcost.month##'] = (string) $month['month'];
        $this->data['##unitcost.value##'] = number_format((float) $month['value'], 4, '.', ' ');
        $this->data['##unitcost.cost##'] = number_format((float) $month['cost'], 2, '.', ' ');
        $this->data['##unitcost.quantity##'] = (string) (float) $month['quantity'];
        $this->data['##unitcost.currency##'] = $currency;
        $this->data['##unitcost.change##'] = $month['change'] === null ? '-' : $month['change'] . ' %';
        $this->data['##unitcost.url##'] = (string) $CFG_GLPI['url_base']
            . Menu::url(BusinessMetric::PAGE, ['id' => (int) $fields['id']], false);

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
            'unitcost.action'   => _n('Event', 'Events', 1),
            'unitcost.name'     => __('Name'),
            'unitcost.unit'     => __('Unit', 'finops'),
            'unitcost.entity'   => __('Entity'),
            'unitcost.month'    => __('Month', 'finops'),
            'unitcost.value'    => __('Unit cost', 'finops'),
            'unitcost.cost'     => __('Cost', 'finops'),
            'unitcost.quantity' => __('Metric value', 'finops'),
            'unitcost.currency' => __('Currency', 'finops'),
            'unitcost.change'   => __('Change from the previous month', 'finops'),
            'unitcost.url'      => __('URL'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }
}
