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

use CronTask;
use Dropdown;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\CostViewTables;
use Session;

/**
 * Vue de coûts enregistrée (issue #169), Gestion > FinOps > Coûts > Vues enregistrées : période
 * relative, filtres et regroupement. Les recherches enregistrées de GLPI ne conviennent pas : elles
 * listent des objets, une vue additionne des lignes de coût.
 *
 * Droits : avec la lecture du plugin, chacun crée ses vues personnelles et se les envoie. Partager une
 * vue avec un groupe ou l'envoyer à d'autres demande le droit de modifier. Une vue se lit par son
 * auteur, le groupe avec qui elle est partagée et ses destinataires, et ne montre que les coûts des
 * entités lisibles par chacun (CostViewAccess).
 */
class CostView extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public static function getTypeName($nb = 0)
    {
        return _n('Saved cost view', 'Saved cost views', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-bookmark';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_VIEWS, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, READ);
    }

    public static function canUpdate(): bool
    {
        return self::canCreate();
    }

    public static function canPurge(): bool
    {
        return self::canCreate();
    }

    /**
     * Partager avec un groupe et envoyer à d'autres que soi.
     */
    public static function canShare(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, UPDATE);
    }

    public function canViewItem(): bool
    {
        return parent::canViewItem() && (
            $this->isMine() || $this->isSharedWithMe()
            || in_array((int) $this->getID(), CostViewRecipients::viewsOfSession(), true)
        );
    }

    public function canUpdateItem(): bool
    {
        return parent::canUpdateItem() && ($this->isMine() || ($this->isSharedWithMe() && self::canShare()));
    }

    public function canPurgeItem(): bool
    {
        return parent::canPurgeItem() && $this->canUpdateItem();
    }

    private function isMine(): bool
    {
        return (int) $this->fields['users_id'] === (int) Session::getLoginUserID();
    }

    private function isSharedWithMe(): bool
    {
        return in_array((int) $this->fields['groups_id'], CostViewRecipients::sessionGroups(), true);
    }

    /**
     * @return array<string, string>
     */
    public static function periods(): array
    {
        return [
            CostViewReport::CURRENT_MONTH  => __('Current month', 'finops'),
            CostViewReport::PREVIOUS_MONTH => __('Previous month', 'finops'),
            CostViewReport::LAST_12_MONTHS => __('Last 12 months', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function groupings(): array
    {
        return [
            'provider' => __('Provider', 'finops'),
            'service'  => __('Service', 'finops'),
            'account'  => __('Account', 'finops'),
            'resource' => __('Resource', 'finops'),
            'entity'   => __('Entity'),
            'month'    => __('Month', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function frequencies(): array
    {
        return [
            CostViewSender::NEVER   => __('Never', 'finops'),
            CostViewSender::WEEKLY  => __('Every week', 'finops'),
            CostViewSender::MONTHLY => __('Every month', 'finops'),
            CostViewSender::CLOSING => __('When the previous month is closed', 'finops'),
        ];
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->validate($input + [
            'name' => '', 'entities_id' => 0, 'is_recursive' => 0, 'groups_id' => 0, 'group_by' => '', 'period' => '',
            'provider' => '', 'account' => '', 'service' => '', 'frequency' => '',
        ]);

        return $input === false ? false : ['users_id' => (int) Session::getLoginUserID()] + $input;
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input);
    }

    /**
     * Valeurs nettoyées ; les champs absents ne changent pas, l'auteur jamais.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input): array|false
    {
        $clean = isset($input['id']) ? ['id' => (int) $input['id']] : [];
        if (isset($input['name'])) {
            $clean['name'] = CsvCostParser::clean((string) $input['name']);
            if ($clean['name'] === '') {
                return $this->refuse(__('Give the view a name.', 'finops'));
            }
        }
        if (isset($input['entities_id'])) {
            $clean['entities_id'] = (int) $input['entities_id'];
            if (!Session::haveAccessToEntity($clean['entities_id'])) {
                return $this->refuse(__('Choose an entity you have access to.', 'finops'));
            }
        }
        if (isset($input['is_recursive'])) {
            $clean['is_recursive'] = empty($input['is_recursive']) ? 0 : 1;
        }
        if (isset($input['groups_id'])) {
            $clean['groups_id'] = max(0, (int) $input['groups_id']);
            if (
                $clean['groups_id'] > 0 && $clean['groups_id'] !== (int) ($this->fields['groups_id'] ?? 0)
                && !(self::canShare() && CostViewRecipients::groupIsVisible($clean['groups_id']))
            ) {
                return $this->refuse(__('You cannot share a view with this group.', 'finops'));
            }
        }
        $lists = [
            'group_by'  => [array_keys(CostViewReport::GROUPINGS), 'provider'],
            'period'    => [CostViewReport::PERIODS, CostViewReport::PREVIOUS_MONTH],
            'frequency' => [CostViewSender::FREQUENCIES, CostViewSender::NEVER],
        ];
        foreach ($lists as $field => [$values, $default]) {
            if (isset($input[$field])) {
                $clean[$field] = in_array($input[$field], $values, true) ? $input[$field] : $default;
            }
        }
        foreach (CostViewReport::FILTERS as $field) {
            if (isset($input[$field])) {
                $clean[$field] = CsvCostParser::clean((string) $input[$field]);
            }
        }

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    /**
     * L'auteur est le premier destinataire ; rien ne part tant qu'aucune fréquence n'est choisie.
     */
    public function post_addItem() // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps
    {
        CostViewRecipients::add($this, \User::class, (int) $this->fields['users_id']);
    }

    public function cleanDBonPurge()
    {
        global $DB;

        foreach ([CostViewTables::RECIPIENTS, CostViewTables::SENDINGS] as $table) {
            $DB->delete($table, ['plugin_finops_costviews_id' => $this->getID()]);
        }
    }

    /**
     * Vues lisibles dans la session : les siennes, celles de ses groupes, celles qu'on lui envoie.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $or = [['users_id' => (int) Session::getLoginUserID()]];
        if (CostViewRecipients::sessionGroups() !== []) {
            $or[] = ['groups_id' => CostViewRecipients::sessionGroups()];
        }
        $received = CostViewRecipients::viewsOfSession();
        if ($received !== []) {
            $or[] = ['id' => $received];
        }
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [['OR' => $or], getEntitiesRestrictCriteria(self::getTable(), '', '', true)],
            'ORDER' => ['name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'name'            => (string) $row['name'],
            'entities_id'     => (int) $row['entities_id'],
            'entity'          => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'is_recursive'    => (int) $row['is_recursive'] === 1,
            'owner'           => getUserName((int) $row['users_id']),
            'groups_id'       => (int) $row['groups_id'],
            'group'           => self::groupName((int) $row['groups_id']),
            'group_by'        => (string) $row['group_by'],
            'grouping_label'  => self::groupings()[(string) $row['group_by']] ?? '',
            'period'          => (string) $row['period'],
            'period_label'    => self::periods()[(string) $row['period']] ?? '',
            'provider'        => (string) $row['provider'],
            'account'         => (string) $row['account'],
            'service'         => (string) $row['service'],
            'frequency'       => (string) $row['frequency'],
            'frequency_label' => self::frequencies()[(string) $row['frequency']] ?? '',
        ];
    }

    public static function groupName(int $id): string
    {
        return $id > 0 ? Dropdown::getDropdownName('glpi_groups', $id) : '';
    }

    /**
     * La tâche automatique d'envoi est-elle activée ?
     */
    public static function sendingIsOn(): bool
    {
        $task = new CronTask();

        return $task->getFromDBbyName(self::class, CostViewSender::CRON_NAME)
            && (int) $task->fields['state'] !== CronTask::STATE_DISABLE;
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === CostViewSender::CRON_NAME
            ? ['description' => __('Sends each saved cost view with the rights of its recipients', 'finops')]
            : [];
    }

    public static function cronCostviewreports(CronTask $task): int
    {
        if (!CostViewSender::notificationsAreOn()) {
            $task->log(__('Nothing sent: the notifications of GLPI are turned off.', 'finops'));

            return 0;
        }
        $result = CostViewSender::run();
        $task->addVolume($result['queued']);
        if ($result['queued'] + $result['skipped'] === 0) {
            return 0;
        }
        $task->log(sprintf(
            __('%1$d messages sent, %2$d not sent', 'finops'),
            $result['queued'],
            $result['skipped']
        ));

        return 1;
    }
}
