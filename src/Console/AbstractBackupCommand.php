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

namespace GlpiPlugin\Finops\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Finops\Install\Backup;
use GlpiPlugin\Finops\Install\BackupException;
use GlpiPlugin\Finops\Install\BackupRestore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputOption;

/**
 * Base des commandes console du composant « Sauvegarde » (#37) : plugins:finops:backup:*.
 * La console est réservée à l'exploitant du serveur ; aucune page web ne lit ni ne sert les
 * fichiers de sauvegarde.
 */
abstract class AbstractBackupCommand extends AbstractCommand
{
    public function __construct(private readonly ?Backup $backup = null)
    {
        parent::__construct();
    }

    protected function backup(): Backup
    {
        return $this->backup ?? Backup::forPlugin();
    }

    /** Option « --apply » : sans elle, une restauration n'est qu'une simulation. */
    protected function addApplyOption(): void
    {
        $help = __('Write the restore (without it: simulation only)', 'finops');
        $this->addOption('apply', null, InputOption::VALUE_NONE, $help);
    }

    /**
     * Simulation puis, avec --apply, restauration ; message d'erreur traduit en cas de refus.
     */
    protected function restore(string $name, bool $apply): int
    {
        $restore = new BackupRestore($this->backup());
        try {
            $plan = $restore->plan($name);
            $this->describe($name, $plan);
            $restore->checkVersion($plan);
            if (!$apply) {
                $this->comment(
                    __('Simulation only, nothing was written. Run again with --apply to restore.', 'finops'),
                );

                return Command::SUCCESS;
            }
            $result = $restore->restore($name);
        } catch (BackupException $e) {
            $this->error(__('Restore refused: %s', 'finops'), $e);

            return Command::FAILURE;
        }
        if ($result['safety'] !== null) {
            $this->output->writeln(sprintf(
                __('Data replaced by the restore saved first in %s.', 'finops'),
                self::escape($result['safety']),
            ));
        }
        $this->output->writeln('<info>' . __('Restore done.', 'finops') . '</info>');

        return Command::SUCCESS;
    }

    protected function error(string $format, \Throwable $e): void
    {
        $this->output->writeln('<error>' . sprintf($format, self::escape($e->getMessage())) . '</error>');
    }

    protected function comment(string $text): void
    {
        $this->output->writeln('<comment>' . $text . '</comment>');
    }

    protected static function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }

    /**
     * @param array<string, mixed> $plan
     */
    private function describe(string $name, array $plan): void
    {
        $header = $plan['header'];
        $versions = Backup::versions($header);
        $this->output->writeln(sprintf(
            __('Backup %1$s: version %2$s, made on %3$s (%4$s).', 'finops'),
            self::escape($name),
            self::escape($versions['version'] !== '' ? $versions['version'] : __('Unknown')),
            self::escape((string) ($header['created'] ?? '')),
            self::escape((string) ($header['reason'] ?? '')),
        ));
        if ($versions['target'] !== '') {
            $this->output->writeln(sprintf(
                __('Copy of the data taken before the update to version %s.', 'finops'),
                self::escape($versions['target']),
            ));
        }
        foreach ($plan['tables'] as $table => $count) {
            $this->output->writeln(sprintf(
                __('Table %1$s: %2$d row(s) in the backup replace the %3$d current row(s).', 'finops'),
                self::escape($table),
                $count['backup'],
                $count['current'],
            ));
        }
        $this->output->writeln(sprintf(
            __('Settings: %1$d value(s). Rights: %2$d profile right(s).', 'finops'),
            $plan['config'],
            $plan['rights'],
        ));
        if ($plan['state'] === Backup::STATE_UPDATE) {
            $this->comment(__(
                'Older data: the plugin is marked as to be updated, run its update to replay the migration.',
                'finops'
            ));
        }
    }
}
