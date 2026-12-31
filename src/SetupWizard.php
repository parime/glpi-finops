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

use CronTask;
use InvalidArgumentException;
use Session;

/**
 * Issue #128 : assistant de première configuration, composant commun de la charte
 * (parime/glpi-plugin-template#37), repris et branché sur les étapes de FinOps.
 *
 * Le plugin déclare ses étapes (forPlugin()) : clé, titre, explication, calcul de l'état (Fait, À
 * faire, Facultatif), lien vers le réglage, chemin complet du menu et droit éventuel pour voir
 * l'étape. Le composant gère l'affichage (onglet « Assistant de configuration » de la page de
 * configuration, templates/_setup_wizard.html.twig), « Passer » et « Terminer », et le retour
 * depuis la page de configuration (paramètre wizard=1). Il ne modifie **aucun réglage** du plugin :
 * il ne garde que son propre état (étapes passées, assistant terminé) dans la configuration du
 * cœur (contexte plugin:finops, retiré à la désinstallation).
 *
 * Ajout repris d'AssetSign : l'ouverture automatique (shouldOpenAutomatically()), à la première
 * visite de la page de configuration, tant que l'assistant n'est pas terminé et qu'une étape reste
 * à faire, une fois par session.
 */
final class SetupWizard
{
    public const STATE_DONE     = 'done';
    public const STATE_TODO     = 'todo';
    public const STATE_OPTIONAL = 'optional';

    /** État de l'assistant dans le contexte de configuration du plugin (retiré à la désinstallation). */
    public const KEY_FINISHED = 'setup_wizard_finished';
    public const KEY_SKIPPED  = 'setup_wizard_skipped';

    /** Ouverture automatique déjà faite dans cette session (une seule fois par connexion). */
    public const SESSION_OPENED = 'plugin_finops_setup_wizard_opened';

    private const CONTEXT = 'plugin:finops';

    /** Tâches automatiques utiles à toute installation (les lectures payantes sont facultatives). */
    public const ESSENTIAL_TASKS = [BudgetMonitor::CRON_NAME, CostAnomaly::CRON_NAME];

    /**
     * @var array<string, array{
     *     title: string, description: string, state: \Closure(): string, url: string, path: string,
     *     right: array{0: string, 1: int}|null,
     * }>
     */
    private array $steps = [];

    /**
     * @param \Closure(string): array<string, string> $load lecture de la configuration (contexte)
     * @param \Closure(string, array<string, string>): void $save écriture de la configuration
     */
    public function __construct(
        private readonly string $context,
        private readonly \Closure $load,
        private readonly \Closure $save,
    ) {
    }

