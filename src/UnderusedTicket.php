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
use DbUtils;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\UnderusedTables;
use Session;
use Ticket;

/**
 * Ticket proposé pour une ressource sous-utilisée (issue #8), sur le modèle du ticket de budget
 * (BudgetTicket, issue #9). Le plugin ne crée jamais de ticket de lui-même : l'utilisateur clique sur
 * « Créer un ticket » dans Gestion > FinOps > Optimisation, et le ticket est créé prérempli (constat,
 * coût mensuel, économie estimée, action proposée, lien vers la ressource) dans l'entité de la
 * ressource, avec lui comme demandeur et le propriétaire de la ressource (étiquette du propriétaire)
 * en observateur. Une ligne de cette table relie la ressource et le ticket ; le ticket reçoit un
 * onglet « Optimisation FinOps ». Un ticket encore ouvert pour la même ressource et le même constat
 * est réutilisé.
 */
class UnderusedTicket extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public static function getTypeName($nb = 0)
    {
        return _n('Optimization ticket', 'Optimization tickets', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-ticket';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_OPTIMIZATION, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * L'utilisateur peut-il proposer un ticket : droit de créer des tickets dans GLPI.
     */
    public static function canPropose(): bool
    {
        return (bool) Session::haveRight(Ticket::$rightname, CREATE);
    }

    /**
     * Crée le ticket proposé pour une ressource sous-utilisée, à la demande de l'utilisateur. Refusé
     * sans lecture de la ressource, sans droit de créer un ticket ou sans constat en cours.
     *
     * @return array{id: int, created: bool, error: string}
     */
    public static function propose(int $resourceId, ?string $today = null): array
    {
        global $CFG_GLPI;

        $refused = static fn (string $error): array => ['id' => 0, 'created' => false, 'error' => $error];
        $resource = new Resource();
        if (!$resource->can($resourceId, READ) || !self::canPropose()) {
            return $refused(__('You are not allowed to create a ticket for this resource.', 'finops'));
        }
        $finding = Underused::findingFor($resourceId, $today);
        if ($finding === null) {
            return $refused(__('This resource is not under-used any more: no ticket to propose.', 'finops'));
        }
        if ($finding['open_ticket'] !== null) {
            return ['id' => (int) $finding['open_ticket']['tickets_id'], 'created' => false, 'error' => ''];
        }

        $entity = (int) $resource->fields['entities_id'];
        if (!Session::haveAccessToEntity($entity)) {
            $entity = (int) Session::getActiveEntity();
        }
        $detection = Underused::detections()[$finding['detection']];
        $input = [
            'name'        => sprintf(
                __('Under-used resource: %1$s (%2$s)', 'finops'),
                $finding['resource'],
                $detection['label']
            ),
            'content'     => TemplateRenderer::getInstance()->render('@finops/ticket_underused.html.twig', [
                'finding'   => $finding,
                'detection' => $detection,
                'url'       => (string) $CFG_GLPI['url_base']
                    . Menu::url(Menu::TAB_RESOURCES, ['id' => $resourceId], false),
            ]),
            'type'        => Ticket::DEMAND_TYPE,
            'entities_id' => $entity,
            '_users_id_requester' => (int) Session::getLoginUserID(),
        ];
        $owner = self::ownerOf($finding['tags']);
        if ($owner > 0 && $owner !== (int) Session::getLoginUserID()) {
            $input['_users_id_observer'] = $owner;
        }
        $ticketsId = (int) (new Ticket())->add($input);
        if ($ticketsId <= 0) {
            return $refused(__('The ticket could not be created.', 'finops'));
        }
        (new self())->add([
            'plugin_finops_resources_id' => $resourceId,
            'detection'                  => $finding['detection'],
            'tickets_id'                 => $ticketsId,
            'entities_id'                => (int) $resource->fields['entities_id'],
            'users_id'                   => (int) Session::getLoginUserID(),
        ]);

        return ['id' => $ticketsId, 'created' => true, 'error' => ''];
    }

    /**
     * Utilisateur GLPI désigné par l'étiquette du propriétaire (issue #19), 0 sinon.
     *
     * @param array<string, string> $tags
     */
    private static function ownerOf(array $tags): int
    {
        $settings = TagCompliance::settings();
        if ($settings['owner_tag'] === '') {
            return 0;
        }
        $value = TagPolicy::value($tags, $settings['owner_tag']);

        return $value === '' ? 0 : (TagCompliance::owners([$value])[mb_strtolower($value)] ?? 0);
    }

    public function prepareInputForAdd($input)
    {
        $input['date_creation'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        return $input;
    }

    /**
     * Tickets reliés aux ressources, par ressource, les plus récents d'abord ; un ticket supprimé de
     * GLPI est ignoré.
     *
     * @param list<int> $resourceIds
     * @return array<int, list<array{tickets_id: int, detection: string, name: string, status: string,
     *     is_open: bool, url: string}>>
     */
    public static function forResources(array $resourceIds): array
    {
        global $DB;

        if ($resourceIds === []) {
            return [];
        }
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => UnderusedTables::TICKETS,
            'WHERE' => ['plugin_finops_resources_id' => $resourceIds],
            'ORDER' => ['date_creation DESC', 'id DESC'],
        ]);
        foreach ($iterator as $row) {
            $ticket = new Ticket();
            if (!$ticket->getFromDB((int) $row['tickets_id'])) {
                continue;
            }
            $status = (int) $ticket->fields['status'];
            $rows[(int) $row['plugin_finops_resources_id']][] = [
                'tickets_id' => (int) $row['tickets_id'],
                'detection'  => (string) $row['detection'],
                'name'       => (string) $ticket->fields['name'],
                'status'     => (string) Ticket::getStatus($status),
                'is_open'    => empty($ticket->fields['is_deleted']) && !in_array(
                    $status,
                    array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()),
                    true
                ),
                'url'        => $ticket->canViewItem() ? Ticket::getFormURLWithID((int) $row['tickets_id']) : '',
            ];
        }

        return $rows;
    }

    /**
     * Ressources reliées à un ticket, dans les entités de la session.
     *
     * @return list<array{id: int, provider: string, resource: string, service: string, entity: string,
     *     detection: string, url: string}>
     */
    public static function forTicket(int $ticketsId): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT'     => ['r.id', 'r.entities_id', 'r.provider', 'r.resource', 'r.service', 'l.detection'],
            'FROM'       => UnderusedTables::TICKETS . ' AS l',
            'INNER JOIN' => [
                CostTables::RESOURCES . ' AS r' => ['ON' => ['l' => 'plugin_finops_resources_id', 'r' => 'id']],
            ],
            'WHERE'      => ['l.tickets_id' => $ticketsId]
                + (new DbUtils())->getEntitiesRestrictCriteria('r', '', '', false),
            'ORDER'      => ['r.provider', 'r.resource'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = [
                'id'        => (int) $row['id'],
                'provider'  => (string) $row['provider'],
                'resource'  => (string) $row['resource'],
                'service'   => (string) $row['service'],
                'entity'    => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'detection' => (string) $row['detection'],
                'url'       => Menu::url(Menu::TAB_RESOURCES, ['id' => (int) $row['id']]),
            ];
        }

        return $rows;
    }

    /**
     * Onglet « Optimisation FinOps » d'un ticket relié à au moins une ressource.
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Ticket || $item->isNewItem() || !Menu::canView()) {
            return '';
        }
        $count = countElementsInTable(UnderusedTables::TICKETS, ['tickets_id' => $item->getID()]);
        if ($count === 0) {
            return '';
        }

        return self::createTabEntry(__('FinOps optimization', 'finops'), $count, static::class, 'ti ti-bulb');
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droit du
        // plugin et droit de lire le ticket vérifiés ici.
        if (!$item instanceof Ticket || !Menu::canView() || !$item->can($item->getID(), READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@finops/underused_ticket_tab.html.twig', [
            'rows'             => self::forTicket($item->getID()),
            'detections'       => Underused::detections(),
            'optimization_url' => Menu::url(Menu::TAB_OPTIMIZATION),
        ]);

        return true;
    }
}
