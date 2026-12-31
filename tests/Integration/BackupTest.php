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

use Config;
use CronTask;
use Glpi\Plugin\Hooks;
use GLPIKey;
use GlpiPlugin\Finops\Console\BackupCreateCommand;
use GlpiPlugin\Finops\Console\BackupListCommand;
use GlpiPlugin\Finops\Console\BackupRestoreCommand;
use GlpiPlugin\Finops\Console\BackupRollbackCommand;
use GlpiPlugin\Finops\CustomerCredits;
use GlpiPlugin\Finops\Install\Backup;
use GlpiPlugin\Finops\Install\BackupException;
use GlpiPlugin\Finops\Install\BackupFile;
use GlpiPlugin\Finops\Install\BackupRestore;
use GlpiPlugin\Finops\Install\CronTasks;
use GlpiPlugin\Finops\Menu;
use PHPUnit\Framework\TestCase;
use Plugin;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Common "Backup" component (#37, #46, here #127) in a real GLPI: export of a plugin table, of the
 * plugin settings and rights, secrets never in clear, copy before migration never overwritten, data
 * version, restore with its simulation, refusals, console commands. FinOps additions: every plugin
 * table declared, the real secured fields (AWS, Azure, Microsoft 365, OVHcloud, Sangfor and OpenCost
 * keys) kept encrypted through a round trip made on copies of the real tables (never on the real data), the declared
 * automatic actions, and the real automatic actions put back as they were after the tests.
 *
 * No transaction (CREATE and DROP TABLE commit it): the test table, the settings and the files
 * written are removed after each test. Assertions on data and exit codes, never on labels.
 */
final class BackupTest extends TestCase
{
    private const TABLE   = 'glpi_plugin_finops_backuptests';
    private const CONTEXT = 'plugin:finops';
    private const KEY     = 'integration-test-signing-key';

    /** Tâches automatiques du plugin (classes de l'espace de noms du plugin). */
    private const CRON_CRITERIA = ['itemtype' => ['LIKE', 'GlpiPlugin\\\\Finops\\\\%']];

    private string $dir;

    /** @var array<string, string> */
    private array $config = [];

    /** @var array<string, string> version des données enregistrée par le composant (#46) */
    private array $dataVersion = [];

    /** @var array<string, mixed> */
    private array $hooks = [];

    protected function setUp(): void
    {
        parent::setUp();
        global $DB, $PLUGIN_HOOKS;

        $this->dir = sys_get_temp_dir() . '/finops-backup-' . bin2hex(random_bytes(4));
        $this->config = Config::getConfigurationValues(self::CONTEXT);
        $this->dataVersion = Config::getConfigurationValues(Backup::dataVersionContext('finops'));
        $this->hooks = $PLUGIN_HOOKS;
        $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['finops'] = [self::TABLE . '.password'];
        $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['finops'] = ['smtp_password'];

        $DB->dropTable(self::TABLE, true);
        $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `password` text,
            `api_token` varchar(255) DEFAULT NULL,
            `token_last_used` varchar(255) DEFAULT NULL,
            `payload` blob,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $DB->clearSchemaCache();
        Config::deleteConfigurationValues(self::CONTEXT, array_keys($this->config));
    }

    protected function tearDown(): void
    {
        global $DB, $PLUGIN_HOOKS;

        $DB->dropTable(self::TABLE, true);
        $DB->clearSchemaCache();
        Config::deleteConfigurationValues(self::CONTEXT, array_keys(Config::getConfigurationValues(self::CONTEXT)));
        if ($this->config !== []) {
            Config::setConfigurationValues(self::CONTEXT, $this->config);
        }
        $context = Backup::dataVersionContext('finops');
        Config::deleteConfigurationValues($context, array_keys(Config::getConfigurationValues($context)));
        if ($this->dataVersion !== []) {
            Config::setConfigurationValues($context, $this->dataVersion);
        }
        $PLUGIN_HOOKS = $this->hooks;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function backup(string $version = PLUGIN_FINOPS_VERSION): Backup
    {
        return new Backup(
            'finops',
            $version,
            [self::TABLE],
            [self::CONTEXT],
            Backup::RIGHTS,
            $this->dir,
            self::KEY,
            [self::TABLE . '.token_last_used'],
        );
    }

    private function seed(): void
    {
        global $DB;

        $glpikey = new GLPIKey();
        $DB->insert(self::TABLE, [
            'name'            => 'Ada Example',
            'password'        => $glpikey->encrypt('S3cret-pass'),
            'api_token'       => 'valeur-en-clair',
            'token_last_used' => 'jeton-utilise-2026',
            'payload'         => "\xff\x00bin",
        ]);
        $DB->insert(self::TABLE, ['name' => 'Eve Example', 'password' => null, 'api_token' => null, 'payload' => null]);
        Config::setConfigurationValues(self::CONTEXT, [
            'example_label' => 'Atelier fictif',
            'smtp_password' => 'Smtp-S3cret',
            'webhook_token' => 'clear-webhook-token',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id'])));
    }

    private function content(string $name): string
    {
        return (string) gzdecode((string) file_get_contents($this->dir . '/' . $name));
    }

    public function testComponentDeclaresTheRightsOfThePlugin(): void
    {
        $this->assertContains(Menu::RIGHTNAME, Backup::RIGHTS);
        $this->assertSame(['plugin:finops'], Backup::CONFIG_CONTEXTS);
        $this->assertStringEndsWith('/_plugins/finops/backups', Backup::forPlugin()->directory);
        $this->assertSame(PLUGIN_FINOPS_VERSION, Backup::forPlugin()->version);
    }

    public function testBackupContainsDataButNoSecretInClear(): void
    {
        $this->seed();
        $backup = $this->backup();
        $this->assertTrue($backup->hasData());

        $name = $backup->create(Backup::REASON_MANUAL);
        $content = $this->content($name);
        $plan = (new BackupRestore($backup))->plan($name);

        $this->assertStringContainsString('Ada Example', $content);
        $this->assertStringContainsString('Atelier fictif', $content);
        // Encrypted by the GLPI key: kept, still encrypted.
        $this->assertStringNotContainsString('S3cret-pass', $content);
        $this->assertStringNotContainsString('Smtp-S3cret', $content);
        $this->assertStringContainsString((string) self::rows()[0]['password'], $content);
        // Secret name declared without secret (NOT_SECRET_COLUMNS, #46): copied.
        $this->assertStringContainsString('jeton-utilise-2026', $content);
        // Secret names not declared as encrypted: never copied.
        $this->assertStringNotContainsString('valeur-en-clair', $content);
        $this->assertStringNotContainsString('clear-webhook-token', $content);
        $this->assertStringNotContainsString('webhook_token', $content);

        $this->assertSame(['backup' => 2, 'current' => 2], $plan['tables'][self::TABLE]);
        $this->assertSame(2, $plan['config']);
        $this->assertGreaterThan(0, $plan['rights']);
        $this->assertSame(Backup::STATE_KEEP, $plan['state']);
        $this->assertSame($name, $backup->list()[0]['name']);
    }

    public function testRestorePutsBackStructureDataAndSettings(): void
    {
        global $DB;

        $this->seed();
        $backup = $this->backup();
        $name = $backup->create(Backup::REASON_MANUAL);
        $before = self::rows();

        $DB->delete(self::TABLE, ['name' => 'Eve Example']);
        $DB->doQuery('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `payload`');
        $DB->clearSchemaCache();
        Config::setConfigurationValues(self::CONTEXT, ['example_label' => 'Changed', 'extra' => '1']);

        $result = (new BackupRestore($backup))->restore($name);

        $after = self::rows();
        $this->assertNotNull($result['safety']);
        $this->assertFileExists($this->dir . '/' . $result['safety']);
        $this->assertCount(2, $after);
        $this->assertSame($before[0]['name'], $after[0]['name']);
        $this->assertSame($before[0]['password'], $after[0]['password']);
        $this->assertSame("\xff\x00bin", $after[0]['payload']);
        // The clear secret was not saved: it is not restored either.
        $this->assertNull($after[0]['api_token']);
        $this->assertSame('jeton-utilise-2026', $after[0]['token_last_used']);
        // Data version recorded for the next copy before migration (#46).
        $this->assertSame(PLUGIN_FINOPS_VERSION, $backup->dataVersion());
        $config = Config::getConfigurationValues(self::CONTEXT);
        $this->assertSame('Atelier fictif', $config['example_label']);
        // Stored encrypted again (not twice): the GLPI key gives the original value back.
        $this->assertSame('Smtp-S3cret', (new GLPIKey())->decrypt($config['smtp_password']));
        $this->assertArrayNotHasKey('extra', $config);
        $this->assertArrayNotHasKey('webhook_token', $config);
        $this->assertTrue(Plugin::isPluginActive('finops'));
    }

    public function testCopyBeforeMigrationIsMadeOnceAndNeverOverwritten(): void
    {
        global $DB;

        $backup = $this->backup('9.9.9');
        $DB->doQuery('TRUNCATE TABLE `' . self::TABLE . '`');
        $this->assertFalse($backup->hasData());
        $copy = $backup->beforeMigration();
        $this->assertNull($copy);

        $this->seed();
        $name = 'pre-update-9.9.9.jsonl.gz';
        $copy = $backup->beforeMigration('9.9.8');
        $this->assertSame($name, $copy);
        $first = $this->content($name);
        // Header: version of the data it holds, and the target version apart (#46).
        $this->assertSame('9.9.8', $backup->list()[0]['version']);
        $this->assertSame('9.9.9', $backup->list()[0]['target']);
        $header = (new BackupRestore($backup))->plan($name)['header'];
        $this->assertSame(['9.9.8', '9.9.9'], [$header['version'], $header['target']]);

        // Failed migration, data changed, installation run again: the first copy stays.
        $DB->update(self::TABLE, ['name' => 'Half migrated'], ['name' => 'Ada Example']);
        $again = $backup->beforeMigration('9.9.9');
        $this->assertSame($name, $again);
        $this->assertSame($first, $this->content($name));
        $this->assertSame($name, $backup->latestPreUpdate());

        // Without a given version: the one recorded by the component.
        $backup->recordDataVersion('9.9.7');
        $this->assertSame('9.9.7', $backup->dataVersion());
        $next = $this->backup('9.9.10');
        $copy = $next->beforeMigration();
        $this->assertSame('pre-update-9.9.10.jsonl.gz', $copy);
        $this->assertSame('9.9.7', (new BackupRestore($next))->plan((string) $copy)['header']['version']);
    }

    public function testRestoreOfOlderDataMarksThePluginToBeUpdated(): void
    {
        $this->seed();
        $name = $this->backup('0.0.1')->create(Backup::REASON_UNINSTALL);
        $plugin = new Plugin();
        $plugin->getFromDBbyDir('finops');
        $state = (int) $plugin->fields['state'];

        try {
            $result = (new BackupRestore($this->backup()))->restore($name);
            $plugin->getFromDBbyDir('finops');

            $this->assertSame(Backup::STATE_UPDATE, $result['plan']['state']);
            $this->assertSame(Plugin::NOTUPDATED, (int) $plugin->fields['state']);
            // The next copy before migration will carry the version of the restored data (#46).
            $this->assertSame('0.0.1', $this->backup()->dataVersion());
        } finally {
            $plugin->update(['id' => $plugin->getID(), 'state' => $state]);
        }
    }

    public function testRestoreRefusesNewerDataForeignTablesAndTamperedFiles(): void
    {
        $this->seed();
        $newer = $this->backup('99.0.0')->create(Backup::REASON_MANUAL);
        $restore = new BackupRestore($this->backup());
        $this->assertSame(Backup::STATE_REFUSE, $restore->plan($newer)['state']);
        $this->assertBackupRefused(fn () => $restore->restore($newer));

        // Correctly signed, but with a table the plugin did not declare or another statement.
        foreach (
            [
                ['type' => 'table', 'table' => 'glpi_users', 'create' => 'CREATE TABLE `glpi_users` (`id` int)'],
                ['type' => 'table', 'table' => self::TABLE, 'create' => 'CREATE TABLE `glpi_users` (`id` int)'],
                ['type' => 'row', 'table' => 'glpi_users', 'values' => ['id' => 1]],
                ['type' => 'unknown'],
            ] as $i => $record
        ) {
            $file = BackupFile::create($this->dir, "manual-forged-$i.jsonl.gz", self::KEY, [
                'plugin'  => 'finops',
                'version' => PLUGIN_FINOPS_VERSION,
                'reason'  => 'manual',
            ]);
            $file->write($record);
            $file->close();
            $this->assertBackupRefused(fn () => $restore->plan("manual-forged-$i.jsonl.gz"));
        }

        $other = BackupFile::create($this->dir, 'manual-other.jsonl.gz', self::KEY, ['plugin' => 'otherplugin']);
        $other->close();
        $this->assertBackupRefused(fn () => $restore->plan('manual-other.jsonl.gz'));

        $signedElsewhere = new Backup(
            'finops',
            PLUGIN_FINOPS_VERSION,
            [self::TABLE],
            [self::CONTEXT],
            [],
            $this->dir,
            'other-instance-key',
        );
        $this->assertBackupRefused(fn () => (new BackupRestore($signedElsewhere))->plan($newer));
        $this->assertBackupRefused(fn () => $restore->plan('../../config/glpicrypt.key'));
        $this->assertSame('Ada Example', self::rows()[0]['name']);
    }

    public function testCommands(): void
    {
        $this->seed();
        $backup = $this->backup();

        $rollback = new CommandTester(new BackupRollbackCommand($backup));
        $this->assertSame(Command::FAILURE, $rollback->execute([]));

        $create = new CommandTester(new BackupCreateCommand($backup));
        $this->assertSame(Command::SUCCESS, $create->execute([]));
        $name = $backup->list()[0]['name'];
        $this->assertStringContainsString($name, $create->getDisplay());

        $list = new CommandTester(new BackupListCommand($backup));
        $this->assertSame(Command::SUCCESS, $list->execute([]));
        $this->assertStringContainsString($name, $list->getDisplay());

        global $DB;
        $DB->delete(self::TABLE, ['name' => 'Eve Example']);

        $restore = new CommandTester(new BackupRestoreCommand($backup));
        $this->assertSame(Command::SUCCESS, $restore->execute(['file' => $name]));
        $this->assertCount(1, self::rows(), 'Simulation must not write');
        $this->assertSame(Command::SUCCESS, $restore->execute(['file' => $name, '--apply' => true]));
        $this->assertCount(2, self::rows());
        $this->assertSame(Command::FAILURE, $restore->execute(['file' => 'missing.jsonl.gz']));

        $backup->beforeMigration();
        $this->assertSame(Command::SUCCESS, $rollback->execute([]));
        $this->assertStringContainsString('pre-update-', $rollback->getDisplay());

        $empty = new Backup('finops', '1.0.0', [], [], [], $this->dir . '/empty', self::KEY);
        $this->assertSame(Command::SUCCESS, (new CommandTester(new BackupListCommand($empty)))->execute([]));
        $unwritable = new Backup('finops', '1.0.0', [], [], [], '/proc/finops/backups', self::KEY);
        $this->assertSame(Command::FAILURE, (new CommandTester(new BackupCreateCommand($unwritable)))->execute([]));
    }

    /**
     * Hooks of hook.php with the real backup directory: copy before migration on install, and
     * refusal of the install and of the uninstall, before any deletion, when the backup fails.
     */
    public function testHooksSaveBeforeMigrationAndRefuseWithoutBackup(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        // Réglages réels des tâches automatiques du plugin, remis à la fin tels quels.
        $crons = self::realCrons();
        require_once dirname(__DIR__, 2) . '/hook.php';
        Config::setConfigurationValues(self::CONTEXT, ['example_label' => 'Atelier fictif']);
        $backup = Backup::forPlugin();
        $copy = $backup->directory . '/' . Backup::fileName(Backup::REASON_PRE_UPDATE, $backup->version, time());
        $existed = is_file($copy);

        try {
            $this->assertTrue(plugin_finops_install());
            $this->assertFileExists($copy);
            // End of the install: data in the version of the code (#46).
            $this->assertSame(PLUGIN_FINOPS_VERSION, $backup->dataVersion());

            if (!$existed) {
                rename($copy, $this->dir . '.moved');
            }
            chmod($backup->directory, 0500);
            clearstatcache();
            if (is_writable($backup->directory)) {
                // Sans dossier en lecture seule, la désinstallation irait au bout sur les vraies données.
                $this->markTestSkipped('the backup directory stays writable');
            }
            if (!$existed) {
                // Without the copy, the install must refuse to migrate.
                $this->assertFalse(plugin_finops_install());
            }
            // Comme Plugin::uninstall() du cœur, qui retire les tâches avant d'appeler le plugin.
            CronTask::unregister('finops');
            try {
                plugin_finops_uninstall();
                $this->fail('Uninstall went on without backup');
            } catch (BackupException) {
                $this->assertSame('Atelier fictif', Config::getConfigurationValues(self::CONTEXT)['example_label']);
                $this->assertGreaterThan(0, countElementsInTable('glpi_profilerights', ['name' => Menu::RIGHTNAME]));
                // Tâches automatiques retirées par le cœur avant l'appel : réenregistrées.
                $this->assertSame(array_column($crons, 'name'), array_column(self::realCrons(), 'name'));
            }
        } finally {
            self::putBackCrons($crons);
            chmod($backup->directory, 0700);
            if (!$existed) {
                @unlink($copy);
                @unlink($this->dir . '.moved');
            }
            unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
        }
    }

    /**
     * Automatic actions (#46): GLPI removes them before calling the uninstall; after a refusal they
     * are registered again by the core class, and an existing task keeps its settings.
     */
    public function testAutomaticActionsAreRegisteredAgainAfterARefusedUninstall(): void
    {
        $task = [
            'itemtype'  => \GlpiPlugin\Finops\Config::class,
            'name'      => 'finopsbackuptest',
            'frequency' => HOUR_TIMESTAMP,
        ];
        $where = ['itemtype' => $task['itemtype'], 'name' => $task['name']];
        // unregister('finops') retire aussi les vraies tâches du plugin : remises à la fin.
        $crons = self::realCrons();

        try {
            $this->assertSame(1, CronTasks::register([$task]));
            $cron = new CronTask();
            $this->assertTrue($cron->getFromDBbyName($task['itemtype'], $task['name']));
            $cron->update(['id' => $cron->getID(), 'frequency' => DAY_TIMESTAMP]);
            // Already present: kept as the administrator set it.
            $this->assertSame(0, CronTasks::register([$task]));
            $this->assertSame(1, countElementsInTable('glpi_crontasks', $where + ['frequency' => DAY_TIMESTAMP]));

            // What the core does before calling plugin_finops_uninstall().
            CronTask::unregister('finops');
            $this->assertSame(0, countElementsInTable('glpi_crontasks', $where));

            $this->assertSame(1, CronTasks::restoreAfterRefusedUninstall([$task]));
            $this->assertSame(1, countElementsInTable('glpi_crontasks', $where + ['frequency' => HOUR_TIMESTAMP]));
        } finally {
            (new CronTask())->deleteByCriteria($where);
            self::putBackCrons($crons);
        }
    }

    /** @return list<array<string, mixed>> vraies tâches automatiques du plugin, par nom */
    private static function realCrons(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM'  => 'glpi_crontasks',
            'WHERE' => self::CRON_CRITERIA,
            'ORDER' => 'name',
        ])));
    }

    /**
     * Remet les tâches automatiques du plugin telles qu'elles étaient (mêmes lignes, réglages
     * compris).
     *
     * @param list<array<string, mixed>> $crons
     */
    private static function putBackCrons(array $crons): void
    {
        global $DB;

        if ($crons === []) {
            return;
        }
        $DB->delete('glpi_crontasks', self::CRON_CRITERIA);
        foreach ($crons as $row) {
            $DB->insert('glpi_crontasks', $row);
        }
    }

    /** Tâches déclarées dans CronTasks : noms des classes du plugin et constantes du cœur. */
    public function testDeclaredAutomaticActionsMatchThePluginClasses(): void
    {
        $tasks = array_column(CronTasks::TASKS, null, 'name');
        $this->assertSame(\GlpiPlugin\Finops\AwsAccount::CRON_NAME, 'awscostexplorer');
        $this->assertSame(\GlpiPlugin\Finops\AzureSubscription::CRON_NAME, 'azurecostdetails');
        $this->assertSame(\GlpiPlugin\Finops\ImportSource::CRON_NAME, 'costfiles');
        $this->assertSame(\GlpiPlugin\Finops\BudgetMonitor::CRON_NAME, 'budgetalerts');
        $this->assertSame(\GlpiPlugin\Finops\CostAnomaly::CRON_NAME, 'costanomalies');
        $this->assertSame(\GlpiPlugin\Finops\OpenCostCluster::CRON_NAME, 'opencostallocation');
        $this->assertSame(\GlpiPlugin\Finops\VirtPlatform::CRON_NAME, 'virtplatforms');
        $this->assertSame(\GlpiPlugin\Finops\M365Tenant::CRON_NAME, 'm365licenses');
        $this->assertSame(\GlpiPlugin\Finops\TimeCreditMonitor::CRON_NAME, 'timecreditalerts');
        $this->assertSame(\GlpiPlugin\Finops\UnderusedAlert::CRON_NAME, 'underusedalerts');
        $this->assertSame(WEEK_TIMESTAMP, $tasks['awscostexplorer']['frequency']);
        $this->assertSame(HOUR_TIMESTAMP, $tasks['azurecostdetails']['frequency']);
        $this->assertSame(DAY_TIMESTAMP, $tasks['budgetalerts']['frequency']);
        $this->assertSame(CronTask::STATE_DISABLE, $tasks['awscostexplorer']['options']['state']);
        $this->assertSame(CronTask::STATE_DISABLE, $tasks['costfiles']['options']['state']);
        $this->assertSame(CronTask::MODE_INTERNAL, $tasks['costanomalies']['options']['mode']);
        // Toutes présentes sur l'instance (installation du plugin).
        $this->assertSame(array_keys($tasks), array_column(self::realCrons(), 'name'));
    }

    /** Toutes les tables du plugin sont sauvegardées, et chaque table déclarée existe. */
    public function testEveryPluginTableIsDeclared(): void
    {
        global $DB;

        $tables = [];
        foreach ($DB->listTables('glpi\_plugin\_finops\_%') as $row) {
            $table = (string) $row['TABLE_NAME'];
            if (!str_starts_with($table, self::TABLE)) {
                $tables[] = $table;
            }
        }
        sort($tables);
        $declared = Backup::TABLES;
        sort($declared);
        $this->assertSame($tables, $declared);
        $this->assertSame([Menu::RIGHTNAME, CustomerCredits::RIGHTNAME], Backup::RIGHTS);
        $this->assertSame(Backup::TABLES, Backup::forPlugin()->tables);
    }

    /**
     * Déclarations réelles de setup.php : toute colonne d'une table du plugin dont le nom évoque un
     * secret est chiffrée par la clé GLPI. Sinon, la sauvegarde la retirerait et la clé serait perdue
     * après une restauration.
     */
    public function testEverySecretColumnOfThePluginIsEncrypted(): void
    {
        global $DB;

        $secured = $this->hooks[Hooks::SECURED_FIELDS]['finops'] ?? [];
        $secretColumns = [];
        foreach (Backup::TABLES as $table) {
            foreach (array_keys($DB->listFields($table, false)) as $column) {
                if (Backup::isSecretName((string) $column)) {
                    $secretColumns[] = $table . '.' . $column;
                }
            }
        }
        $this->assertNotEmpty($secretColumns);
        foreach ($secretColumns as $column) {
            $this->assertContains($column, $secured);
        }
    }

    /**
     * Aller-retour comme après une désinstallation, sur des copies de structure des douze tables
     * de comptes et de sources (fichiers, IA, AWS, Azure, Google Cloud, Microsoft 365, OVHcloud, Sangfor,
     * Scaleway, OUTSCALE, OpenCost, virtualisation) avec leurs vrais champs chiffrés : aucune valeur en clair dans le
     * fichier, toutes relues après suppression puis restauration. Les vraies tables ne sont jamais écrites.
     */
    public function testAccountKeysStayEncryptedThroughARoundTrip(): void
    {
        global $DB, $PLUGIN_HOOKS;

        $secured = $this->hooks[Hooks::SECURED_FIELDS]['finops'] ?? [];
        $glpikey = new GLPIKey();
        $copies = [];
        $clear = [];
        $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['finops'] = [];
        foreach ($secured as $field) {
            [$table, $column] = explode('.', (string) $field);
            $copy = self::TABLE . '_' . substr($table, strlen('glpi_plugin_finops_'));
            $copies[$copy] = $table;
            $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['finops'][] = $copy . '.' . $column;
            $clear[$copy][$column] = 'cle-fictive-' . $column . '-' . bin2hex(random_bytes(6));
        }
        $this->assertCount(12, $copies);

        try {
            foreach ($copies as $copy => $table) {
                $DB->dropTable($copy, true);
                $DB->doQuery('CREATE TABLE ' . $DB->quoteName($copy) . ' LIKE ' . $DB->quoteName($table));
                $DB->clearSchemaCache();
                $values = ['name' => 'Compte fictif de sauvegarde'];
                foreach ($clear[$copy] as $column => $value) {
                    $values[$column] = $glpikey->encrypt($value);
                }
                $DB->insert($copy, $values);
            }
            $backup = new Backup('finops', PLUGIN_FINOPS_VERSION, array_keys($copies), [], [], $this->dir, self::KEY);
            $name = $backup->create(Backup::REASON_UNINSTALL);
            $content = $this->content($name);
            foreach ($clear as $columns) {
                foreach ($columns as $value) {
                    $this->assertStringNotContainsString($value, $content);
                }
            }

            foreach (array_keys($copies) as $copy) {
                $DB->delete($copy, ['id' => ['>', 0]]);
            }
            (new BackupRestore($backup))->restore($name);

            foreach ($clear as $copy => $columns) {
                $row = $DB->request(['FROM' => $copy])->current();
                $this->assertIsArray($row);
                $this->assertSame('Compte fictif de sauvegarde', $row['name']);
                foreach ($columns as $column => $value) {
                    $this->assertSame($value, $glpikey->decrypt((string) $row[$column]));
                }
            }
        } finally {
            foreach (array_keys($copies) as $copy) {
                $DB->dropTable($copy, true);
            }
            $DB->clearSchemaCache();
        }
    }

    private function assertBackupRefused(callable $action): void
    {
        try {
            $action();
            $this->fail('Backup accepted');
        } catch (BackupException) {
            $this->addToAssertionCount(1);
        }
    }
}