    /** Assistant de FinOps, branché sur la configuration du cœur. */
    public static function forPlugin(): self
    {
        $wizard = new self(
            self::CONTEXT,
            static fn (string $context): array => \Config::getConfigurationValues(
                $context,
                [self::KEY_FINISHED, self::KEY_SKIPPED],
            ),
            static function (string $context, array $values): void {
                \Config::setConfigurationValues($context, $values);
            },
        );
        $settings = __('Setup > Plugins > FinOps', 'finops');
        $management = __('Management > FinOps', 'finops');

        return $wizard
            ->addStep(
                'sources',
                __('Connect at least one cost source', 'finops'),
                __(
                    'Without a cost source, every FinOps page stays empty. Add an AWS account, an Azure '
                    . 'subscription, an OVHcloud account or a Sangfor platform (read only), or import a CSV cost '
                    . 'file from Management > FinOps > Import.',
                    'finops'
                ),
                static fn (): string => self::hasCostSource() ? self::STATE_DONE : self::STATE_TODO,
                self::configUrl(ConfigPage::TAB_SOURCES),
                $settings . ' > ' . __('Cost sources', 'finops'),
            )
            ->addStep(
                'currency',
                __('Check the default currency', 'finops'),
                __(
                    'Used when a cost line gives no currency, and for the budgets. The euro is used until the '
                    . 'settings are saved once: check it, change it if needed, then save.',
                    'finops'
                ),
                static fn (): string => self::currencySaved() ? self::STATE_DONE : self::STATE_TODO,
                self::configUrl(ConfigPage::TAB_GENERAL),
                $settings . ' > ' . __('General', 'finops'),
            )
            ->addStep(
                'budgets',
                __('Create a first budget', 'finops'),
                __(
                    'A budget follows the costs of an entity, a provider, an account or a cost center over a '
                    . 'month, a quarter or a year, and raises an alert at its thresholds.',
                    'finops'
                ),
                static fn (): string => countElementsInTable(CostBudget::getTable()) > 0
                    ? self::STATE_DONE
                    : self::STATE_TODO,
                Menu::url(Menu::TAB_BUDGETS),
                $management . ' > ' . CostBudget::getTypeName(2),
                [Menu::RIGHTNAME, READ],
            )
            ->addStep(
                'chargeback',
                __('Define the chargeback rules', 'finops'),
                __(
                    'A chargeback rule sends the costs of a tag, an account or a provider to an entity or a cost '
                    . 'center, and spreads the shared costs. It feeds the showback and the accounting export.',
                    'finops'
                ),
                static fn (): string => countElementsInTable(ChargebackRule::getTable()) > 0
                    ? self::STATE_DONE
                    : self::STATE_TODO,
                Menu::url(Menu::TAB_ALLOCATION),
                $management . ' > ' . __('Allocation', 'finops'),
                [Menu::RIGHTNAME, READ],
            )
            ->addStep(
                'timecredits',
                __('Follow the time credits of the contracts', 'finops'),
                __(
                    'Optional: a time credit counts the hours spent on the tickets of a GLPI contract against the '
                    . 'hours bought, and warns before they run out.',
                    'finops'
                ),
                static fn (): string => countElementsInTable(TimeCredit::getTable()) > 0
                    ? self::STATE_DONE
                    : self::STATE_OPTIONAL,
                Menu::url(TimeCredit::PAGE),
                $management . ' > ' . CostBudget::getTypeName(2) . ' > ' . TimeCredit::getTypeName(2),
                [Menu::RIGHTNAME, READ],
            )
            ->addStep(
                'crontasks',
                __('Check the automatic actions', 'finops'),
                __(
                    'The budget alerts and the cost anomalies are computed by GLPI automatic actions: they must be '
                    . 'enabled and GLPI must run them (cron). The scheduled reads of AWS and Azure stay disabled '
                    . 'until you turn them on.',
                    'finops'
                ),
                static fn (): string => self::cronState(
                    self::pluginTasks(),
                    countElementsInTable(AwsAccount::getTable(), ['is_scheduled' => 1]) > 0,
                    countElementsInTable(AzureSubscription::getTable(), ['is_scheduled' => 1]) > 0,
                ),
                CronTask::getSearchURL(),
                __('Setup > Automatic actions', 'finops'),
                ['config', UPDATE],
            )
            ->addStep(
                'rights',
                __('Give the FinOps rights to the profiles', 'finops'),
                __(
                    'At installation, only the profiles that can change the GLPI configuration get the FinOps '
                    . 'rights. Open the FinOps tab of each profile that reads the costs or manages the budgets.',
                    'finops'
                ),
                static fn (): string => self::otherProfilesHaveRights() ? self::STATE_DONE : self::STATE_TODO,
                \Profile::getSearchURL(),
                __('Administration > Profiles > (profile) > FinOps', 'finops'),
                ['profile', READ],
            );
    }

    /** Racine des adresses de GLPI (vide quand GLPI est servi à la racine du site). */
    public static function rootDoc(): string
    {
        global $CFG_GLPI;

        return (string) ($CFG_GLPI['root_doc'] ?? '');
    }

    /** Onglet de la page de configuration ouvert depuis l'assistant (bouton de retour affiché). */
    public static function configUrl(string $tab): string
    {
        return Menu::url('config', ['tab' => $tab, 'wizard' => 1]);
    }

    /**
     * Déclare une étape. Le lien est un chemin de GLPI (« /… »), jamais une adresse extérieure.
     *
     * @param \Closure(): string            $state STATE_DONE, STATE_TODO ou STATE_OPTIONAL
     * @param array{0: string, 1: int}|null $right droit nécessaire pour voir l'étape
     */
    public function addStep(
        string $key,
        string $title,
        string $description,
        \Closure $state,
        string $url,
        string $path,
        ?array $right = null,
    ): self {
        if (preg_match('/^[a-z0-9_]+$/', $key) !== 1 || isset($this->steps[$key])) {
            throw new InvalidArgumentException(sprintf('Invalid or duplicate step key "%s".', $key));
        }
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            throw new InvalidArgumentException(sprintf('Step "%s" must link to a GLPI page.', $key));
        }
        $this->steps[$key] = [
            'title'       => $title,
            'description' => $description,
            'state'       => $state,
            'url'         => $url,
            'path'        => $path,
            'right'       => $right,
        ];

