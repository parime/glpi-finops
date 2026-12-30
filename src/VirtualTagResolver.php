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

use Generator;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\VirtualTagTables;
use Group;
use Group_Item;
use Location;

/**
 * Applique les étiquettes virtuelles (issue #168) aux coûts pendant leur lecture : la répartition, les
 * budgets, l'export comptable et la conformité lisent alors l'étiquette virtuelle comme une étiquette
 * du fournisseur. Rien n'est écrit sur les lignes de coût, et un montant n'est ni ajouté ni retiré.
 *
 * - Portée : une étiquette vaut pour son entité, et pour ses filles si elle est récursive. À nom
 *   égal, la plus proche de l'entité du coût l'emporte. Cela ne dépend pas de la personne qui lit.
 * - Mois clos : les règles gardées à la clôture (freeze()) ; sans copie, aucune étiquette virtuelle.
 * - Rapidité : tout est chargé en quelques requêtes, puis calculé en mémoire par groupe de lignes.
 *
 * @phpstan-import-type Definition from VirtualTagMath
 */
final class VirtualTagResolver
{
    /** Identifiant rendu par resolve() pour l'étiquette en aperçu. */
    public const CANDIDATE = -1;

    private const CHUNK = 500;

    /** @var list<array{id: int, entity: int, recursive: bool, depth: int, definition: Definition}> */
    private array $live = [];
    /** @var array<int, array<string, array{id: int, definition: Definition}>> Par entité, puis par nom. */
    private array $effective = [];
    /** @var array<string, true> Mois clos (« entité|mois »). */
    private array $closed = [];
    /** @var array<string, array{tags: array<string, Definition>, assets: array<string, mixed>}> */
    private array $frozen = [];
    /** @var array<string, array<string, list<string>>>|null */
    private ?array $assets = null;

    /**
     * @param list<string>|null $names Étiquettes lues par l'appelant, en minuscules (null : toutes).
     */
    private function __construct(private readonly ?array $names)
    {
    }

    /**
     * Pour des lignes de coût d'une période (mois AAAA-MM), limité aux étiquettes lues par l'appelant.
     *
     * @param list<string> $names
     */
    public static function forPeriod(array $names, string $from, string $to): self
    {
        $resolver = new self(self::lower($names));
        if ($resolver->names === []) {
            return $resolver;
        }
        $resolver->loadLive();
        $resolver->loadFrozen($from, $to);

        return $resolver;
    }

    /**
     * Pour des ressources (sans mois) : règles en cours.
     *
     * @param list<string> $names
     */
    public static function forResources(array $names): self
    {
        $resolver = new self(self::lower($names));
        if ($resolver->names !== []) {
            $resolver->loadLive();
        }

        return $resolver;
    }

