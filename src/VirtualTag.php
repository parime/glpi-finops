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
use GlpiPlugin\Finops\Install\CostTables;
use Group;
use Location;
use Session;

/**
 * Étiquette virtuelle (issue #168) : une étiquette (par exemple « équipe ») dont la valeur vient de
 * règles ordonnées et non du fournisseur. Donnée de gestion saisie dans Gestion > FinOps >
 * Répartition > Étiquettes virtuelles (droit UPDATE du plugin pour créer et modifier, PURGE pour
 * supprimer). Rien n'est écrit chez le fournisseur ni sur les lignes de coût (VirtualTagResolver).
 *
 * @phpstan-import-type Definition from VirtualTagMath
 */
class VirtualTag extends RecordBase
{
    use PluginManagedRights;

    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Valeurs proposées au plus pour chaque champ. */
    private const MAX_CHOICES = 200;

    public static function getTypeName($nb = 0)
    {
        return _n('Virtual tag', 'Virtual tags', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-tags';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_VIRTUAL_TAGS, [], (bool) $full);
    }

    /** Une étiquette récursive agit sur les entités filles : il faut y avoir accès pour la changer. */
    public function canUpdateItem(): bool
    {
        return parent::canUpdateItem() && $this->reachesOnlyAllowedEntities($this->fields);
    }

    public function canPurgeItem(): bool
    {
        return parent::canPurgeItem() && $this->reachesOnlyAllowedEntities($this->fields);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function reachesOnlyAllowedEntities(array $row): bool
    {
        $entity = (int) ($row['entities_id'] ?? -1);

        return (bool) (empty($row['is_recursive'])
            ? Session::haveAccessToEntity($entity)
            : Session::haveRecursiveAccessToEntity($entity));
    }

    /**
     * @return array<string, string>
     */
    public static function fieldLabels(): array
    {
        return [
            'provider'                            => __('Provider', 'finops'),
            'account'                             => __('Account', 'finops'),
            'service'                             => __('Provider service', 'finops'),
            VirtualTagMath::FIELD_REGION          => __('Region', 'finops'),
            VirtualTagMath::FIELD_RESOURCE        => __('Resource name or ID', 'finops'),
            VirtualTagMath::FIELD_TAG             => __('Provider tag', 'finops'),
            VirtualTagMath::FIELD_ASSET           => __('Name of the linked asset', 'finops'),
            VirtualTagMath::FIELD_ASSET_GROUP     => __('Group of the linked asset', 'finops'),
            VirtualTagMath::FIELD_ASSET_LOCATION  => __('Location of the linked asset', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function operatorLabels(): array
    {
        return [
            VirtualTagMath::OPERATOR_IS       => __('is one of', 'finops'),
            VirtualTagMath::OPERATOR_CONTAINS => __('contains', 'finops'),
            VirtualTagMath::OPERATOR_STARTS   => __('starts with', 'finops'),
            VirtualTagMath::OPERATOR_ENDS     => __('ends with', 'finops'),
            VirtualTagMath::OPERATOR_EMPTY    => __('is empty', 'finops'),
            VirtualTagMath::OPERATOR_FILLED   => __('is filled in', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function modeLabels(): array
    {
        return [
            VirtualTagMath::MODE_FIXED => __('this value', 'finops'),
            VirtualTagMath::MODE_TAG   => __('the value of the provider tag', 'finops'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function fallbackLabels(): array
    {
        return [
            VirtualTagMath::FALLBACK_NONE     => __('Leave the cost unallocated', 'finops'),
            VirtualTagMath::FALLBACK_PROVIDER => __('Keep the provider tag of the same name', 'finops'),
            VirtualTagMath::FALLBACK_DEFAULT  => __('Use a default value', 'finops'),
        ];
    }

    private static function errorLabel(string $code, int $line): string
    {
        return match ($code) {
            VirtualTagMath::E_TOO_MANY_RULES  => sprintf(
                __('A virtual tag has %d rules at most.', 'finops'),
                VirtualTagMath::MAX_RULES
            ),
            VirtualTagMath::E_TOO_MANY_VALUES => sprintf(
                __('Rule %1$d: a condition has %2$d values at most.', 'finops'),
                $line,
                VirtualTagMath::MAX_VALUES
            ),
            VirtualTagMath::E_NO_CONDITION    => sprintf(
                __('Rule %d: choose at least one condition.', 'finops'),
                $line
            ),
            VirtualTagMath::E_NO_KEY          => sprintf(
                __('Rule %d: give the name of the provider tag.', 'finops'),
                $line
            ),
            VirtualTagMath::E_NO_VALUE        => sprintf(__('Rule %d: give the value to compare.', 'finops'), $line),
            VirtualTagMath::E_NO_RESULT       => sprintf(__('Rule %d: give the value to assign.', 'finops'), $line),
            default                           => __('Add at least one rule.', 'finops'),
        };
    }

    /**
     * Définition utilisée par le calcul, depuis une ligne de la table ou une copie de mois clos.
     *
     * @param array<string, mixed> $row
     * @return Definition
     */
    public static function definition(array $row): array
    {
        $rules = $row['rules'] ?? '';

        return [
            'name'          => (string) ($row['name'] ?? ''),
            'fallback'      => (string) ($row['fallback'] ?? ''),
            'default_value' => (string) ($row['default_value'] ?? ''),
            'rules'         => VirtualTagMath::decode(
                is_array($rules) ? (string) json_encode($rules) : (string) $rules
            ),
        ];
    }

    public function prepareInputForAdd($input)
    {
        return $this->validate($input);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input);
    }

    /**
     * Valeurs nettoyées et complètes ; un champ absent garde sa valeur. Sert aussi à l'aperçu, qui
     * n'enregistre rien. Les règles viennent du formulaire (« rows »).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    public function validate(array $input): array|false
    {
        $old = $this->isNewItem() ? [] : $this->fields;
        $text = static fn (string $key): string => is_scalar($input[$key] ?? null)
            ? (string) $input[$key]
            : (string) ($old[$key] ?? '');
        $clean = isset($input['id']) ? ['id' => (int) $input['id']] : [];
        $clean['entities_id'] = (int) $text('entities_id');
        $clean['is_recursive'] = (int) $text('is_recursive') === 1 ? 1 : 0;
        if (!$this->reachesOnlyAllowedEntities($clean)) {
            return $this->refuse($clean['is_recursive'] === 1
                ? __('You need access to the child entities to apply a virtual tag to them.', 'finops')
                : __('Choose an entity you have access to.', 'finops'));
        }
        $clean['name'] = TagPolicy::parseList(mb_scrub($text('name')))[0] ?? '';
        if ($clean['name'] === '' || str_contains($clean['name'], '=')) {
            return $this->refuse(__('Give the tag a name, without the = sign (for example team).', 'finops'));
        }
        $same = [
            'entities_id' => $clean['entities_id'],
            'name'        => $clean['name'],
            'NOT'         => ['id' => (int) ($old['id'] ?? 0)],
        ];
        if (countElementsInTable(self::getTable(), $same) > 0) {
            return $this->refuse(__('This entity already has a virtual tag with this name.', 'finops'));
        }
        if (array_key_exists('rows', $input)) {
            $parsed = VirtualTagMath::parse(VirtualTagMath::rows($input['rows']));
            if ($parsed['error'] !== '') {
                return $this->refuse(self::errorLabel($parsed['error'], $parsed['line']));
            }
            $clean['rules'] = (string) json_encode($parsed['rules'], JSON_UNESCAPED_UNICODE);
        } elseif ($old === []) {
            return $this->refuse(self::errorLabel(VirtualTagMath::E_NO_RULE, 0));
        } else {
            $clean['rules'] = (string) $old['rules'];
        }
        $fallback = $text('fallback');
        $clean['fallback'] = in_array($fallback, VirtualTagMath::FALLBACKS, true)
            ? $fallback
            : VirtualTagMath::FALLBACK_NONE;
        $clean['default_value'] = $clean['fallback'] === VirtualTagMath::FALLBACK_DEFAULT
            ? CsvCostParser::clean(mb_scrub($text('default_value')), CsvCostParser::MAX_TAG_LENGTH)
            : '';
        if ($clean['fallback'] === VirtualTagMath::FALLBACK_DEFAULT && $clean['default_value'] === '') {
            return $this->refuse(__('Give the default value.', 'finops'));
        }
        $clean['is_active'] = ($input['is_active'] ?? $old['is_active'] ?? 1) ? 1 : 0;
        $clean['comment'] = mb_substr(trim(mb_scrub($text('comment'))), 0, 2000);

        return $clean;
    }

    private function refuse(string $message): false
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        return false;
    }

    /**
     * Étiquettes virtuelles des entités de la session (récursives des entités parentes comprises).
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
     * Une étiquette présentée pour les gabarits.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $definition = self::definition($row);

        return [
            'id'             => (int) ($row['id'] ?? 0),
            'entities_id'    => (int) $row['entities_id'],
            'entity'         => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
            'is_recursive'   => !empty($row['is_recursive']),
            'is_active'      => !empty($row['is_active']),
            'comment'        => (string) ($row['comment'] ?? ''),
            'fallback_label' => self::fallbackLabels()[$definition['fallback']] ?? '',
            'rows'           => VirtualTagMath::toRows($definition['rules']),
        ] + $definition;
    }

    /**
     * Valeurs proposées à la saisie : celles des coûts des entités de la session, groupes et lieux
     * visibles. Une valeur absente de la liste peut être tapée.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function choices(): array
    {
        global $DB;

        $labels = self::fieldLabels();
        $lines = CostTables::LINES;
        $sources = [];
        foreach (['provider', 'account', 'service', VirtualTagMath::FIELD_REGION] as $column) {
            $sources[$column] = [$lines, $column, false];
        }
        $sources[VirtualTagMath::FIELD_ASSET_GROUP] = [Group::getTable(), 'completename', true];
        $sources[VirtualTagMath::FIELD_ASSET_LOCATION] = [Location::getTable(), 'completename', true];
        $choices = [];
        foreach ($sources as $field => [$table, $column, $recursive]) {
            $iterator = $DB->request([
                'SELECT'   => $column,
                'DISTINCT' => true,
                'FROM'     => $table,
                'WHERE'    => [
                    ['NOT' => [$column => '']],
                    (new DbUtils())->getEntitiesRestrictCriteria($table, '', '', $recursive),
                ],
                'ORDER'    => $column,
                'LIMIT'    => self::MAX_CHOICES,
            ]);
            foreach ($iterator as $row) {
                $choices[] = ['value' => (string) $row[$column], 'label' => $labels[$field]];
            }
        }

        return $choices;
    }
}
