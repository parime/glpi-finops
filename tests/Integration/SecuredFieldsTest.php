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

namespace GlpiPlugin\Finops\Tests\Integration;

use CommonDBTM;
use GlpiPlugin\Finops\M365Tenant;
use GlpiPlugin\Finops\OpenCostCluster;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Colonnes chiffrées : absentes de l'API de GLPI et de la saisie que GLPI garde après un refus. Un nouvel objet
 * dont la table a une telle colonne, ou qui chiffre une valeur, doit la déclarer dans SECURED_FIELDS.
 */
final class SecuredFieldsTest extends TestCase
{
    private const COLUMN = '/token|secret|passw|credential'
        . '|(access|admin|service|application|consumer|api|private)_?key/';

    protected function tearDown(): void
    {
        unset($_SESSION['saveInput']);
    }

    /** @return array<class-string<CommonDBTM>, list<string>> objet => colonnes confidentielles */
    private static function types(): array
    {
        global $DB;

        $types = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/*.php') ?: [] as $path) {
            $class = 'GlpiPlugin\\Finops\\' . basename($path, '.php');
            if (
                !class_exists($class) || !is_subclass_of($class, CommonDBTM::class)
                || (new ReflectionClass($class))->isAbstract()
            ) {
                continue;
            }
            $table = $class::getTable();
            $columns = $DB->tableExists($table) ? array_keys($DB->listFields($table)) : [];
            $columns = array_values(preg_grep(self::COLUMN, $columns) ?: []);
            if ($columns !== [] || str_contains((string) file_get_contents($path), '->encrypt(')) {
                $types[$class] = $columns;
            }
        }

        return $types;
    }

    public function testSecuredColumnsStayOutOfTheApiAndOfTheKeptInput(): void
    {
        $types = self::types();
        self::assertGreaterThanOrEqual(10, count($types));
        foreach ($types as $class => $columns) {
            self::assertTrue(defined($class . '::SECURED_FIELDS'), $class);
            $columns = array_unique([...$columns, ...array_map(
                static fn (string $field): string => explode('.', $field)[1],
                (array) constant($class . '::SECURED_FIELDS')
            )]);
            $fields = ['name' => 'x'] + array_fill_keys($columns, 'valeur-' . 'fictive');
            $item = new $class();
            $item->input = $fields;
            (new ReflectionMethod($item, 'saveInput'))->invoke($item);
            self::assertSame(['name' => 'x'], $_SESSION['saveInput'][$class] ?? null, $class);
            self::assertSame($fields, $item->input, $class . ' : la saisie en cours reste entière');
            $class::unsetUndisclosedFields($fields);
            self::assertSame(['name' => 'x'], $fields, $class);
        }
    }

    public function testRefusedFormKeepsOnlyOrdinaryFields(): void
    {
        $secret = 'jeton-' . 'fictif';
        foreach ([OpenCostCluster::class => 'token', M365Tenant::class => 'client_secret'] as $class => $field) {
            $item = new $class();
            self::assertFalse($item->add(['add' => '1', 'name' => '', 'comment' => 'gardé', $field => $secret]));
            $kept = $_SESSION['saveInput'][$class] ?? [];
            self::assertSame('gardé', $kept['comment'] ?? null, $class);
            self::assertStringNotContainsString($secret, (string) json_encode($kept), $class);
        }
    }
}
