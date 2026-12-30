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

use CommonDBTM;
use Plugin;

/**
 * Lecture de GRC Manager (issue #14) : niveau de criticité et risques d'un fournisseur, processus métier
 * et leurs dépendances. Rien n'y est écrit et ses tables ne sont pas lues directement : seules ses
 * classes le sont, avec ses propres droits (canView() du registre, can() sur chaque objet).
 *
 * GRC Manager est facultatif : absent, inactif ou trop ancien pour une donnée, celle-ci est vide.
 */
final class GrcBridge
{
    public const PLUGIN = 'grcmanager';
    /** Processus présentés au plus. */
    public const MAX_PROCESSES = 200;

    /** Classes de GRC Manager, et méthodes propres qu'elles doivent avoir. */
    public const CLASSES = [
        'process'    => 'GlpiPlugin\Grcmanager\BusinessProcess',
        'dependency' => 'GlpiPlugin\Grcmanager\BusinessProcessItem',
        'risk'       => 'GlpiPlugin\Grcmanager\SupplierRisk',
        'tier'       => 'GlpiPlugin\Grcmanager\SupplierCriticality',
    ];
    private const METHODS = [
        'process'    => ['canView', 'getDurationOptions'],
        'dependency' => ['getForProcess'],
        'risk'       => ['canView', 'getRiskLevels'],
        'tier'       => ['canView', 'tierOf', 'tierInfos'],
    ];

    /**
     * @param array<string, string> $classes Remplacées dans les tests seulement.
     */
    public function __construct(
        private readonly ?bool $active = null,
        private readonly array $classes = self::CLASSES
    ) {
    }

    public function isActive(): bool
    {
        return $this->active ?? Plugin::isPluginActive(self::PLUGIN);
    }

    public function canReadProcesses(): bool
    {
        return $this->supports('dependency') && $this->canView('process');
    }

    public function canReadSuppliers(): bool
    {
        return $this->canView('tier') || $this->canView('risk');
    }

    /**
     * Criticité et risques ouverts de fournisseurs de GLPI que la session peut lire (à vérifier avant).
     *
     * @param list<int> $supplierIds
     * @return array<int, array{tier: string, tier_level: string, risks: int, risk: string, risk_level: string}>
     */
    public function suppliers(array $supplierIds): array
    {
        $tiers = $this->canView('tier');
        $risks = $this->canView('risk');
        $out = [];
        foreach ($tiers || $risks ? $supplierIds : [] as $id) {
            $out[$id] = ($tiers ? $this->tier($id) : ['tier' => '', 'tier_level' => ''])
                + ($risks ? $this->risks($id) : ['risks' => 0, 'risk' => '', 'risk_level' => '']);
        }

        return $out;
    }

    /**
     * Processus métier que la session peut lire dans GRC Manager, avec les éléments dont ils dépendent.
     * Un élément n'est ici qu'un type et un identifiant : c'est à l'appelant de vérifier qu'il est lisible.
     *
     * @return array<int, array{name: string, url: string, rto: string,
     *     items: list<array{itemtype: string, items_id: int}>}>
     */
    public function processes(): array
    {
        if (!$this->canReadProcesses()) {
            return [];
        }
        $class = $this->classes['process'];
        $dependency = $this->classes['dependency'];
        $durations = $class::getDurationOptions();
        $processes = [];
        foreach ($this->readable('process', [], ['name ASC', 'id ASC']) as $id => $process) {
            $items = [];
            foreach ($dependency::getForProcess($id) as $link) {
                $items[] = ['itemtype' => (string) $link['itemtype'], 'items_id' => (int) $link['items_id']];
            }
            $processes[$id] = LinkedItem::present($process) + [
                'rto'   => (string) ($durations[(int) ($process->fields['rto_hours'] ?? 0)] ?? ''),
                'items' => $items,
            ];
            if (count($processes) === self::MAX_PROCESSES) {
                break;
            }
        }

        return $processes;
    }

