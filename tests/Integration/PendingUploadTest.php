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

use GlpiPlugin\Finops\Import\PendingUpload;
use PHPUnit\Framework\TestCase;

/**
 * Fichier déposé en attente de confirmation (entre l'aperçu et l'import) : seul un vrai fichier
 * téléversé est conservé, et seulement la session qui l'a déposé le retrouve, avec son jeton exact,
 * pendant une heure. Fichiers temporaires fictifs, supprimés à la fin.
 */
final class PendingUploadTest extends TestCase
{
    /** Clé de session de PendingUpload. */
    private const KEY = 'plugin_finops_pending';

    private mixed $before = null;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->before = $_SESSION[self::KEY] ?? null;
        unset($_SESSION[self::KEY]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        if ($this->before === null) {
            unset($_SESSION[self::KEY]);
        } else {
            $_SESSION[self::KEY] = $this->before;
        }
    }

    /**
     * Fichier en attente comme l'aurait laissé PendingUpload::store().
     */
    private function pending(string $token, int $age = 0): string
    {
        $path = GLPI_TMP_DIR . '/finops-' . $token . '.csv';
        file_put_contents($path, "date,provider,account,service,resource,cost,currency\n");
        $this->files[] = $path;
        $_SESSION[self::KEY] = ['token' => $token, 'filename' => 'demo-costs.csv', 'entity' => 7,
            'time' => time() - $age];

        return $path;
    }

    public function testOnlyAnUploadedFileIsKept(): void
    {
        // Un chemin quelconque du serveur (ici un fichier existant) n'est jamais copié.
        $local = tempnam(GLPI_TMP_DIR, 'finops-test-');
        $this->assertIsString($local);
        $this->files[] = $local;
        $this->pending(str_repeat('a', 32));

        $this->assertNull(PendingUpload::store($local, 'demo-costs.csv', 0));
        // Le dépôt précédent de la session est retiré, fichier compris.
        $this->assertArrayNotHasKey(self::KEY, $_SESSION);
        $this->assertFileDoesNotExist(GLPI_TMP_DIR . '/finops-' . str_repeat('a', 32) . '.csv');
    }

    public function testFileIsReturnedOnlyForTheExactTokenOfTheSession(): void
    {
        $token = bin2hex(random_bytes(16));
        $path = $this->pending($token);

        $this->assertSame(['path' => $path, 'filename' => 'demo-costs.csv', 'entity' => 7], PendingUpload::get($token));

        $this->assertNull(PendingUpload::get(bin2hex(random_bytes(16))), 'autre jeton');
        $this->assertNull(PendingUpload::get(strtoupper($token)), 'jeton en majuscules');
        $this->assertNull(PendingUpload::get(''), 'jeton vide');
        $this->assertNull(PendingUpload::get('../../config/config_db'), 'chemin à la place du jeton');
        $this->assertNull(PendingUpload::get($token . "\n"), 'jeton suivi d\'un saut de ligne');

        // Autre session (rien en session) : aucun fichier, même avec le bon jeton.
        unset($_SESSION[self::KEY]);
        $this->assertNull(PendingUpload::get($token));
    }

    public function testExpiredOrMissingFileIsRefused(): void
    {
        $token = bin2hex(random_bytes(16));
        $this->pending($token, 3601);
        $this->assertNull(PendingUpload::get($token), 'plus d\'une heure');

        $path = $this->pending($token, 3500);
        $this->assertNotNull(PendingUpload::get($token));
        unlink($path);
        $this->assertNull(PendingUpload::get($token), 'fichier déjà supprimé');
    }

    public function testClearRemovesTheFileAndForgetsTheToken(): void
    {
        $token = bin2hex(random_bytes(16));
        $path = $this->pending($token);

        PendingUpload::clear();
        $this->assertFileDoesNotExist($path);
        $this->assertArrayNotHasKey(self::KEY, $_SESSION);
        $this->assertNull(PendingUpload::get($token));

        // Jeton altéré en session : rien n'est supprimé hors des fichiers du plugin.
        $outside = tempnam(GLPI_TMP_DIR, 'finops-keep-');
        $this->assertIsString($outside);
        $this->files[] = $outside;
        $_SESSION[self::KEY] = ['token' => '../' . basename($outside), 'filename' => 'x', 'entity' => 0,
            'time' => time()];
        PendingUpload::clear();
        $this->assertFileExists($outside);
        $this->assertArrayNotHasKey(self::KEY, $_SESSION);
    }
}
