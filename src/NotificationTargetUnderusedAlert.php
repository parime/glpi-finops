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
 * Notification GLPI des nouvelles ressources sous-utilisées (issue #262), une par entité, déclenchée par
 * UnderusedAlert::send(). Modèle et destinataires réglables dans Configuration > Notifications.
 *
 * @extends NotificationTarget<UnderusedAlert>
 */
class NotificationTargetUnderusedAlert extends NotificationTarget
{
    /** Lignes écrites au plus dans un message ; le reste se lit dans GLPI. */
    public const MAX_ROWS = 50;

    /**
     * @return array<string, string>
     */
    public function getEvents()
    {
        return [UnderusedAlert::EVENT => UnderusedAlert::eventName()];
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

        $findings = $options['findings'] ?? null;
        if (!$this->obj instanceof UnderusedAlert || !is_array($findings)) {
            return;
        }
        $entity = (int) $this->obj->fields['entities_id'];
        $savings = [];
        foreach ($findings as $finding) {
            if ($finding['saving'] !== null && $finding['currency'] !== '') {
                $savings[$finding['currency']] = ($savings[$finding['currency']] ?? 0.0) + $finding['saving'];
            }
        }
        $totals = [];
        foreach ($savings as $currency => $amount) {
            $totals[] = self::amount($amount, $currency);
        }
        $base = (string) $CFG_GLPI['url_base'];
        $this->data['##underused.action##'] = UnderusedAlert::eventName();
        $this->data['##underused.entity##'] = Dropdown::getDropdownName('glpi_entities', $entity);
        $this->data['##underused.count##'] = (string) count($findings);
        $this->data['##underused.saving##'] = $totals === [] ? '-' : implode(' + ', $totals);
        $this->data['##underused.more##'] = (string) max(0, count($findings) - self::MAX_ROWS);
        $this->data['##underused.url##'] = $base . Menu::url(Menu::TAB_OPTIMIZATION, [], false);
        $this->data['##underused.urlproviders##'] = $base . Menu::url(Menu::TAB_RECOMMENDATIONS, [], false);

        $labels = array_map(static fn (array $d): string => $d['label'], Underused::detections())
            + [UnderusedAlert::RECOMMENDATION => ProviderRecommendation::getTypeName(1)];
        $rows = [];
        foreach (array_slice($findings, 0, self::MAX_ROWS) as $finding) {
            $rows[] = [
                '##finding.resource##' => $finding['resource'],
                '##finding.provider##' => $finding['provider'],
                '##finding.label##'    => $labels[$finding['detection']] ?? '',
                '##finding.saving##'   => $finding['saving'] === null
                    ? '-'
                    : self::amount($finding['saving'], $finding['currency']),
            ];
        }
        // Liste d'une boucle ##FOREACHfindings## : le type déclaré par le cœur ne la prévoit pas.
        $this->data['findings'] = $rows; // @phpstan-ignore assign.propertyType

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
            'underused.action'       => _n('Event', 'Events', 1),
            'underused.entity'       => __('Entity'),
            'underused.count'        => __('New findings', 'finops'),
            'underused.saving'       => __('Estimated monthly saving', 'finops'),
            'underused.more'         => __('Other lines, to read in GLPI', 'finops'),
            'underused.url'          => __('Open the optimization page', 'finops'),
            'underused.urlproviders' => __('Open the provider recommendations', 'finops'),
            'finding.resource'       => __('Resource', 'finops'),
            'finding.provider'       => __('Provider', 'finops'),
            'finding.label'          => __('Finding', 'finops'),
            'finding.saving'         => __('Estimated monthly saving', 'finops'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList([
            'tag' => 'findings', 'label' => __('New findings', 'finops'), 'value' => false, 'foreach' => true,
        ]);
        asort($this->tag_descriptions);
    }

    private static function amount(float $value, string $currency): string
    {
        return trim(number_format($value, 2, '.', ' ') . ' ' . $currency);
    }
}