    /**
     * Processus métier lisibles qui dépendent directement d'éléments d'un type.
     *
     * @param list<int> $ids Éléments que la session peut lire (à vérifier avant).
     * @return array<int, list<array{name: string, url: string, rto: string}>> Par élément.
     */
    public function processesOf(string $itemtype, array $ids): array
    {
        if ($ids === [] || !$this->canReadProcesses()) {
            return [];
        }
        $class = $this->classes['dependency'];
        $finder = new $class();
        $where = ['itemtype' => $itemtype, 'items_id' => $ids];
        $elements = [];
        foreach ($finder instanceof CommonDBTM ? $finder->find($where) : [] as $link) {
            $elements[(int) $link['plugin_grcmanager_businessprocesses_id']][] = (int) $link['items_id'];
        }
        $durations = $this->classes['process']::getDurationOptions();
        $processes = [];
        $where = ['id' => array_keys($elements)];
        $found = $elements === [] ? [] : $this->readable('process', $where, ['name ASC', 'id ASC']);
        foreach ($found as $id => $process) {
            $row = LinkedItem::present($process) + [
                'rto' => (string) ($durations[(int) ($process->fields['rto_hours'] ?? 0)] ?? ''),
            ];
            foreach (array_unique($elements[$id]) as $element) {
                $processes[$element][] = $row;
            }
        }

        return $processes;
    }

    /**
     * @return array{tier: string, tier_level: string}
     */
    private function tier(int $suppliersId): array
    {
        $class = $this->classes['tier'];
        $tier = (string) $class::tierOf($suppliersId);

        return ['tier' => (string) ($class::tierInfos()[$tier]['label'] ?? ''), 'tier_level' => $tier];
    }

    /**
     * Risques non clos du fournisseur que la session peut lire, et le plus haut de leurs niveaux.
     *
     * @return array{risks: int, risk: string, risk_level: string}
     */
    private function risks(int $suppliersId): array
    {
        $class = $this->classes['risk'];
        // Du plus faible au plus élevé.
        $levels = $class::getRiskLevels();
        $order = array_keys($levels);
        $count = 0;
        $highest = -1;
        foreach ($this->readable('risk', ['suppliers_id' => $suppliersId]) as $risk) {
            if (($risk->fields['status'] ?? '') !== 'closed') {
                $count++;
                $rank = array_search($risk->fields['risk_level'] ?? '', $order, true);
                $highest = max($highest, $rank === false ? -1 : (int) $rank);
            }
        }
        $level = (string) ($order[$highest] ?? '');

        return ['risks' => $count, 'risk' => (string) ($levels[$level] ?? ''), 'risk_level' => $level];
    }

    /**
     * Objets de GRC Manager que la session peut lire, un par un.
     *
     * @param array<string, mixed> $criteria
     * @param list<string> $order
     * @return iterable<int, CommonDBTM>
     */
    private function readable(string $key, array $criteria, array $order = []): iterable
    {
        $class = $this->classes[$key];
        $finder = new $class();
        foreach ($finder instanceof CommonDBTM ? $finder->find($criteria, $order) : [] as $row) {
            $id = (int) $row['id'];
            $item = new $class();
            if ($item instanceof CommonDBTM && $id > 0) {
                // Déjà lu : can() ne relit pas chaque objet en base.
                $item->getFromResultSet($row);
                if ($item->can($id, READ)) {
                    yield $id => $item;
                }
            }
        }
    }

    private function canView(string $key): bool
    {
        $class = $this->classes[$key];

        return $this->supports($key) && (bool) $class::canView();
    }

    private function supports(string $key): bool
    {
        $class = $this->classes[$key];
        if (!$this->isActive() || !class_exists($class)) {
            return false;
        }
        foreach (self::METHODS[$key] as $method) {
            if (!is_callable([$class, $method])) {
                return false;
            }
        }

        return true;
    }
}
