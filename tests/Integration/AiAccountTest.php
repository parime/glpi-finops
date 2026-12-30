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

use GLPIKey;
use GlpiPlugin\Finops\Ai\AiException;
use GlpiPlugin\Finops\Ai\HttpAiTransport;
use GlpiPlugin\Finops\AiAccount;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\AiTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\Source\AiProviderSource;
use GlpiPlugin\Finops\Source\SourceRegistry;
use GlpiPlugin\Finops\Tests\Fake\FakeAiApi;
use PHPUnit\Framework\TestCase;

final class AiAccountTest extends TestCase
{
    private const NAME = 'finops-test-ia';
    private const TODAY = '2026-09-04';

    protected function tearDown(): void
    {
        global $DB;

        foreach ($DB->request(['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => self::NAME]]) as $row) {
            (new CostImport())->delete(['id' => (int) $row['id']], true);
        }
        $DB->delete(CostTables::RESOURCES, ['account' => ['proj_fictif', 'wrkspc_fictif']]);
        $DB->delete(AiTables::ACCOUNTS, ['name' => self::NAME]);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    private function account(string $provider = 'openai'): AiAccount
    {
        $account = new AiAccount();
        $id = (int) $account->add([
            'name'        => self::NAME,
            'entities_id' => 0,
            'provider'    => $provider,
            'admin_key'   => FakeAiApi::SECRET,
            'months'      => 99,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($account->getFromDB($id));

        return $account;
    }

    /**
     * @return array<string, string> Service => coût des lignes importées.
     */
    private function costs(string $project = 'proj_fictif'): array
    {
        global $DB;

        $costs = [];
        foreach ($DB->request(['FROM' => CostTables::LINES, 'WHERE' => ['account' => $project]]) as $row) {
            $costs[(string) $row['service']] = (string) $row['cost'];
        }
        ksort($costs);

        return $costs;
    }

    public function testTheKeyIsEncryptedDeclaredAndNeverListed(): void
    {
        $account = $this->account();
        $this->assertNotSame(FakeAiApi::SECRET, $account->fields['admin_key']);
        $this->assertSame(FakeAiApi::SECRET, (new GLPIKey())->decrypt($account->fields['admin_key']));
        $this->assertSame(AiAccount::MAX_MONTHS, (int) $account->fields['months']);
        $this->assertContains(AiTables::ACCOUNTS . '.admin_key', (new GLPIKey())->getFields());

        $listed = array_values(array_filter(
            AiAccount::listing(),
            static fn (array $row): bool => (int) $row['id'] === (int) $account->getID()
        ));
        $this->assertCount(1, $listed);
        $this->assertTrue($listed[0]['keys_set']);
        $this->assertSame('OpenAI', $listed[0]['provider_label']);
        $dump = (string) json_encode($listed);
        $this->assertStringNotContainsString(FakeAiApi::SECRET, $dump);
        $this->assertStringNotContainsString((string) json_encode($account->fields['admin_key']), $dump);
    }

    public function testTheSavedKeyStaysWithItsProvider(): void
    {
        $account = $this->account();
        $id = (int) $account->getID();
        $this->assertTrue($account->update(['id' => $id, 'provider' => 'openai', 'admin_key' => '', 'months' => 2]));
        $account->getFromDB($id);
        $this->assertSame(FakeAiApi::SECRET, (new GLPIKey())->decrypt($account->fields['admin_key']));

        $this->assertFalse($account->update(['id' => $id, 'provider' => 'anthropic']));
        $this->assertTrue($account->update([
            'id' => $id, 'provider' => 'anthropic', 'admin_key' => FakeAiApi::SECRET . '-b',
        ]));
        $account->getFromDB($id);
        $this->assertSame('anthropic', $account->fields['provider']);
    }

    public function testInvalidInputIsRefused(): void
    {
        $base = ['name' => self::NAME, 'provider' => 'openai', 'admin_key' => FakeAiApi::SECRET];
        $refused = [
            ['name' => ' '], ['provider' => 'autre'], ['admin_key' => ''], ['admin_key' => 'mauvaise cle; drop table'],
        ];
        foreach ($refused as $bad) {
            $this->assertFalse((new AiAccount())->add($bad + $base), (string) json_encode($bad));
        }
    }

    public function testReadImportsOnceAndCorrectsRevisedAmounts(): void
    {
        global $DB;

        $account = $this->account();
        $result = $account->readCosts(new FakeAiApi(), self::TODAY);
        $this->assertTrue($result['ok']);
        $this->assertSame([2, 0, 0, 2, 1], [
            $result['created'], $result['known'], $result['corrected'], $result['without_key'], $result['rejected'],
        ]);
        $this->assertSame(['gpt-fictif' => '0.154000', 'web search' => '2.500000'], $this->costs());
        $import = $DB->request([
            'FROM'  => CostTables::IMPORTS,
            'WHERE' => ['id' => $account->fields['plugin_finops_costimports_id']],
        ])->current();
        $this->assertSame('openai', $import['source']);
        // Clé d'API et projet deviennent des ressources, à rattacher à une application de GLPI.
        $this->assertSame(2, countElementsInTable(CostTables::RESOURCES, ['account' => 'proj_fictif']));

        $revised = new FakeAiApi();
        $revised->openAiAmount = 1.5;
        $again = $account->readCosts($revised, self::TODAY);
        $this->assertSame([0, 2, 1], [$again['created'], $again['known'], $again['corrected']]);
        $this->assertSame('1.600000', $this->costs()['gpt-fictif']);

        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2026-09']);
        $closed = $account->readCosts(new FakeAiApi(), self::TODAY);
        $this->assertSame(0, $closed['corrected']);
        $this->assertSame('1.600000', $this->costs()['gpt-fictif']);
        $this->assertNotSame(AiAccount::readSummary($result), AiAccount::readSummary($again));
    }

    public function testAnthropicReadKeepsTheCurrency(): void
    {
        global $DB;

        $this->assertTrue($this->account('anthropic')->readCosts(new FakeAiApi(), self::TODAY)['ok']);
        $this->assertSame(
            ['claude-fictif' => '412.800000', 'web_search' => '1.005000'],
            $this->costs('wrkspc_fictif')
        );
        $where = ['account' => 'wrkspc_fictif', 'provider' => 'anthropic', 'currency' => 'USD'];
        $this->assertCount(2, $DB->request(['FROM' => CostTables::LINES, 'WHERE' => $where]));
    }

    public function testAFailedReadWritesNothingAndKeepsTheLastSuccess(): void
    {
        $account = $this->account();
        $broken = new FakeAiApi();
        $broken->secondPageStatus = 500;
        $failed = $account->readCosts($broken, self::TODAY);
        $this->assertFalse($failed['ok']);
        $this->assertSame([], $this->costs());

        $account->readCosts(new FakeAiApi(), self::TODAY);
        $success = $account->fields['last_success'];
        $broken->status = 401;
        $this->assertNotSame($failed['message'], $account->readCosts($broken, self::TODAY)['message']);
        $account->getFromDB((int) $account->getID());
        $this->assertSame(OvhAccount::STATUS_ERROR, $account->fields['last_status']);
        $this->assertSame(AiException::R_AUTH, $account->fields['last_message']);
        $this->assertSame($success, $account->fields['last_success']);
        $this->assertCount(2, $this->costs());
    }

    public function testTheRealTransportReportsANetworkFailure(): void
    {
        // Nom réservé (RFC 2606) : jamais résolu, aucune requête ne quitte le serveur.
        $this->expectExceptionObject(new AiException(AiException::R_NETWORK));
        (new HttpAiTransport())->get('https://finops-demo.invalid/costs', []);
    }

    public function testTheSourceAndItsNamesAreDeclared(): void
    {
        $source = SourceRegistry::get('ai-provider');
        $this->assertInstanceOf(AiProviderSource::class, $source);
        $this->assertTrue($source->isAvailable());
        $this->assertSame(AiProviderSource::KIND_API, $source->kind());
        $this->assertNotSame('', $source->description());
        $this->assertSame('ti ti-sparkles', AiAccount::getIcon());
        $this->assertNotSame('', AiAccount::getTypeName(1));
        $this->assertSame(['openai' => 'OpenAI', 'anthropic' => 'Anthropic'], AiAccount::providerNames());
    }
}
