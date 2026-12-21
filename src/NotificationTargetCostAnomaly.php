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
 * Notification GLPI des anomalies de coût (issue #18) : un événement, déclenché par
 * CostAnomaly::detect() pour chaque nouvelle anomalie quand la notification est activée dans la
 * configuration du plugin. Modèle et destinataires réglables dans Configuration > Notifications.
 *
 * @extends NotificationTarget<CostAnomaly>
 */
class NotificationTargetCostAnomaly extends NotificationTarget
{
    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        return [CostAnomaly::EVENT => CostAnomaly::eventName()];
    }

    /**
     * @param string               $event
     * @param array<string, mixed> $options
     */
    public function addDataForTemplate($event, $options = [])
    {
        $fields = $this->obj instanceof CostAnomaly ? $this->obj->fields : [];
        if ($fields === []) {
            return;
        }
        $this->data['##anomaly.action##'] = CostAnomaly::eventName();
        $this->data['##anomaly.provider##'] = (string) $fields['provider'];
        $this->data['##anomaly.service##'] = (string) $fields['service'];
        $this->data['##anomaly.entity##'] = \Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##anomaly.date##'] = (string) $fields['usage_date'];
        $this->data['##anomaly.amount##'] = self::amount((float) $fields['amount']);
        $this->data['##anomaly.baseline##'] = self::amount((float) $fields['baseline']);
        $this->data['##anomaly.currency##'] = (string) $fields['currency'];
        $this->data['##anomaly.score##'] = number_format((float) $fields['score'], 1, '.', ' ');
        global $CFG_GLPI;
        $this->data['##anomaly.url##'] = (string) $CFG_GLPI['url_base'] . Menu::url(Menu::TAB_ANOMALIES, [], false);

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
            'anomaly.action'   => _n('Event', 'Events', 1),
            'anomaly.provider' => __('Provider', 'finops'),
            'anomaly.service'  => __('Service', 'finops'),
            'anomaly.entity'   => __('Entity'),
            'anomaly.date'     => __('Day', 'finops'),
            'anomaly.amount'   => __('Cost of the day', 'finops'),
            'anomaly.baseline' => __('Usual daily cost', 'finops'),
            'anomaly.currency' => __('Currency', 'finops'),
            'anomaly.score'    => __('Score', 'finops'),
            'anomaly.url'      => __('URL'),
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
