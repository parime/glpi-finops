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

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use Html;
use Session;

/**
 * Actions communes des formulaires d'un compte lu par une API (Scaleway, OUTSCALE) : ajout, modification,
 * suppression et test de connexion depuis l'onglet « Sources de coûts » de la configuration (droit de
 * configuration de GLPI et entité du compte) ; lecture depuis la page d'import (droit d'import du plugin
 * et entité du compte). CSRF contrôlé par GLPI sur chaque POST.
 */
final class ApiAccountForm
{
    /**
     * @param ScalewayAccount|OutscaleAccount $account
     * @param array<string, mixed> $post  Formulaire reçu.
     * @param array<'saved'|'deleted'|'works'|'test_failed'|'read_failed', string> $texts Messages traduits ;
     *     %s des deux derniers : le motif de l'échec.
     */
    public static function handle(RecordBase $account, array $post, array $texts): never
    {
        $id = (int) ($post['id'] ?? 0);
        // Saisie sans les clés « add » et « update » : GLPI garderait sinon le formulaire, clé en clair
        // comprise, dans la session (saveInput).
        $input = array_diff_key($post, ['add' => true, 'update' => true]);
        // Entité absente ou hors de la session : retirée de la saisie.
        $entity = (int) ($input['entities_id'] ?? -1);
        unset($input['entities_id']);
        if (Session::haveAccessToEntity($entity)) {
            $input['entities_id'] = $entity;
        }
        match (true) {
            isset($post['add'])    => self::add($account, $input, $texts['saved']),
            isset($post['update']) => self::update($account, $id, $input, $texts['saved']),
            isset($post['purge'])  => self::purge($account, $id, $texts['deleted']),
            isset($post['test'])   => self::test($account, $id, $texts['works'], $texts['test_failed']),
            isset($post['read'])   => self::read($account, $id, $texts['read_failed']),
            default                => Html::redirect(Menu::url(Menu::TAB_IMPORT)),
        };
        Html::redirect(ConfigPage::sourceUrl($account instanceof ScalewayAccount ? 'scaleway' : 'outscale'));
    }

    /** Même refus que Session::checkRight() ; la session est déjà contrôlée par la page (checkLoginUser). */
    private static function requireRight(string $name, int $right): void
    {
        if (!Session::haveRight($name, $right)) {
            throw new AccessDeniedHttpException();
        }
    }

    private static function say(string $message, int $level = INFO): void
    {
        Session::addMessageAfterRedirect(htmlescape($message), false, $level);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function add(RecordBase $account, array $input, string $saved): void
    {
        self::requireRight('config', UPDATE);
        // Sans entité permise : aucune entité, donc refusé par check(), plutôt que l'entité racine.
        $input += ['entities_id' => -1];
        $account->check(-1, CREATE, $input);
        if ($account->add($input) !== false) {
            self::say($saved);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function update(RecordBase $account, int $id, array $input, string $saved): void
    {
        self::requireRight('config', UPDATE);
        $account->check($id, UPDATE);
        if ($account->update(['id' => $id] + $input)) {
            self::say($saved);
        }
    }

    private static function purge(RecordBase $account, int $id, string $deleted): void
    {
        self::requireRight('config', UPDATE);
        $account->check($id, PURGE);
        $account->delete(['id' => $id], true);
        self::say($deleted);
    }

    private static function test(
        ScalewayAccount|OutscaleAccount $account,
        int $id,
        string $works,
        string $failed
    ): void {
        self::requireRight('config', UPDATE);
        $account->check($id, UPDATE);
        $result = $account->testConnection();
        $result['ok'] ? self::say($works) : self::say(sprintf($failed, $result['message']), ERROR);
    }

    private static function read(ScalewayAccount|OutscaleAccount $account, int $id, string $failed): never
    {
        self::requireRight(Menu::RIGHTNAME, CREATE);
        $account->check($id, READ);
        $result = $account->readCosts();
        if ($result['ok']) {
            self::say($account::readSummary($result));
            Html::redirect(Menu::url(Menu::TAB_OVERVIEW));
        }
        self::say(sprintf($failed, $result['message']), ERROR);
        Html::redirect(Menu::url(Menu::TAB_IMPORT));
    }
}