        return $this;
    }

    /**
     * Étapes visibles avec le profil actif, leur état calculé et le choix « Passer ».
     *
     * @return list<array{
     *     key: string, title: string, description: string, state: string, skipped: bool, url: string,
     *     path: string,
     * }>
     */
    public function steps(): array
    {
        $skipped = $this->skipped();
        $steps = [];
        foreach ($this->steps as $key => $step) {
            if ($step['right'] !== null && !Session::haveRight($step['right'][0], $step['right'][1])) {
                continue;
            }
            $state = ($step['state'])();
            if (!in_array($state, [self::STATE_DONE, self::STATE_TODO, self::STATE_OPTIONAL], true)) {
                throw new InvalidArgumentException(sprintf('Invalid state "%s" for step "%s".', $state, $key));
            }
            $steps[] = [
                'key'         => $key,
                'title'       => $step['title'],
                'description' => $step['description'],
                'state'       => $state,
                'skipped'     => $state !== self::STATE_DONE && in_array($key, $skipped, true),
                'url'         => $step['url'],
                'path'        => $step['path'],
            ];
        }

        return $steps;
    }

    /**
     * Avancement : étapes faites, et étapes encore à faire (ni faites, ni passées, ni facultatives).
     *
     * @param list<array{state: string, skipped: bool}>|null $steps
     * @return array{done: int, total: int, remaining: int}
     */
    public function progress(?array $steps = null): array
    {
        $steps ??= $this->steps();
        $done = 0;
        $remaining = 0;
        foreach ($steps as $step) {
            if ($step['state'] === self::STATE_DONE) {
                $done++;
            } elseif ($step['state'] === self::STATE_TODO && !$step['skipped']) {
                $remaining++;
            }
        }

        return ['done' => $done, 'total' => count($steps), 'remaining' => $remaining];
    }

    public function isFinished(): bool
    {
        return ($this->values()[self::KEY_FINISHED] ?? '0') === '1';
    }

    /**
     * Ouverture automatique à la place de l'onglet Général : assistant ni terminé ni passé, au moins
     * une étape encore à faire, et pas déjà ouvert dans cette session. Une installation déjà
     * configurée (rien à faire) n'est donc jamais interrompue.
     *
     * @param array<string, mixed> $session session de la personne (marquée à l'ouverture)
     */
    public function shouldOpenAutomatically(array &$session): bool
    {
        if (!empty($session[self::SESSION_OPENED]) || $this->isFinished()) {
            return false;
        }
        if ($this->progress()['remaining'] === 0) {
            return false;
        }
        $session[self::SESSION_OPENED] = true;

        return true;
    }

    /**
     * Action de l'utilisateur (formulaire POST de l'onglet) : skip, unskip, finish, reopen.
     * Une clé d'étape inconnue ou une action inconnue est refusée.
     */
    public function handle(string $action, string $step = ''): void
    {
        if (in_array($action, ['skip', 'unskip'], true) && !isset($this->steps[$step])) {
            throw new InvalidArgumentException(sprintf('Unknown step "%s".', $step));
        }
        $skipped = $this->skipped();
        match ($action) {
            'skip'   => $this->writeSkipped([...$skipped, $step]),
            'unskip' => $this->writeSkipped(array_diff($skipped, [$step])),
            'finish' => $this->write(self::KEY_FINISHED, '1'),
            'reopen' => $this->write(self::KEY_FINISHED, '0'),
            default  => throw new InvalidArgumentException(sprintf('Unknown action "%s".', $action)),
        };
    }

    /** État de l'assistant retiré à la désinstallation. */
    public static function uninstall(): void
    {
        \Config::deleteConfigurationValues(self::CONTEXT, [self::KEY_FINISHED, self::KEY_SKIPPED]);
    }

    /**
     * Tâches automatiques : faites quand les tâches indispensables (alertes de budget, anomalies)
     * sont activées et ont déjà tourné au moins une fois (le cron de GLPI fonctionne), et que la
     * lecture planifiée d'AWS ou d'Azure est activée dès qu'un compte la demande.
     *
     * @param array<string, array{state: int, lastrun: ?string}> $tasks tâches du plugin, par nom
     */
    public static function cronState(array $tasks, bool $awsScheduled, bool $azureScheduled): string
    {
        foreach (self::ESSENTIAL_TASKS as $name) {
            $task = $tasks[$name] ?? null;
            if ($task === null || $task['state'] === CronTask::STATE_DISABLE || $task['lastrun'] === null) {
                return self::STATE_TODO;
            }
        }
        $required = array_keys(array_filter([
            AwsAccount::CRON_NAME        => $awsScheduled,
            AzureSubscription::CRON_NAME => $azureScheduled,
        ]));
        foreach ($required as $name) {
            if (($tasks[$name]['state'] ?? CronTask::STATE_DISABLE) === CronTask::STATE_DISABLE) {
                return self::STATE_TODO;
            }
        }

        return self::STATE_DONE;
    }

    /**
     * Tâches automatiques du plugin (Configuration > Actions automatiques), par nom.
     *
     * @return array<string, array{state: int, lastrun: ?string}>
     */
    private static function pluginTasks(): array
    {
        global $DB;

        $tasks = [];
        $iterator = $DB->request([
            'SELECT' => ['name', 'state', 'lastrun'],
            'FROM'   => CronTask::getTable(),
            'WHERE'  => ['itemtype' => ['LIKE', addcslashes('GlpiPlugin\\Finops\\', '\\') . '%']],
        ]);
        foreach ($iterator as $row) {
            $tasks[(string) $row['name']] = [
                'state'   => (int) $row['state'],
                'lastrun' => $row['lastrun'] === null ? null : (string) $row['lastrun'],
            ];
        }

        return $tasks;
    }

    /** Au moins un compte de fournisseur (AWS, Azure, OVHcloud, Scaleway, OpenCost...) ou un fichier importé. */
    private static function hasCostSource(): bool
    {
        $classes = [
            AiAccount::class, AwsAccount::class, AzureSubscription::class, GcpAccount::class, OvhAccount::class,
            SangforAccount::class, ScalewayAccount::class, OpenCostCluster::class, ImportSource::class,
            VirtPlatform::class, OutscaleAccount::class,
            CostImport::class,
        ];
        foreach ($classes as $class) {
            if (countElementsInTable($class::getTable()) > 0) {
                return true;
            }
        }

        return false;
    }

    /** Devise enregistrée au moins une fois (sinon l'euro par défaut, jamais confirmé). */
    private static function currencySaved(): bool
    {
        $stored = \Config::getConfigurationValues(self::CONTEXT, ['default_currency']);

        return ($stored['default_currency'] ?? '') !== '';
    }

    /**
     * Un profil qui ne modifie pas la configuration de GLPI a-t-il un droit FinOps ? (Ceux qui la
     * modifient reçoivent tous les droits à l'installation.)
     */
    private static function otherProfilesHaveRights(): bool
    {
        global $DB;

        $admins = [];
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'config']]) as $row) {
            if (((int) $row['rights'] & UPDATE) === UPDATE) {
                $admins[] = (int) $row['profiles_id'];
            }
        }
        $where = ['name' => Menu::RIGHTNAME, 'rights' => ['>', 0]];
        if ($admins !== []) {
            $where['NOT'] = ['profiles_id' => $admins];
        }

        return countElementsInTable('glpi_profilerights', $where) > 0;
    }

    /** @return list<string> */
    private function skipped(): array
    {
        $decoded = json_decode($this->values()[self::KEY_SKIPPED] ?? '[]', true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /** @return array<string, string> */
    private function values(): array
    {
        return ($this->load)($this->context);
    }

    private function write(string $key, string $value): void
    {
        ($this->save)($this->context, [$key => $value]);
    }

    /** @param array<string> $skipped */
    private function writeSkipped(array $skipped): void
    {
        $this->write(self::KEY_SKIPPED, (string) json_encode(array_values(array_unique($skipped))));
    }
}
