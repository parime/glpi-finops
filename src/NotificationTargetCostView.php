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
use User;

/**
 * Notification GLPI d'une vue de coûts (issue #169). Le contenu est calculé pour une seule personne,
 * avec ses droits : cette personne est donc la seule cible possible. Une autre cible ajoutée à la
 * notification (administrateur, groupe, profil) ne reçoit rien.
 *
 * @extends NotificationTarget<CostView>
 */
class NotificationTargetCostView extends NotificationTarget
{
    /** Cible propre au plugin (hors de la plage du cœur) : le destinataire pour qui le contenu est calculé. */
    public const TARGET_RECIPIENT = 9001;

    /** Lignes au plus dans un message ; la vue complète se lit dans GLPI. */
    public const MAX_ROWS = 50;

    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        return [CostViewSender::EVENT => __('Saved cost view', 'finops')];
    }

    /**
     * Aucune cible du cœur : voir l'en-tête de la classe.
     *
     * @param int $entity
     */
    public function addNotificationTargets($entity)
    {
    }

    /**
     * @param string $event
     */
    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::TARGET_RECIPIENT, __('Recipient of the view', 'finops'));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public function addSpecificTargets($data, $options)
    {
        $user = new User();
        if (
            (int) ($data['items_id'] ?? 0) === self::TARGET_RECIPIENT
            && $user->getFromDB((int) ($options['recipients_id'] ?? 0))
        ) {
            $this->addToRecipientsList([
                'users_id' => (int) $user->getID(),
                'language' => (string) ($user->fields['language'] ?? ''),
            ]);
        }
    }

    /**
     * Dernier filtre, quelle que soit la cible configurée : seulement la personne du contenu.
     *
     * @param array<string, mixed> $data
     */
    public function addToRecipientsList(array $data)
    {
        /** @var array<string, mixed> $options */
        $options = $this->options;
        $recipient = (int) ($options['recipients_id'] ?? 0);
        if ($recipient > 0 && (int) ($data['users_id'] ?? 0) === $recipient) {
            parent::addToRecipientsList($data);
        }
    }

    /**
     * Montants masqués dans la file d'attente des notifications : ses lecteurs n'ont pas forcément le
     * droit de lire ces coûts.
     */
    public function canNotificationContentBeDisclosed(string $event): bool
    {
        return false;
    }

    /**
     * @param string               $event
     * @param array<string, mixed> $options
     */
    public function addDataForTemplate($event, $options = [])
    {
        global $CFG_GLPI;

        $report = $options['report'] ?? null;
        if (!$this->obj instanceof CostView || !is_array($report)) {
            return;
        }
        $fields = $this->obj->fields;
        $this->data['##costview.action##'] = $this->getEvents()[CostViewSender::EVENT];
        $this->data['##costview.name##'] = (string) $fields['name'];
        $this->data['##costview.entity##'] = Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##costview.grouping##'] = CostView::groupings()[(string) $fields['group_by']] ?? '';
        $this->data['##costview.from##'] = $report['from'];
        $this->data['##costview.to##'] = $report['to'];
        $this->data['##costview.total##'] = CostViewReport::totals($report['totals']);
        $this->data['##costview.more##'] = (string) max(0, count($report['rows']) - self::MAX_ROWS);
        $this->data['##costview.url##'] = (string) $CFG_GLPI['url_base']
            . Menu::url(Menu::TAB_VIEWS, ['id' => (int) $fields['id']], false);
        $rows = [];
        foreach (array_slice($report['rows'], 0, self::MAX_ROWS) as $row) {
            $rows[] = [
                '##row.label##'    => $row['label'] === '' ? '-' : $row['label'],
                '##row.amount##'   => CostViewReport::amount($row['amount']),
                '##row.currency##' => $row['currency'],
            ];
        }
        // Liste d'une boucle ##FOREACHrows## : le type déclaré par le cœur ne la prévoit pas.
        $this->data['rows'] = $rows; // @phpstan-ignore assign.propertyType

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
            'costview.action'   => _n('Event', 'Events', 1),
            'costview.name'     => __('Name'),
            'costview.entity'   => __('Entity'),
            'costview.grouping' => __('Grouped by', 'finops'),
            'costview.from'     => __('First month', 'finops'),
            'costview.to'       => __('Last month', 'finops'),
            'costview.total'    => __('Total', 'finops'),
            'costview.more'     => __('Other lines, to read in GLPI', 'finops'),
            'costview.url'      => __('Open the view in GLPI', 'finops'),
            'row.label'         => __('Line of the view', 'finops'),
            'row.amount'        => __('Cost', 'finops'),
            'row.currency'      => __('Currency', 'finops'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList([
            'tag' => 'rows', 'label' => __('Lines of the view', 'finops'), 'value' => false, 'foreach' => true,
        ]);
        asort($this->tag_descriptions);
    }
}
