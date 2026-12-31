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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Files\AllowedFolders;
use GlpiPlugin\Finops\Files\FileSourceException;
use GlpiPlugin\Finops\Files\LocalFolder;
use GlpiPlugin\Finops\Files\StoredFile;
use PHPUnit\Framework\TestCase;

final class LocalFolderTest extends TestCase
{
    private string $base = '';
    private string $root = '';

    protected function setUp(): void
    {
        $base = realpath(sys_get_temp_dir());
        $this->assertIsString($base);
        $this->base = $base . '/finops-local-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/permis';
        mkdir($this->root . '/aws', 0700, true);
        mkdir($this->base . '/permis-voisin', 0700);
        file_put_contents($this->base . '/secret.csv', 'secret');
        file_put_contents($this->root . '/a.csv', 'aaa');
        file_put_contents($this->root . '/aws/b.csv.gz', 'bb');
        file_put_contents($this->root . '/notes.pdf', 'x');
        file_put_contents($this->root . '/.cache.csv', 'x');
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->base);
    }

    /** Dossier lu plus tard, quand les fichiers créés par le test ne sont plus considérés comme récents. */
    private function folder(string $path = '', int $later = 600): LocalFolder
    {
        return new LocalFolder($this->root . $path, [$this->root], time() + $later);
    }

    private function reason(string $folder): string
    {
        try {
            AllowedFolders::resolve($folder, [$this->root]);
        } catch (FileSourceException $e) {
            return $e->reason;
        }

        return '';
    }

    public function testListsCostFilesOfTheFolderAndItsSubfolders(): void
    {
        $folder = $this->folder();
        $found = $folder->listing();
        $paths = array_column($found['files'], 'path');
        sort($paths);
        $this->assertSame(['a.csv', 'aws/b.csv.gz'], $paths);
        $this->assertSame(2, $found['ignored']);
        $this->assertSame(0, $found['waiting']);
        $this->assertSame($this->root, $folder->location());
        $this->assertSame(['b.csv.gz'], array_column($this->folder('/aws/')->listing()['files'], 'path'));
    }

    public function testARecentFileIsLeftForLater(): void
    {
        $found = $this->folder('', 0)->listing();
        $this->assertSame([], $found['files']);
        $this->assertSame(2, $found['waiting']);
    }

    public function testReadsAFileWithoutChangingIt(): void
    {
        $folder = $this->folder('/aws');
        $file = $folder->listing()['files'][0];
        $this->assertSame('bb', $folder->read($file, 10));
        $this->assertSame('bb', $folder->read($file, 1));
        $this->assertSame('bb', file_get_contents($this->root . '/aws/b.csv.gz'));
        file_put_contents($this->root . '/aws/b.csv.gz', 'plus long');
        $this->assertNull($folder->read($file, 10));
        unlink($this->root . '/aws/b.csv.gz');
        $this->assertNull($folder->read($file, 10));
    }

    public function testSymbolicLinksAreNeverFollowed(): void
    {
        if (!@symlink($this->base . '/secret.csv', $this->root . '/lien.csv')) {
            $this->markTestSkipped('Liens symboliques indisponibles.');
        }
        symlink($this->base, $this->root . '/dossier');
        $folder = $this->folder();
        $found = $folder->listing();
        $this->assertCount(2, $found['files']);
        $this->assertSame(4, $found['ignored']);
        // Fichier remplacé par un lien après la liste, ou chemin forgé.
        $this->assertNull($folder->read(new StoredFile('lien.csv', 6, 0, ''), 10));
        $this->assertNull($folder->read(new StoredFile('dossier/secret.csv', 6, 0, ''), 10));
        $this->assertNull($folder->read(new StoredFile('../secret.csv', 6, 0, ''), 10));
        $this->assertSame(FileSourceException::R_FOLDER_DENIED, $this->reason($this->root . '/dossier'));
    }

    public function testOnlyAllowedFoldersAreOpened(): void
    {
        $this->assertSame('', $this->reason($this->root));
        $this->assertSame('', $this->reason($this->root . '/aws/'));
        $denied = [$this->base, $this->base . '/permis-voisin', $this->root . '/../permis-voisin', '/', '', 'aws',
            'phar://' . $this->root, $this->root . "/a\0ws"];
        foreach ($denied as $folder) {
            $this->assertSame(FileSourceException::R_FOLDER_DENIED, $this->reason($folder), $folder);
        }
        foreach (['/absent', '/a.csv'] as $missing) {
            $this->assertSame(FileSourceException::R_FOLDER_MISSING, $this->reason($this->root . $missing));
        }
    }

    public function testTheWholeDiskIsNeverAllowed(): void
    {
        $this->expectExceptionObject(new FileSourceException(FileSourceException::R_FOLDER_DENIED));
        AllowedFolders::resolve('/', ['/']);
    }

    public function testTheMostPreciseAllowedFolderIsFound(): void
    {
        $this->assertSame('/srv/a/b', AllowedFolders::rootOf('/srv/a/b/c', ['/srv/a', '/srv/a/b']));
        $this->assertNull(AllowedFolders::rootOf('/srv/ab', ['/srv/a', '']));
    }

    public function testAnUnreadableFolderIsExplained(): void
    {
        $folder = $this->folder();
        chmod($this->root . '/aws', 0000);
        if (is_readable($this->root . '/aws')) {
            chmod($this->root . '/aws', 0700);
            $this->markTestSkipped('Compte sans limite de lecture.');
        }
        try {
            $folder->listing();
            $this->fail('Un sous-dossier illisible doit être signalé.');
        } catch (FileSourceException $e) {
            $this->assertSame(FileSourceException::R_FOLDER_UNREADABLE, $e->reason);
        } finally {
            chmod($this->root . '/aws', 0700);
        }
    }

    public function testAnUnreadableFileIsExplained(): void
    {
        $path = $this->root . '/a.csv';
        chmod($path, 0000);
        clearstatcache();
        if (is_readable($path)) {
            $this->markTestSkipped('Compte sans limite de lecture.');
        }
        $this->expectExceptionObject(new FileSourceException(FileSourceException::R_FILE_UNREADABLE));
        $this->folder()->read(new StoredFile('a.csv', 3, 0, ''), 10);
    }
}
