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

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\RedirectException;
use GlpiPlugin\Finops\ApiAccountForm;
use GlpiPlugin\Finops\Install\OutscaleTables;
use GlpiPlugin\Finops\OutscaleAccount;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\Tests\Fake\FakeOutscale;
use PHPUnit\Framework\TestCase;

/**
 * Formulaires communs des comptes (Scaleway, OUTSCALE). Aucun appel réseau : le test et la lecture
 * portent sur un compte sans clé.
 */
final class ApiAccountFormTest extends TestCase
{
    private const NAME = 'finops-test-formulaire';
    private const TEXTS = ['saved' => 'T-saved', 'deleted' => 'T-deleted', 'works' => 'T-works',
        'test_failed' => 'T-test %s', 'read_failed' => 'T-read %s'];

    protected function setUp(): void
    {
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->delete(OutscaleTables::ACCOUNTS, ['name' => self::NAME]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /**
     * @param array<string, mixed> $post
     * @return string Messages laissés pour la page suivante.
     */
    private function submit(array $post): string
    {
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        try {
            ApiAccountForm::handle(new OutscaleAccount(), $post, self::TEXTS);
        } catch (RedirectException) {
            return (string) json_encode($_SESSION['MESSAGE_AFTER_REDIRECT']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(): array
    {
        return ['name' => self::NAME, 'entities_id' => '0', 'region' => 'eu-west-2', 'months' => '2',
            'access_key_id' => FakeOutscale::ACCESS_KEY, 'secret_key' => FakeOutscale::SECRET];
    }

    /**
     * @return array<string, mixed>
     */
    private function saved(): array
    {
        global $DB;

        $row = $DB->request(['FROM' => OutscaleTables::ACCOUNTS, 'WHERE' => ['name' => self::NAME]])->current();
        $this->assertIsArray($row);

        return $row;
    }

    public function testAnAccountIsAddedChangedThenDeleted(): void
    {
        $this->assertStringContainsString('T-saved', $this->submit(['add' => '1'] + self::input()));
        $id = (int) $this->saved()['id'];

        // Entité hors de la session : ignorée, le reste est enregistré.
        $change = ['update' => '1', 'id' => $id, 'months' => '5', 'entities_id' => '999999'];
        $this->assertStringContainsString('T-saved', $this->submit($change));
        $this->assertSame([5, 0], [(int) $this->saved()['months'], (int) $this->saved()['entities_id']]);

        $this->assertStringContainsString('T-deleted', $this->submit(['purge' => '1', 'id' => $id]));
        $this->assertSame(0, countElementsInTable(OutscaleTables::ACCOUNTS, ['name' => self::NAME]));
    }

    public function testAnAccountIsNotAddedInAnotherEntity(): void
    {
        foreach ([['entities_id' => '999999'], ['entities_id' => null]] as $entity) {
            try {
                $this->submit(['add' => '1'] + $entity + self::input());
                $this->fail('Ajout accepté');
            } catch (AccessDeniedHttpException) {
                $this->assertSame(0, countElementsInTable(OutscaleTables::ACCOUNTS, ['name' => self::NAME]));
            }
        }
    }

    public function testEachActionNeedsItsRight(): void
    {
        $this->submit(['add' => '1'] + self::input());
        $id = (int) $this->saved()['id'];
        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['config'] = 0;
        $_SESSION['glpiactiveprofile'][OutscaleAccount::RIGHTNAME] = READ;
        try {
            foreach (['add', 'update', 'purge', 'test', 'read'] as $action) {
                try {
                    $this->submit([$action => '1', 'id' => $id] + self::input());
                    $this->fail('Action acceptée : ' . $action);
                } catch (AccessDeniedHttpException) {
                    $this->assertSame('', $this->saved()['last_status']);
                }
            }
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
    }

    public function testAFailureIsShownAndNothingIsDoneWithoutAnAction(): void
    {
        global $DB;

        $this->submit(['add' => '1'] + self::input());
        $id = (int) $this->saved()['id'];
        $DB->update(OutscaleTables::ACCOUNTS, ['access_key_id' => '', 'secret_key' => ''], ['id' => $id]);

        $this->assertStringContainsString('T-test ', $this->submit(['test' => '1', 'id' => $id]));
        $this->assertSame('', $this->saved()['last_status']);
        $this->assertStringContainsString('T-read ', $this->submit(['read' => '1', 'id' => $id]));
        $this->assertSame(OvhAccount::STATUS_ERROR, $this->saved()['last_status']);
        $this->assertSame('[]', $this->submit([]));
    }
}
