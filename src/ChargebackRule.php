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

use DbUtils;
use Dropdown;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Import\CsvCostParser;
use Session;

/**
 * Règle de refacturation (issue #7) : à qui refacturer (axe : entité, centre de coût, étiquette,
 * service, fournisseur ou compte), quels coûts sont partagés (les coûts non affectés, plus une portée
 * comme celles des budgets) et comment les répartir (directe, au prorata des coûts directs, à parts
 * égales ou selon une clé manuelle en pourcentages). Donnée de gestion saisie dans Gestion > FinOps >
 * Répartition (droit UPDATE du plugin pour créer et modifier, PURGE pour supprimer). Le relevé qui
 * en découle est un document à transmettre : rien n'est écrit en comptabilité ni ailleurs dans GLPI.
 */
class ChargebackRule extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    public static function getTypeName($nb = 0)
    {
        return _n('Chargeback rule', 'Chargeback rules', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-arrows-split';
    }

    /**
     * Les liens de GLPI vers cet objet ouvrent la page Répartition du plugin.
     *
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_ALLOCATION, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, UPDATE);
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight(self::RIGHTNAME, PURGE);
    }

    /**
     * Axes de répartition.
     *
     * @return array<string, string>
     */
    public static function dimensions(): array
    {
        return [
            AllocationMath::DIMENSION_ENTITY      => __('GLPI entity', 'finops'),
            AllocationMath::DIMENSION_COST_CENTER => __('Cost center', 'finops'),
            AllocationMath::DIMENSION_TAG         => __('Tag (application, team...)', 'finops'),
            AllocationMath::DIMENSION_SERVICE     => __('Provider service', 'finops'),
            AllocationMath::DIMENSION_PROVIDER    => __('Provider', 'finops'),
            AllocationMath::DIMENSION_ACCOUNT     => __('Account', 'finops'),
        ];
    }

    /**
     * Règles de répartition des coûts partagés.
     *
     * @return array<string, string>
     */
    public static function methods(): array
    {
        return [
            AllocationMath::METHOD_DIRECT       => __('Direct only: shared costs stay unallocated', 'finops'),
            AllocationMath::METHOD_PROPORTIONAL => __('Pro rata of the direct costs', 'finops'),
            AllocationMath::METHOD_EVEN         => __('Equal parts', 'finops'),
            AllocationMath::METHOD_FIXED        => __('Manual key (percentages)', 'finops'),
        ];
    }

    /**
     * Portées des coûts partagés.
     *
     * @return array<string, string>
     */
    public static function sharedScopes(): array
    {
        return [
            AllocationMath::SHARED_NONE      => __('Only the unallocated costs', 'finops'),
            CostBudget::SCOPE_PROVIDER       => __('Provider', 'finops'),
            CostBudget::SCOPE_ACCOUNT        => __('Account', 'finops'),
            AllocationMath::DIMENSION_SERVICE => __('Provider service', 'finops'),
            CostBudget::SCOPE_COST_CENTER    => __('Cost center', 'finops'),
            CostBudget::SCOPE_TAG            => __('Tag (key=value)', 'finops'),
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
     * Valeurs nettoyées ; les champs absents gardent leur valeur à la modification.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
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
                return $this->refuse(__('Give the rule a name.', 'finops'));
            }
        }
        if ($creation || isset($input['dimension'])) {
            $dimension = (string) ($input['dimension'] ?? '');
            $clean['dimension'] = in_array($dimension, AllocationMath::DIMENSIONS, true)
                ? $dimension
                : AllocationMath::DIMENSION_COST_CENTER;
        }
        if ($creation || isset($input['tag_key']) || isset($clean['dimension'])) {
            $dimension = (string) ($clean['dimension'] ?? $this->fields['dimension'] ?? '');
            $key = TagPolicy::parseList((string) ($input['tag_key'] ?? $this->fields['tag_key'] ?? ''))[0] ?? '';
            if ($dimension !== AllocationMath::DIMENSION_TAG) {
                $key = '';
            } elseif ($key === '') {
                return $this->refuse(
                    __('Give the tag key that names the recipient (for example app or team).', 'finops')
                );
            }
            $clean['tag_key'] = $key;
        }
        if ($creation || isset($input['shared_scope']) || isset($input['shared_value'])) {
            $scope = (string) ($input['shared_scope'] ?? $this->fields['shared_scope'] ?? '');
            $scope = in_array($scope, AllocationMath::SHARED_SCOPES, true) ? $scope : AllocationMath::SHARED_NONE;
            $value = CsvCostParser::clean((string) ($input['shared_value'] ?? $this->fields['shared_value'] ?? ''));
            if ($scope === AllocationMath::SHARED_NONE) {
                $value = '';
            } elseif ($value === '') {
                return $this->refuse(
                    __('Give the provider, account, service, cost center or tag of the shared costs.', 'finops')
                );
            } elseif ($scope === CostBudget::SCOPE_TAG && !str_contains(trim($value, '='), '=')) {
                return $this->refuse(__('A tag scope is written key=value.', 'finops'));
            }
            $clean['shared_scope'] = $scope;
            $clean['shared_value'] = $value;
        }
        if ($creation || isset($input['method'])) {
            $method = (string) ($input['method'] ?? '');
            $clean['method'] = in_array($method, AllocationMath::METHODS, true)
                ? $method
                : Config::load()['allocation_method'];
        }
        if ($creation || isset($input['allocation_keys']) || isset($clean['method'])) {
            $method = (string) ($clean['method'] ?? $this->fields['method'] ?? '');
            $keys = AllocationMath::parseKeys(
                (string) ($input['allocation_keys'] ?? $this->fields['allocation_keys'] ?? '')
            );
            if ($keys === null) {
                return $this->refuse(
                    __('Write the manual key as one recipient=percentage per line, 100 % in total at most.', 'finops')
                );
            }
            if ($method === AllocationMath::METHOD_FIXED && $keys === []) {
                return $this->refuse(__('A manual key needs at least one recipient=percentage line.', 'finops'));
            }
            $clean['allocation_keys'] = AllocationMath::formatKeys($keys);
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

    /**
     * Règles des entités de la session (règles récursives des entités parentes comprises).
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(self::getTable(), '', '', true),
            'ORDER' => ['is_active DESC', 'name', 'id'],
        ]);
        foreach ($iterator as $row) {
            $rows[] = self::present($row);
        }

        return $rows;
    }

    /**
     * Une règle présentée pour les gabarits.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $dimension = (string) $row['dimension'];
        $scope = (string) $row['shared_scope'];
        $method = (string) $row['method'];

        return [
            'id'              => (int) $row['id'],
            'entities_id'     => (int) $row['entities_id'],
            'entity'          => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'is_recursive'    => (int) $row['is_recursive'] === 1,
            'name'            => (string) $row['name'],
            'dimension'       => $dimension,
            'dimension_label' => self::dimensions()[$dimension] ?? $dimension,
            'tag_key'         => (string) $row['tag_key'],
            'shared_scope'    => $scope,
            'shared_label'    => self::sharedScopes()[$scope] ?? $scope,
            'shared_value'    => (string) $row['shared_value'],
            'method'          => $method,
            'method_label'    => self::methods()[$method] ?? $method,
            'allocation_keys' => (string) ($row['allocation_keys'] ?? ''),
            'is_active'       => (int) $row['is_active'] === 1,
            'comment'         => (string) ($row['comment'] ?? ''),
            'url'             => Menu::url(Menu::TAB_ALLOCATION, ['rule' => (int) $row['id']]),
        ];
    }
}