    /**
     * Avec une étiquette pas encore enregistrée (aperçu), à la place de celle de même identifiant.
     *
     * @param array<string, mixed> $row Ligne de la table des étiquettes ; id 0 pour une nouvelle.
     */
    public static function withCandidate(array $row, string $from, string $to): self
    {
        $resolver = new self(self::lower([(string) $row['name']]));
        $resolver->loadLive((int) ($row['id'] ?? 0));
        $resolver->live[] = self::entry(['id' => self::CANDIDATE] + $row);
        $resolver->loadFrozen($from, $to);

        return $resolver;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function lower(array $names): array
    {
        $names = array_map(static fn (string $name): string => mb_strtolower(trim($name)), $names);

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    private function reads(string $name): bool
    {
        return $this->names === null || in_array(mb_strtolower($name), $this->names, true);
    }

    private function loadLive(int $except = 0): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => VirtualTagTables::TAGS, 'WHERE' => ['is_active' => 1]]) as $row) {
            if ((int) $row['id'] !== $except && $this->reads((string) $row['name'])) {
                $this->live[] = self::entry($row);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, entity: int, recursive: bool, depth: int, definition: Definition}
     */
    private static function entry(array $row): array
    {
        $entity = (int) $row['entities_id'];

        return [
            'id'         => (int) $row['id'],
            'entity'     => $entity,
            'recursive'  => (int) $row['is_recursive'] === 1,
            'depth'      => count(getAncestorsOf('glpi_entities', $entity)),
            'definition' => VirtualTag::definition($row),
        ];
    }

    private function loadFrozen(string $from, string $to): void
    {
        global $DB;

        $period = [['usage_month' => ['>=', $from]], ['usage_month' => ['<=', $to]]];
        $relevant = false;
        foreach ($DB->request(['FROM' => VirtualTagTables::FROZEN, 'WHERE' => $period]) as $row) {
            $content = json_decode((string) $row['content'], true);
            $tags = [];
            foreach (is_array($content['tags'] ?? null) ? $content['tags'] : [] as $tag) {
                $definition = VirtualTag::definition(is_array($tag) ? $tag : []);
                if ($definition['name'] !== '' && $this->reads($definition['name'])) {
                    $tags[mb_strtolower($definition['name'])] = $definition;
                    $relevant = true;
                }
            }
            $this->frozen[$row['entities_id'] . '|' . $row['usage_month']] = [
                'tags'   => $tags,
                'assets' => is_array($content['assets'] ?? null) ? $content['assets'] : [],
            ];
        }
        if (!$relevant && $this->live === []) {
            return;
        }
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'usage_month'],
            'FROM'   => AccountingExportTables::CLOSED_MONTHS,
            'WHERE'  => $period,
        ]);
        foreach ($iterator as $row) {
            $this->closed[$row['entities_id'] . '|' . $row['usage_month']] = true;
        }
    }

    /**
     * Étiquettes à appliquer, en cours et gardées à la clôture.
     *
     * @return list<Definition>
     */
    private function definitions(): array
    {
        $definitions = array_column($this->live, 'definition');
        foreach ($this->frozen as $freeze) {
            array_push($definitions, ...array_values($freeze['tags']));
        }

        return $definitions;
    }

    /** Faux : aucune étiquette virtuelle ne concerne cette lecture, qui reste inchangée. */
    public function isActive(): bool
    {
        return $this->definitions() !== [];
    }

    /**
     * Colonnes des lignes de coût à lire et à regrouper en plus de celles de l'appelant.
     *
     * @param list<string> $own
     * @return list<string>
     */
    public function columns(array $own): array
    {
        $definitions = $this->definitions();
        if ($definitions === []) {
            return $own;
        }
        $columns = [...$own, 'entities_id', 'provider', 'account', 'service', 'tags'];
        if ($this->closed !== []) {
            $columns[] = 'usage_month';
        }
        $needs = [
            'region'   => [VirtualTagMath::FIELD_REGION],
            'resource' => [VirtualTagMath::FIELD_RESOURCE, ...VirtualTagMath::ASSET_FIELDS],
        ];
        foreach ($needs as $column => $fields) {
            foreach ($definitions as $definition) {
                if (VirtualTagMath::uses($definition, $fields)) {
                    $columns[] = $column;
                    break;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * Lignes où les étiquettes virtuelles remplacent, en mémoire, celles du fournisseur de même nom.
     *
     * @param iterable<array<string, mixed>> $lines
     * @return Generator<int, array<string, mixed>>
     */
    public function apply(iterable $lines): Generator
    {
        $active = $this->isActive();
        foreach ($lines as $line) {
            yield $active ? $this->applyTo($line) : $line;
        }
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function applyTo(array $line): array
    {
        $results = $this->resolve($line);
        if ($results === []) {
            return $line;
        }
        $tags = TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null);
        foreach ($results as $result) {
            $tags = VirtualTagMath::replace($tags, $result['name'], $result['value']);
        }
        $line['tags'] = $tags === [] ? '' : (string) json_encode($tags, JSON_UNESCAPED_UNICODE);

        return $line;
    }

    /**
     * Valeur de chaque étiquette virtuelle pour une ligne. Les conditions lisent toujours les
     * étiquettes du fournisseur, jamais une autre étiquette virtuelle.
     *
     * @param array<string, mixed> $line
     * @return list<array{id: int, name: string, value: string, source: int|string}>
     */
    public function resolve(array $line): array
    {
        $entity = (int) $line['entities_id'];
        $month = $entity . '|' . ($line['usage_month'] ?? '');
        $frozen = isset($this->closed[$month]);
        $entries = $frozen
            ? array_map(
                static fn (array $definition): array => ['id' => 0, 'definition' => $definition],
                $this->frozen[$month]['tags'] ?? []
            )
            : $this->effective($entity);
        if ($entries === []) {
            return [];
        }
        $tags = TagPolicy::decode(isset($line['tags']) ? (string) $line['tags'] : null);
        $results = [];
        foreach ($entries as $entry) {
            $asset = [];
            if (VirtualTagMath::uses($entry['definition'], VirtualTagMath::ASSET_FIELDS)) {
                $key = self::assetKey($entity, (string) $line['provider'], (string) ($line['resource'] ?? ''));
                $asset = $frozen
                    ? ($this->frozen[$month]['assets'][$key] ?? [])
                    : (($this->assets ??= self::loadAssets())[$key] ?? []);
            }
            $results[] = ['id' => $entry['id'], 'name' => $entry['definition']['name']]
                + VirtualTagMath::resolve($entry['definition'], $line, $tags, $asset);
        }

        return $results;
    }

    /** Le mois est-il clos dans l'entité ? */
    public function isClosed(int $entity, string $month): bool
    {
        return isset($this->closed[$entity . '|' . $month]);
    }

    /**
     * Étiquettes en cours d'une entité : les siennes, puis celles, récursives, des entités parentes.
     *
     * @return array<string, array{id: int, definition: Definition}>
     */
    private function effective(int $entity): array
    {
        if (isset($this->effective[$entity])) {
            return $this->effective[$entity];
        }
        $parents = getAncestorsOf('glpi_entities', $entity);
        $found = [];
        $depths = [];
        foreach ($this->live as $entry) {
            $own = $entry['entity'] === $entity;
            if (!$own && !($entry['recursive'] && in_array($entry['entity'], array_map('intval', $parents), true))) {
                continue;
            }
            $name = mb_strtolower($entry['definition']['name']);
            $depth = $own ? PHP_INT_MAX : $entry['depth'];
            if (!isset($depths[$name]) || $depth > $depths[$name]) {
                $depths[$name] = $depth;
                $found[$name] = ['id' => $entry['id'], 'definition' => $entry['definition']];
            }
        }

        return $this->effective[$entity] = $found;
    }

    private static function assetKey(int $entity, string $provider, string $resource): string
    {
        return $entity . "\x1F" . $provider . "\x1F" . mb_strtolower($resource);
    }

    /**
     * Nom, groupes et lieu de l'actif rattaché à chaque ressource, en quelques requêtes.
     *
     * @param list<int>|null $entities
     * @return array<string, array<string, list<string>>>
     */
    private static function loadAssets(?array $entities = null): array
    {
        global $DB;

        $items = [];
        $iterator = $DB->request([
            'SELECT' => ['entities_id', 'provider', 'resource', 'itemtype', 'items_id'],
            'FROM'   => CostTables::RESOURCES,
            'WHERE'  => [['items_id' => ['>', 0]], 'itemtype' => Resource::ASSET_TYPES]
                + ($entities === null ? [] : ['entities_id' => $entities]),
        ]);
        foreach ($iterator as $row) {
            $items[(string) $row['itemtype']][(int) $row['items_id']][] = self::assetKey(
                (int) $row['entities_id'],
                (string) $row['provider'],
                (string) $row['resource']
            );
        }
        $assets = [];
        foreach ($items as $itemtype => $keysById) {
            foreach (array_chunk(array_keys($keysById), self::CHUNK) as $ids) {
                foreach (self::describe($itemtype, $ids) as $id => $fields) {
                    $assets += array_fill_keys($keysById[$id], $fields);
                }
            }
        }

        return $assets;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, list<string>>>
     */
    private static function describe(string $itemtype, array $ids): array
    {
        global $DB;

        $table = getTableForItemType($itemtype);
        $locations = Location::getTable();
        $fields = [];
        $iterator = $DB->request([
            'SELECT'    => [$table . '.id', $table . '.name', $locations . '.completename AS location'],
            'FROM'      => $table,
            'LEFT JOIN' => [$locations => ['ON' => [$table => 'locations_id', $locations => 'id']]],
            'WHERE'     => [$table . '.id' => $ids],
        ]);
        foreach ($iterator as $row) {
            $fields[(int) $row['id']] = [
                VirtualTagMath::FIELD_ASSET          => [(string) $row['name']],
                VirtualTagMath::FIELD_ASSET_LOCATION => [(string) $row['location']],
                VirtualTagMath::FIELD_ASSET_GROUP    => [],
            ];
        }
        $links = Group_Item::getTable();
        $groups = Group::getTable();
        $iterator = $DB->request([
            'SELECT'     => [$links . '.items_id', $groups . '.completename'],
            'FROM'       => $links,
            'INNER JOIN' => [$groups => ['ON' => [$links => 'groups_id', $groups => 'id']]],
            'WHERE'      => [
                $links . '.itemtype' => $itemtype,
                $links . '.items_id' => $ids,
                $links . '.type'     => Group_Item::GROUP_TYPE_NORMAL,
            ],
        ]);
        foreach ($iterator as $row) {
            if (isset($fields[(int) $row['items_id']])) {
                $fields[(int) $row['items_id']][VirtualTagMath::FIELD_ASSET_GROUP][] = (string) $row['completename'];
            }
        }

        return $fields;
    }

    /**
     * Garde les règles en cours, et les actifs qu'elles lisent, pour un mois que l'on clôt.
     *
     * @param list<int> $entities
     */
    public static function freeze(array $entities, string $month, string $now): void
    {
        global $DB;

        self::release($entities, $month);
        $resolver = new self(null);
        $resolver->loadLive();
        foreach ($entities as $entity) {
            $definitions = array_column($resolver->effective($entity), 'definition');
            if ($definitions === []) {
                continue;
            }
            $assets = [];
            foreach ($definitions as $definition) {
                if (VirtualTagMath::uses($definition, VirtualTagMath::ASSET_FIELDS)) {
                    $assets = self::loadAssets([$entity]);
                    break;
                }
            }
            $DB->insert(VirtualTagTables::FROZEN, [
                'entities_id'   => $entity,
                'usage_month'   => $month,
                'content'       => (string) json_encode(
                    ['tags' => $definitions, 'assets' => $assets],
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                ),
                'date_creation' => $now,
            ]);
        }
    }

    /**
     * Mois rouvert : les règles en cours s'appliquent de nouveau.
     *
     * @param list<int> $entities
     */
    public static function release(array $entities, string $month): void
    {
        global $DB;

        if ($entities !== []) {
            $DB->delete(VirtualTagTables::FROZEN, ['entities_id' => $entities, 'usage_month' => $month]);
        }
    }

    /**
     * Période découpée pour des coûts sans mois (coûts du support) : chaque mois clos à part, avec
     * son mois ; les autres mois ensemble, avec un mois vide (règles en cours).
     *
     * @return list<array{from: string, to: string, month: string}>
     */
    public function segments(string $from, string $to): array
    {
        $months = [];
        foreach (array_keys($this->closed) as $key) {
            $months[explode('|', $key)[1]] = true;
        }
        ksort($months);
        $segments = [];
        foreach (array_map('strval', array_keys($months)) as $month) {
            if ($month > $from) {
                $segments[] = ['from' => $from, 'to' => self::shift($month, '-1 month'), 'month' => ''];
            }
            $segments[] = ['from' => $month, 'to' => $month, 'month' => $month];
            $from = self::shift($month, '+1 month');
        }
        if ($from <= $to) {
            $segments[] = ['from' => $from, 'to' => $to, 'month' => ''];
        }

        return $segments;
    }

    private static function shift(string $month, string $by): string
    {
        return (new \DateTimeImmutable($month . '-01'))->modify($by)->format('Y-m');
    }
}
