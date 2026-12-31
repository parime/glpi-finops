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

use Entity;
use GLPIKey;
use GlpiPlugin\Finops\CostAnomaly;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\AnomalyTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\OutscaleTables;
use GlpiPlugin\Finops\Outscale\OutscaleException;
use GlpiPlugin\Finops\OutscaleAccount;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\Source\OutscaleSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use GlpiPlugin\Finops\Tests\Fake\FakeOutscale;
use PHPUnit\Framework\TestCase;

final class OutscaleAccountTest extends TestCase
{
    private const NAME = 'finops-test-outscale';
    private const TODAY = '2026-09-04';

    protected function tearDown(): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => self::NAME]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['provider' => 'outscale']);
        $DB->delete(OutscaleTables::ACCOUNTS, ['name' => self::NAME]);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(): array
    {
        return ['name' => self::NAME, 'entities_id' => 0, 'region' => 'eu-west-2', 'months' => 1,
            'access_key_id' => FakeOutscale::ACCESS_KEY, 'secret_key' => FakeOutscale::SECRET];
    }

    private function account(int $entity = 0): OutscaleAccount
    {
        $account = new OutscaleAccount();
        $id = (int) $account->add(['entities_id' => $entity] + self::input());
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    /**
     * @return array<string, array{0: string, 1: string}> Service => montant et jour.
     */
    private function lines(): array
    {
        global $DB;

        $lines = [];
        foreach ($DB->request(['FROM' => CostTables::LINES, 'WHERE' => ['provider' => 'outscale']]) as $row) {
            $this->assertSame('EUR', $row['currency']);
            $lines[(string) $row['service']] = [(string) $row['cost'], (string) $row['usage_date']];
        }
        ksort($lines);

        return $lines;
    }

    public function testTheKeysAreEncryptedDeclaredAndNeverListed(): void
    {
        $account = $this->account();
        $listed = array_column(OutscaleAccount::listing(), null, 'id')[$account->getID()];
        $this->assertTrue($listed['keys_set']);
        $this->assertSame(['eu-west-2', ''], [$listed['region'], $listed['failure']]);
        $clear = ['access_key_id' => FakeOutscale::ACCESS_KEY, 'secret_key' => FakeOutscale::SECRET];
        foreach ($clear as $field => $value) {
            $this->assertNotSame($value, $account->fields[$field]);
            $this->assertSame($value, (new GLPIKey())->decrypt($account->fields[$field]));
            $this->assertContains(OutscaleTables::ACCOUNTS . '.' . $field, (new GLPIKey())->getFields());
            $this->assertArrayNotHasKey($field, $listed);
        }
    }

    public function testAnAccountOfAnotherEntityIsNeitherListedNorReadable(): void
    {
        $entity = new Entity();
        $id = (int) $entity->add(['name' => self::NAME . '-' . bin2hex(random_bytes(4)), 'entities_id' => 0]);
        $this->assertGreaterThan(0, $id);
        $keys = ['glpiactiveentities', 'glpiactiveentities_string', 'glpiactive_entity',
            'glpishowallentities'];
        $session = array_intersect_key($_SESSION, array_flip($keys));
        $here = $this->account();
        $_SESSION['glpiactiveentities'][$id] = $id;
        $_SESSION['glpiactiveentities_string'] = implode(',', $_SESSION['glpiactiveentities']);
        $there = $this->account($id);
        try {
            $_SESSION['glpiactiveentities'] = [0 => 0];
            $_SESSION['glpiactiveentities_string'] = '0';
            $_SESSION['glpiactive_entity'] = 0;
            $_SESSION['glpishowallentities'] = 0;
            $listed = array_column(OutscaleAccount::listing(), 'id');
            $this->assertContains((int) $here->getID(), $listed);
            $this->assertNotContains((int) $there->getID(), $listed);
            $this->assertTrue($here->can($here->getID(), READ));
            foreach ([READ, UPDATE, PURGE] as $right) {
                $this->assertFalse($there->can($there->getID(), $right));
            }
        } finally {
            $_SESSION = $session + $_SESSION;
            $entity->delete(['id' => $id], true);
        }
    }

    public function testTheSavedKeysStayWithTheirRegion(): void
    {
        $account = $this->account();
        $id = (int) $account->getID();
        $same = ['id' => $id, 'region' => 'eu-west-2', 'access_key_id' => '', 'secret_key' => '', 'months' => 99,
            'linked_accounts' => '1'];
        $this->assertTrue($account->update($same));
        $account->getFromDB($id);
        $this->assertSame(OutscaleAccount::MAX_MONTHS, (int) $account->fields['months']);
        $this->assertSame(1, (int) $account->fields['linked_accounts']);
        $this->assertSame(FakeOutscale::SECRET, (new GLPIKey())->decrypt($account->fields['secret_key']));

        $other = ['id' => $id, 'region' => 'cloudgouv-eu-west-1'];
        $this->assertFalse($account->update($other));
        $this->assertFalse($account->update($other + ['secret_key' => FakeOutscale::SECRET]));
        $this->assertTrue($account->update($other + self::input()));
        $this->assertArrayHasKey('cloudgouv-eu-west-1', OutscaleAccount::regions());
    }

    public function testInvalidInputIsRefused(): void
    {
        $refused = [['name' => ' '], ['region' => 'ailleurs.exemple'], ['region' => ''], ['secret_key' => ''],
            ['access_key_id' => ''], ['access_key_id' => 'trop court'], ['secret_key' => 'avec des espaces dedans']];
        foreach ($refused as $bad) {
            $this->assertFalse((new OutscaleAccount())->add($bad + self::input()), (string) json_encode($bad));
        }
    }

    public function testReadImportsOnceCorrectsTheCurrentMonthAndKeepsAClosedOne(): void
    {
        global $DB;

        $account = $this->account();
        $result = $account->readCosts(new FakeOutscale(), self::TODAY);
        $this->assertSame([true, 2, 0, 0, 1], [
            $result['ok'], $result['created'], $result['known'], $result['corrected'], $result['rejected'],
        ]);
        $this->assertSame(
            ['TinaOS-FCU' => ['10.500000', '2026-09-03'], 'TinaOS-OSU' => ['1.250000', '2026-09-03']],
            $this->lines()
        );
        $this->assertSame(1, countElementsInTable(CostTables::RESOURCES, ['resource' => FakeOutscale::VM]));

        $later = new FakeOutscale();
        $later->price = 30;
        $again = $account->readCosts($later, '2026-09-10');
        $this->assertSame([0, 2, 1], [$again['created'], $again['known'], $again['corrected']]);
        $corrected = ['TinaOS-FCU' => ['30.000000', '2026-09-09']];
        $this->assertSame($corrected['TinaOS-FCU'], $this->lines()['TinaOS-FCU']);
        $this->assertGreaterThan(
            strlen(OutscaleAccount::readSummary(['rejected' => 0] + $again)),
            strlen(OutscaleAccount::readSummary($again))
        );

        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $this->assertSame(0, $account->readCosts(new FakeOutscale(), self::TODAY)['corrected']);
        $this->assertSame('30.000000', $this->lines()['TinaOS-FCU'][0]);
    }

    public function testMonthlyTotalsAreNeverAnomalies(): void
    {
        $account = $this->account();
        $account->update(['id' => $account->getID(), 'months' => 3]);
        $account->getFromDB((int) $account->getID());
        $api = new FakeOutscale();
        $api->price = 900;
        $account->readCosts($api, self::TODAY);
        CostAnomaly::detect(self::TODAY);
        $this->assertSame(0, countElementsInTable(AnomalyTables::ANOMALIES, ['provider' => 'outscale']));
    }

    public function testAFailedReadWritesNothingAndKeepsTheLastSuccess(): void
    {
        $account = $this->account();
        $broken = new FakeOutscale();
        $broken->currency = null;
        $this->assertFalse($account->readCosts($broken, self::TODAY)['ok']);
        $this->assertSame([], $this->lines());

        $account->readCosts(new FakeOutscale(), self::TODAY);
        $success = $account->fields['last_success'];
        $broken->status = 429;
        $account->readCosts($broken, self::TODAY);
        $account->getFromDB((int) $account->getID());
        $this->assertSame(OvhAccount::STATUS_ERROR, $account->fields['last_status']);
        $this->assertSame(OutscaleException::R_RATE, $account->fields['last_message']);
        $this->assertSame($success, $account->fields['last_success']);
        $listed = array_column(OutscaleAccount::listing(), null, 'id')[$account->getID()];
        $this->assertSame((new OutscaleException(OutscaleException::R_RATE))->label(), $listed['failure']);
    }

    public function testTheConnectionTestImportsNothing(): void
    {
        $account = $this->account();
        $api = new FakeOutscale();
        $this->assertTrue($account->testConnection($api)['ok']);
        $this->assertCount(1, $api->requests);
        $this->assertSame([], $this->lines());
        $refusing = new FakeOutscale();
        $refusing->status = 401;
        $result = $account->testConnection($refusing);
        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['message']);
    }

    public function testTheSourceIsDeclared(): void
    {
        $source = SourceRegistry::get('outscale-consumption');
        $this->assertInstanceOf(OutscaleSource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(OutscaleSource::KIND_API, $source->kind());
        $this->assertSame('OUTSCALE', $source->label());
        $this->assertNotSame('', $source->description());
        $this->assertSame(OutscaleAccount::getIcon(), $source->icon());
        $this->assertNotSame('', OutscaleAccount::getTypeName(1));
    }
}
