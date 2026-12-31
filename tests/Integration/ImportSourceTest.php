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

use CronTask;
use GLPIKey;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Files\AllowedFolders;
use GlpiPlugin\Finops\Files\FileLog;
use GlpiPlugin\Finops\Files\FileReader;
use GlpiPlugin\Finops\Files\FileSourceException;
use GlpiPlugin\Finops\Files\FileStore;
use GlpiPlugin\Finops\Files\LocalFolder;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\ImportSource;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\ImportSourceTables;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\Tests\Fake\FakeObjectStorage;
use PHPUnit\Framework\TestCase;

/**
 * Import planifié (issue #24) : réglage des sources, lecture d'un dossier et d'un stockage, journal.
 */
final class ImportSourceTest extends TestCase
{
    private const NAME = 'finops-test-import-source';
    private const HEADER = "date,provider,account,service,resource,cost,currency\n";

    private string $folder = '';
    private bool $created = false;
    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION;
        $root = AllowedFolders::all()[0];
        $this->created = !is_dir($root);
        $this->folder = $root . '/phpunit';
        mkdir($this->folder, 0700, true);
    }

    protected function tearDown(): void
    {
        global $DB;

        $_SESSION = $this->session;
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2021-02']);
        $imports = ['FROM' => CostTables::IMPORTS, 'WHERE' => ['filename' => ['LIKE', 'fin24-%']]];
        foreach ($DB->request($imports) as $row) {
            $DB->delete(CostTables::LINES, ['plugin_finops_costimports_id' => (int) $row['id']]);
            $DB->delete(CostTables::IMPORTS, ['id' => (int) $row['id']]);
        }
        $DB->delete(CostTables::RESOURCES, ['provider' => 'fin24']);
        foreach ($DB->request(['FROM' => ImportSourceTables::SOURCES, 'WHERE' => ['name' => self::NAME]]) as $row) {
            FileLog::forgetSource((int) $row['id']);
            $DB->delete(ImportSourceTables::SOURCES, ['id' => (int) $row['id']]);
        }
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
        if ($this->created) {
            rmdir(dirname($this->folder));
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function add(array $input): ImportSource
    {
        $source = new ImportSource();
        $id = (int) $source->add($input + ['name' => self::NAME, 'entities_id' => 0, 'is_scheduled' => 1]);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($source->getFromDB($id));

        return $source;
    }

    private function folderSource(): ImportSource
    {
        return $this->add(['kind' => 'folder', 'root' => dirname($this->folder), 'subfolder' => 'phpunit']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function s3(): array
    {
        return ['kind' => 's3', 'api_host' => 's3.example.org', 'api_port' => '9000',
            'region' => FakeObjectStorage::REGION, 'bucket' => FakeObjectStorage::BUCKET, 'prefix' => '/fin24-',
            'access_key_id' => FakeObjectStorage::KEY_ID, 'secret_access_key' => FakeObjectStorage::secret()];
    }

    private function drop(string $name, string $content): void
    {
        file_put_contents($this->folder . '/' . $name, $content);
    }

    /** Lignes de coûts fictives : jour => montant. */
    private static function csv(float ...$costs): string
    {
        $csv = self::HEADER;
        foreach (array_values($costs) as $i => $cost) {
            $csv .= sprintf("2021-02-%02d,fin24,compte,service,ressource,%s,EUR\n", $i + 1, $cost);
        }

        return $csv;
    }

    /**
     * Lecture faite quand les fichiers déposés par le test ne sont plus récents.
     *
     * @return array{ok: bool, message: string, files: int, created: int, refused: int, waiting: int,
     *     remaining: int, messages: list<string>}
     */
    private function read(ImportSource $source): array
    {
        return $source->readFiles(null, new LocalFolder($this->folder, null, time() + 600));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function files(ImportSource $source): array
    {
        return array_column(FileLog::recent((int) $source->getID()), null, 'name');
    }

    private static function lines(): int
    {
        return countElementsInTable(CostTables::LINES, ['provider' => 'fin24']);
    }

    public function testReadsEachNewFileOnceAndSaysWhyAFileIsRefused(): void
    {
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1, 2) . "pas une date,fin24,,,,3,EUR\n");
        $this->drop('fin24-b.csv', "a,b\n1,2\n");
        $this->drop('fin24-c.csv', "\x89PNG\r\n\x1A\n\0\0\0\rIHDR");
        $this->drop('fin24-d.csv', self::HEADER . "x,fin24,,,,3,EUR\n");
        $this->drop('fin24-e.csv', '');

        $result = $this->read($source);
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame([1, 2, 4], [$result['files'], $result['created'], $result['refused']]);
        $this->assertCount(4, $result['messages']);
        $files = self::files($source);
        $this->assertSame(FileLog::IMPORTED, $files['fin24-a.csv']['status']);
        $this->assertSame([2, 1], [$files['fin24-a.csv']['created'], $files['fin24-a.csv']['rejected']]);
        $this->assertStringContainsString('4', $files['fin24-a.csv']['message']);
        $this->assertFalse($files['fin24-a.csv']['retry']);
        $this->assertSame(
            CostImporter::errorLabel(CsvCostParser::E_COLUMNS, ['date', 'provider', 'cost']),
            $files['fin24-b.csv']['message']
        );
        $this->assertSame(CostImporter::errorLabel(CsvCostParser::E_BINARY), $files['fin24-c.csv']['message']);
        $this->assertSame(CostImporter::errorLabel(CsvCostParser::E_EMPTY), $files['fin24-e.csv']['message']);
        foreach (['fin24-b.csv', 'fin24-c.csv', 'fin24-d.csv', 'fin24-e.csv'] as $name) {
            $this->assertSame(FileLog::REFUSED, $files[$name]['status']);
            $this->assertNotSame('', $files[$name]['message']);
            $this->assertTrue($files[$name]['retry']);
        }

        // Rien de nouveau : aucun fichier n'est relu ni signalé une seconde fois.
        $again = $this->read($source);
        $this->assertSame([0, 0, 0], [$again['files'], $again['created'], $again['refused']]);
        $this->assertSame([], $again['messages']);
        $this->assertSame(2, self::lines());
        $this->assertSame(4, FileLog::toCheck((int) $source->getID()));

        // Un fichier corrigé est lu, et n'est plus à vérifier.
        $this->drop('fin24-b.csv', self::csv(1, 2, 3));
        $this->assertSame(1, $this->read($source)['created']);
        $this->assertSame(3, FileLog::toCheck((int) $source->getID()));
    }

    public function testTheSameContentUnderAnotherNameIsNotImported(): void
    {
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1));
        $this->read($source);
        $this->drop('fin24-copie.csv', self::csv(1));
        $this->assertSame(0, $this->read($source)['files']);
        $this->assertSame(FileLog::SAME, self::files($source)['fin24-copie.csv']['status']);
        // Même contenu, date différente : toujours connu, sans nouvelle entrée.
        touch($this->folder . '/fin24-a.csv', time() - 86400);
        $this->read($source);
        $this->assertCount(2, self::files($source));
        $this->assertSame(FileLog::IMPORTED, self::files($source)['fin24-a.csv']['status']);
        $this->assertSame(1, self::lines());
    }

    public function testAReplacedFileAddsItsNewLinesButNeverCountsARevisedCostTwice(): void
    {
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1, 2));
        $this->read($source);
        // Fichier complété : seules ses nouvelles lignes sont ajoutées.
        $this->drop('fin24-a.csv', self::csv(1, 2, 3));
        $this->assertSame(1, $this->read($source)['created']);
        $this->assertSame(3, self::lines());
        // Montant révisé : mis de côté, rien n'est ajouté.
        $this->drop('fin24-a.csv', self::csv(1, 2.5, 3));
        $result = $this->read($source);
        $this->assertSame([0, 1], [$result['created'], $result['refused']]);
        $this->assertSame(3, self::lines());
        $review = array_values(array_filter(
            FileLog::recent((int) $source->getID()),
            static fn (array $file): bool => $file['status'] === FileLog::REVIEW
        ));
        $this->assertCount(1, $review);
        $this->assertStringContainsString('1', $review[0]['message']);

        // La personne supprime les anciens imports, puis demande de relire le fichier.
        foreach (CostImport::recent() as $import) {
            if (str_starts_with($import['filename'], 'fin24-')) {
                (new CostImport())->delete(['id' => $import['id']], true);
            }
        }
        $this->assertTrue(FileLog::forget($review[0]['id'], (int) $source->getID()));
        $this->assertSame(3, $this->read($source)['created']);
        $this->assertSame(3, self::lines());
    }

    public function testADeletedImportDoesNotComeBackByItself(): void
    {
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1));
        $this->read($source);
        foreach (CostImport::recent() as $import) {
            if ($import['filename'] === 'fin24-a.csv') {
                (new CostImport())->delete(['id' => $import['id']], true);
            }
        }
        $this->assertSame(0, $this->read($source)['files']);
        $file = self::files($source)['fin24-a.csv'];
        $this->assertTrue($file['deleted'] && $file['retry']);
        $this->assertFalse(FileLog::forget((int) $file['id'], 0));
        $this->assertTrue(FileLog::forget((int) $file['id'], (int) $source->getID()));
        $this->assertSame(1, $this->read($source)['created']);
    }

    public function testAClosedMonthIsNeverChanged(): void
    {
        global $DB;

        $DB->insert(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => 0, 'usage_month' => '2021-02']);
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1, 2));
        $this->assertSame(0, $this->read($source)['created']);
        $file = self::files($source)['fin24-a.csv'];
        $this->assertSame([0, 2, true], [$file['created'], $file['frozen'], $file['retry']]);
        $this->assertSame(0, self::lines());
        $this->assertSame(0, countElementsInTable(CostTables::IMPORTS, ['filename' => 'fin24-a.csv']));
    }

    public function testTheNumberOfFilesPerReadIsBounded(): void
    {
        $source = $this->folderSource();
        foreach ([1, 2, 3] as $i) {
            $this->drop('fin24-' . $i . '.csv', self::csv($i));
        }
        $store = new LocalFolder($this->folder, null, time() + 600);
        $first = (new FileReader($store, (int) $source->getID(), 0, 2))->run();
        $this->assertSame([2, 1], [$first['files'], $first['remaining']]);
        $second = (new FileReader($store, (int) $source->getID(), 0, 2))->run();
        $this->assertSame([1, 0], [$second['files'], $second['remaining']]);
    }

    public function testAnObjectStorageIsReadLikeAFolder(): void
    {
        $source = $this->add(self::s3());
        $this->assertSame('fin24-', $source->fields['prefix']);
        $this->assertSame('https://s3.example.org:9000', $source->fields['url']);
        $storage = new FakeObjectStorage();
        $storage->objects = ['fin24-a.csv' => self::csv(1, 2), 'fin24-b.csv.gz' => (string) gzencode(self::csv(5)),
            'fin24-c.json' => '{}'];
        $test = $source->test($storage);
        $this->assertTrue($test['ok'], $test['message']);
        $this->assertStringContainsString('fin24-a.csv', $test['message']);
        $this->assertSame(0, self::lines());

        $result = $source->readFiles($storage);
        $this->assertSame([true, 2, 3], [$result['ok'], $result['files'], $result['created']]);
        // Un fichier déjà lu n'est plus téléchargé : la liste seule est demandée.
        $storage->urls = [];
        $source->readFiles($storage);
        $this->assertCount(1, $storage->urls);
        $row = array_column(ImportSource::listing(true), null, 'id')[$source->getID()];
        $this->assertSame(ImportSource::STATUS_OK, $row['status']);
        $this->assertCount(2, $row['files']);

        // Stockage en panne : le motif est enregistré, la dernière réussite et les coûts restent.
        $storage->status = 403;
        $storage->code = 'AccessDenied';
        $this->assertFalse($source->test($storage)['ok']);
        $failed = $source->readFiles($storage);
        $this->assertFalse($failed['ok']);
        $row = array_column(ImportSource::listing(), null, 'id')[$source->getID()];
        $this->assertSame((new FileSourceException(FileSourceException::R_DENIED))->label(), $row['failure']);
        $this->assertNotSame('', $row['last_success']);
        $this->assertSame(3, self::lines());
    }

    public function testAnArchivedFileIsRefusedAndTheOthersAreRead(): void
    {
        $source = $this->add(self::s3());
        $storage = new FakeObjectStorage();
        $storage->objects = ['fin24-a.csv' => self::csv(1)];
        $storage->status = 403;
        $storage->code = 'InvalidObjectState';
        $storage->onlyRead = true;
        $result = $source->readFiles($storage);
        $this->assertSame([true, 0, 1], [$result['ok'], $result['files'], $result['refused']]);
        $this->assertSame(
            (new FileSourceException(FileSourceException::R_FILE_ARCHIVED))->label(),
            self::files($source)['fin24-a.csv']['message']
        );
        // Sans empreinte, seul ce fichier est oublié.
        $id = (int) self::files($source)['fin24-a.csv']['id'];
        $this->assertTrue(FileLog::forget($id, (int) $source->getID()));
        $storage->status = 200;
        $storage->cut = 5;
        $this->assertSame(1, $source->readFiles($storage)['waiting']);
        $storage->cut = null;
        $this->assertSame(1, $source->readFiles($storage)['created']);
    }

    public function testAnAzureContainerIsRead(): void
    {
        $source = $this->add(['kind' => 'azure', 'account' => FakeObjectStorage::ACCOUNT,
            'bucket' => FakeObjectStorage::BUCKET, 'tenant_id' => FakeObjectStorage::TENANT,
            'client_id' => FakeObjectStorage::CLIENT, 'client_secret' => FakeObjectStorage::secret()]);
        $storage = new FakeObjectStorage();
        $storage->objects = ['fin24-a.csv' => self::csv(4)];
        $this->assertSame(1, $source->readFiles($storage)['created']);
        $this->assertTrue($source->update(['id' => $source->getID(), 'client_secret' => '', 'prefix' => 'x/']));
        $this->assertSame(0, $source->readFiles($storage)['files']);
    }

    public function testSecretsAreEncryptedDeclaredAndNeverListed(): void
    {
        $source = $this->add(self::s3());
        $key = new GLPIKey();
        $this->assertSame(FakeObjectStorage::secret(), $key->decrypt($source->fields['secret_access_key']));
        $this->assertSame(FakeObjectStorage::KEY_ID, $key->decrypt($source->fields['access_key_id']));
        foreach (ImportSource::SECURED_FIELDS as $field) {
            $this->assertContains($field, $key->getFields());
        }
        $listed = (string) json_encode(ImportSource::listing(true));
        $this->assertStringNotContainsString(FakeObjectStorage::secret(), $listed);
        $this->assertStringNotContainsString(FakeObjectStorage::KEY_ID, $listed);
    }

    public function testASavedKeyStaysWithItsStorage(): void
    {
        $source = $this->add(self::s3());
        $id = (int) $source->getID();
        $same = ['id' => $id, 'api_host' => 'S3.example.org', 'api_port' => '9000', 'secret_access_key' => ''];
        $this->assertTrue($source->update($same));
        $this->assertFalse($source->update(['api_host' => 'autre.example.org'] + $same));
        $this->assertFalse($source->update(['api_host' => ''] + $same));
        $this->assertFalse($source->update(['allow_self_signed' => 1] + $same));
        $this->assertTrue($source->update(
            ['api_host' => 'autre.example.org', 'secret_access_key' => FakeObjectStorage::secret()] + $same
        ));
        $this->assertSame('https://autre.example.org:9000', $source->fields['url']);
    }

    public function testInvalidSettingsAreRefused(): void
    {
        $folder = ['kind' => 'folder', 'root' => dirname($this->folder)];
        $azure = ['kind' => 'azure', 'account' => 'A', 'bucket' => 'exports'];
        foreach (
            [
                ['kind' => 'ftp'], ['name' => ''] + $folder, ['root' => '/etc'] + $folder,
                $folder + ['subfolder' => '../../..'], $folder + ['subfolder' => 'absent'],
                ['api_host' => 'http://x'] + self::s3(), ['bucket' => 'A B'] + self::s3(),
                ['region' => ''] + self::s3(),
                ['secret_access_key' => ''] + self::s3(), ['prefix' => "a\nb"] + self::s3(), $azure,
            ] as $input
        ) {
            $source = new ImportSource();
            $this->assertFalse(
                $source->add($input + ['name' => self::NAME, 'entities_id' => 0]),
                (string) json_encode($input)
            );
        }
    }

    public function testTheImportRightInTheEntityIsRequiredToSave(): void
    {
        $source = $this->folderSource();
        $update = ['id' => (int) $source->getID(), 'name' => self::NAME, 'is_scheduled' => 0];
        $rights = $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME];
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = READ;
        $this->assertFalse($source->update($update));
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $rights;
        $this->assertFalse($source->update(['entities_id' => 999999] + $update));
        $this->assertTrue($source->update($update));

        // L'entité ne change plus une fois des fichiers lus.
        $this->drop('fin24-a.csv', self::csv(1));
        $this->read($source);
        $entity = (int) (new \Entity())->add(['name' => self::NAME . uniqid(), 'entities_id' => 0]);
        \Session::changeActiveEntities('all');
        $this->assertFalse($source->update(['entities_id' => $entity] + $update));
        (new \Entity())->delete(['id' => $entity], true);
    }

    public function testASourceIsNotReadTwiceAtTheSameTime(): void
    {
        $source = $this->folderSource();
        $other = new \mysqli();
        $this->assertTrue($this->holdLock($other, (int) $source->getID()));
        $busy = $this->read($source);
        // MySQL ne rend le verrou d'une connexion fermée qu'un peu plus tard : rendu avant de fermer.
        $other->query('DO RELEASE_ALL_LOCKS()');
        $other->close();
        $this->assertFalse($busy['ok']);
        $this->assertSame((new FileSourceException(FileSourceException::R_BUSY))->label(), $busy['message']);
        $this->assertTrue($this->read($source)['ok']);
    }

    private function holdLock(\mysqli $connection, int $id): bool
    {
        global $DB;

        [$host, $port] = array_pad(explode(':', (string) $DB->dbhost, 2), 2, '3306');
        $connection->real_connect(
            $host,
            (string) $DB->dbuser,
            rawurldecode((string) $DB->dbpassword),
            (string) $DB->dbdefault,
            (int) $port
        );
        $statement = $connection->prepare('SELECT GET_LOCK(?, 0)');
        $name = $DB->dbdefault . '.finops_importsource_' . $id;
        $this->assertNotFalse($statement);
        $statement->bind_param('s', $name);
        $statement->execute();
        $statement->bind_result($locked);
        $statement->fetch();

        return $locked === 1;
    }

    public function testAFailedImportIsReadAgain(): void
    {
        $source = $this->folderSource();
        $store = new class () implements FileStore {
            public function location(): string
            {
                return 'fictif';
            }

            public function listing(): array
            {
                throw new FileSourceException(FileSourceException::R_IMPORT);
            }

            public function read(\GlpiPlugin\Finops\Files\StoredFile $file, int $maxBytes): ?string
            {
                return null;
            }
        };
        $this->assertFalse($source->readFiles(null, $store)['ok']);
        $row = array_column(ImportSource::listing(), null, 'id')[$source->getID()];
        $this->assertSame(ImportSource::STATUS_ERROR, $row['status']);
        $this->assertSame('', $row['last_success']);
    }

    public function testTheTaskIsOffAndReadsOnlyTheMarkedSources(): void
    {
        global $DB;

        $this->assertNotSame([], ImportSource::cronInfo(ImportSource::CRON_NAME));
        $this->assertSame([], ImportSource::cronInfo('autre'));
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(ImportSource::class, ImportSource::CRON_NAME));
        $this->assertSame((int) $task->fields['state'] !== CronTask::STATE_DISABLE, ImportSource::taskIsOn());

        $marked = $this->folderSource();
        $other = $this->add(['is_scheduled' => 0, 'kind' => 'folder', 'root' => dirname($this->folder)]);
        $DB->update(ImportSourceTables::SOURCES, ['is_scheduled' => 0], ['NOT' => ['id' => $marked->getID()]]);
        $this->drop('fin24-a.csv', self::csv(1));
        // Fichier tout juste déposé : la tâche le laisse pour la prochaine fois.
        $this->assertSame(0, ImportSource::cronCostfiles($task));
        $rows = array_column(ImportSource::listing(), null, 'id');
        $this->assertNotSame('', $rows[$marked->getID()]['last_read']);
        $this->assertNotSame('', $rows[$marked->getID()]['summary']);
        $this->assertSame('', $rows[$other->getID()]['last_read']);
    }

    public function testDeletingASourceKeepsItsCosts(): void
    {
        $source = $this->folderSource();
        $this->drop('fin24-a.csv', self::csv(1));
        $this->read($source);
        $id = (int) $source->getID();
        $this->assertTrue($source->delete(['id' => $id], true));
        $this->assertTrue(FileLog::isEmpty($id));
        $this->assertSame(1, self::lines());
    }
}
