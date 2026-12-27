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

use Dropdown;
use NotificationTarget;

/**
 * Notification GLPI des forfaits de temps (issue #138) : seuil d'alerte atteint, forfait épuisé.
 * Déclenchée par TimeCreditMonitor pour les forfaits dont la notification est cochée ; modèle et
 * destinataires réglables dans Configuration > Notifications, avec la cible propre « Responsable du
 * forfait ».
 *
 * @extends NotificationTarget<TimeCredit>
 */
class NotificationTargetTimeCredit extends NotificationTarget
{
    /** Cible propre au plugin (hors de la plage du cœur) : le responsable du forfait (users_id). */
    public const TARGET_MANAGER = 9001;

    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        $events = [];
        foreach (TimeCreditMonitor::EVENTS as $event) {
            $events[$event] = TimeCreditMonitor::eventName($event);
        }

        return $events;
    }

    /**
     * @param string $event
     */
    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::TARGET_MANAGER, __('Time credit manager', 'finops'));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public function addSpecificTargets($data, $options)
    {
        if ((int) ($data['items_id'] ?? 0) === self::TARGET_MANAGER) {
            $this->addUserByField('users_id', true);
        }
    }

    /**
     * @param string               $event
     * @param array<string, mixed> $options
     */
    public function addDataForTemplate($event, $options = [])
    {
        global $CFG_GLPI;

        $fields = $this->obj instanceof TimeCredit ? $this->obj->fields : [];
        if ($fields === []) {
            return;
        }
        $evaluation = is_array($options['evaluation'] ?? null)
            ? $options['evaluation']
            : TimeCreditMonitor::evaluate($fields);
        $number = static fn (mixed $value): string => number_format((float) $value, 2, '.', ' ');
        $this->data['##timecredit.action##'] = TimeCreditMonitor::eventName($event);
        $this->data['##timecredit.name##'] = (string) $fields['name'];
        $this->data['##timecredit.contract##'] = Dropdown::getDropdownName(
            'glpi_contracts',
            (int) $fields['contracts_id']
        );
        $this->data['##timecredit.entity##'] = Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##timecredit.begin##'] = (string) $fields['begin_date'];
        $this->data['##timecredit.end##'] = (string) $fields['end_date'];
        $this->data['##timecredit.unit##'] = TimeCredit::unitSuffixes()[(string) $fields['unit']] ?? '';
        $this->data['##timecredit.available##'] = $number($evaluation['available']);
        $this->data['##timecredit.consumed##'] = $number($evaluation['consumed']);
        $this->data['##timecredit.remaining##'] = $number($evaluation['remaining']);
        $this->data['##timecredit.ratio##'] = (string) (int) $evaluation['ratio'];
        $this->data['##timecredit.url##'] = (string) $CFG_GLPI['url_base']
            . Menu::url(TimeCredit::PAGE, ['id' => (int) $fields['id']], false);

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
            'timecredit.action'    => _n('Event', 'Events', 1),
            'timecredit.name'      => __('Name'),
            'timecredit.contract'  => _n('Contract', 'Contracts', 1),
            'timecredit.entity'    => __('Entity'),
            'timecredit.begin'     => __('Start date'),
            'timecredit.end'       => __('End date'),
            'timecredit.unit'      => __('Unit', 'finops'),
            'timecredit.available' => __('Available', 'finops'),
            'timecredit.consumed'  => __('Consumed', 'finops'),
            'timecredit.remaining' => __('Remaining', 'finops'),
            'timecredit.ratio'     => __('Consumed (%)', 'finops'),
            'timecredit.url'       => __('URL'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }
}
