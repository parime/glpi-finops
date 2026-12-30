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

use CommonDBTM;
use CronTask;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use GLPIKey;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\CostView;
use GlpiPlugin\Finops\CostViewAccess;
use GlpiPlugin\Finops\CostViewRecipients;
use GlpiPlugin\Finops\CostViewReport;
use GlpiPlugin\Finops\CostViewSender;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\AccountingExportTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\Install\CostViewTables;
use GlpiPlugin\Finops\Install\CronTasks;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\NotificationTargetCostView;
use Group;
use Group_User;
use Notification;
use NotificationTarget;
use PHPUnit\Framework\TestCase;
use Profile;
use Profile_User;
use ProfileRight;
use QueuedNotification;
use Session;
use User;

/**
 * Vues de coûts enregistrées (issue #169) : chacun ne lit et ne reçoit que les coûts de ses entités,
 * même quand la tâche automatique a tous les droits, jamais deux fois la même période. Données
 * fictives, supprimées à la fin ; les messages restent dans la file de GLPI, rien n'est expédié.
 */
final class CostViewTest extends TestCase
{
    private const PROVIDER = 'finops-test-costview';
    private const TODAY = '2026-03-10';

    private int $parent = 0;
    private int $child = 0;
    private int $reader = 0;
    private int $manager = 0;
    /** @var list<array{0: class-string<CommonDBTM>, 1: int}> */
    private array $items = [];
    /** @var array<string, mixed> */
    private array $session = [];
    /** @var array<string, mixed> */
    private array $cfg = [];

    protected function setUp(): void
    {
        global $CFG_GLPI;

        foreach (['use_notifications', 'notifications_mailing', 'admin_email'] as $key) {
            $this->cfg[$key] = $CFG_GLPI[$key] ?? '';
        }
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;
        Session::changeActiveEntities(0, true);
        $suffix = bin2hex(random_bytes(3));
        $this->parent = $this->add(Entity::class, ['name' => 'FinOps vue ' . $suffix, 'entities_id' => 0]);
        $this->child = $this->add(Entity::class, ['name' => 'FinOps vue fille ' . $suffix,
            'entities_id' => $this->parent]);
        Session::changeActiveEntities(0, true);
        $this->reader = $this->profile(READ);
        $this->manager = $this->profile(READ | UPDATE);

        // Février : 100 EUR dans l'entité parente, 40 EUR et 5 USD dans la fille.
        $p = self::PROVIDER;
        $head = "date,provider,account,service,resource,cost,currency\n";
        $this->import($this->parent, $head . "2026-02-05,$p,acct,Compute,vm,100,EUR\n");
        $this->import($this->child, $head . "2026-02-06,$p,acct,Storage,disk,40,EUR\n"
            . "2026-02-07,$p,acct,Storage,disk,5,USD\n");
        $this->session = $_SESSION;
    }

    protected function tearDown(): void
    {
        global $DB, $CFG_GLPI;

        $_SESSION = $this->session;
        foreach (array_reverse($this->items) as [$class, $id]) {
            if ($class === CostView::class) {
                $DB->delete(QueuedNotification::getTable(), ['itemtype' => CostView::class, 'items_id' => $id]);
            }
            (new $class())->delete(['id' => $id], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => self::PROVIDER]);
        $DB->delete(CostTables::RESOURCES, ['provider' => self::PROVIDER]);
        $DB->delete(AccountingExportTables::CLOSED_MONTHS, ['entities_id' => [$this->parent, $this->child]]);
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        foreach ($this->cfg as $key => $value) {
            $CFG_GLPI[$key] = $value;
        }
    }

    /**
     * @param class-string<CommonDBTM> $class
     * @param array<string, mixed>     $input
     */
    private function add(string $class, array $input): int
    {
        $id = (int) (new $class())->add($input);
        $this->assertGreaterThan(0, $id, $class);
        $this->items[] = [$class, $id];

        return $id;
    }

    private function import(int $entity, string $csv): void
    {
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->items[] = [CostImport::class, (new CostImporter())->import($parsed, $entity, 'view.csv')['import']];
    }

    private function profile(int $rights): int
    {
        $id = $this->add(Profile::class, [
            'name' => 'FinOps vue ' . bin2hex(random_bytes(3)), 'interface' => 'central',
        ]);
        ProfileRight::updateProfileRights($id, [Menu::RIGHTNAME => $rights]);

        return $id;
    }

    private function user(int $profile, int $entity, bool $recursive = false): int
    {
        global $DB;

        $name = 'finops-vue-' . bin2hex(random_bytes(4));
        $id = $this->add(User::class, [
            'name' => $name, 'entities_id' => $entity, '_profiles_id' => 0,
            '_useremails' => [-1 => $name . '@example.test'], '_default_email' => -1,
        ]);
        $DB->delete(Profile_User::getTable(), ['users_id' => $id]);
        $DB->insert(Profile_User::getTable(), [
            'users_id' => $id, 'profiles_id' => $profile, 'entities_id' => $entity, 'is_recursive' => (int) $recursive,
        ]);

        return $id;
    }

    /**
     * Session d'un autre utilisateur, limitée à ces entités et à ce droit.
     *
     * @param list<int> $entities
     * @param list<int> $groups
     */
    private function actAs(int $user, int $rights, array $entities, array $groups = []): void
    {
        $_SESSION['glpiID'] = $user;
        $_SESSION['glpiactiveprofile'] = [Menu::RIGHTNAME => $rights, 'interface' => 'central'];
        $_SESSION['glpiactiveentities'] = array_combine($entities, $entities);
        $_SESSION['glpiactive_entity'] = $entities[0];
        $_SESSION['glpiparententities'] = array_values(getAncestorsOf('glpi_entities', $entities[0]));
        $_SESSION['glpigroups'] = $groups;
    }

    private function allowed(int $view, int $right): bool
    {
        return (new CostView())->can($view, $right);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function view(array $input = []): CostView
    {
        $id = $this->add(CostView::class, $input + [
            'name' => 'Monthly review', 'entities_id' => $this->parent, 'is_recursive' => 1, 'group_by' => 'service',
            'period' => 'previous_month', 'provider' => self::PROVIDER, 'frequency' => 'monthly',
        ]);
        $view = new CostView();
        $this->assertTrue($view->getFromDB($id));

        return $view;
    }

    private function subscribe(CostView $view, string $itemtype, int $id): void
    {
        global $DB;

        // Écrit en base : le compte a pu perdre ses droits depuis son ajout.
        $DB->insert(CostViewTables::RECIPIENTS, [
            'plugin_finops_costviews_id' => $view->getID(), 'itemtype' => $itemtype, 'items_id' => $id,
        ]);
    }

    /**
     * @return array{views: int, queued: int, skipped: int}
     */
    private function runTask(CostView $view, string $today = self::TODAY): array
    {
        $before = $_SESSION;
        // Contexte réel de la tâche automatique : GLPI y accorde tous les droits.
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';
        try {
            $this->assertTrue(Session::haveRight(Menu::RIGHTNAME, PURGE));

            return CostViewSender::run(['id' => $view->getID()], $today);
        } finally {
            $_SESSION = $before;
        }
    }

    /**
     * Messages en file d'attente pour une vue : adresse => texte.
     *
     * @return array<string, string>
     */
    private function queued(CostView $view): array
    {
        global $DB;

        $messages = [];
        $rows = $DB->request([
            'FROM'  => QueuedNotification::getTable(),
            'WHERE' => ['itemtype' => CostView::class, 'items_id' => $view->getID()],
        ]);
        foreach ($rows as $row) {
            $body = (string) $row['body_text'];
            $messages[(string) $row['recipient']] = empty($row['is_body_encrypted'])
                ? $body
                : (string) (new GLPIKey())->decrypt($body);
        }

        return $messages;
    }

    private function email(int $user): string
    {
        $item = new User();
        $this->assertTrue($item->getFromDB($user));

        return $item->getDefaultEmail();
    }

    private function sendingStatus(CostView $view, int $user): ?string
    {
        global $DB;

        return $DB->request([
            'FROM'  => CostViewTables::SENDINGS,
            'WHERE' => ['plugin_finops_costviews_id' => $view->getID(), 'users_id' => $user],
            'ORDER' => 'id DESC',
        ])->current()['status'] ?? null;
    }

    public function testScheduledMessagesHoldOnlyWhatEachRecipientMayRead(): void
    {
        global $DB;

        $view = $this->view();
        $whole = $this->user($this->reader, $this->parent, true);
        $parentOnly = $this->user($this->reader, $this->parent);
        $childOnly = $this->user($this->reader, $this->child);
        $noRight = $this->user($this->profile(0), $this->parent, true);
        $elsewhere = $this->user($this->reader, $this->add(Entity::class, [
            'name' => 'FinOps vue autre ' . bin2hex(random_bytes(3)), 'entities_id' => 0,
        ]), true);
        $disabled = $this->user($this->reader, $this->parent, true);
        $DB->update('glpi_users', ['is_active' => 0], ['id' => $disabled]);
        $expired = $this->user($this->reader, $this->parent, true);
        $DB->update('glpi_users', ['end_date' => '2020-01-01 00:00:00'], ['id' => $expired]);
        $deleted = $this->user($this->reader, $this->parent, true);
        $DB->update('glpi_users', ['is_deleted' => 1], ['id' => $deleted]);
        $group = $this->add(Group::class, ['name' => 'FinOps vue', 'entities_id' => 0, 'is_recursive' => 1]);
        foreach ([$parentOnly, $childOnly, $noRight] as $member) {
            $this->add(Group_User::class, ['users_id' => $member, 'groups_id' => $group]);
        }
        $DB->delete(CostViewTables::RECIPIENTS, ['plugin_finops_costviews_id' => $view->getID()]);
        $this->subscribe($view, Group::class, $group);
        // Membre du groupe et destinataire direct : un seul message.
        foreach ([$whole, $parentOnly, $elsewhere, $disabled, $expired, $deleted] as $user) {
            $this->subscribe($view, User::class, $user);
        }

        $this->assertSame(['views' => 1, 'queued' => 3, 'skipped' => 5], $this->runTask($view));

        $messages = $this->queued($view);
        $expected = [$this->email($whole), $this->email($parentOnly), $this->email($childOnly)];
        sort($expected);
        $actual = array_keys($messages);
        sort($actual);
        $this->assertSame($expected, $actual);
        $this->assertStringContainsString('140.00 EUR, 5.00 USD', $messages[$this->email($whole)]);
        $this->assertStringContainsString('100.00 EUR', $messages[$this->email($parentOnly)]);
        foreach (['140.00', '40.00', 'USD', 'Storage'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $messages[$this->email($parentOnly)], $hidden);
        }
        $this->assertStringContainsString('40.00 EUR, 5.00 USD', $messages[$this->email($childOnly)]);
        foreach (['100.00', '140.00', 'Compute'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $messages[$this->email($childOnly)], $hidden);
        }
        foreach ([$noRight, $elsewhere, $disabled, $expired, $deleted] as $user) {
            $this->assertSame(CostViewSender::STATUS_NO_RIGHT, $this->sendingStatus($view, $user));
        }
    }

    public function testAPeriodIsNeverSentTwiceAndAMissedOneIsRetried(): void
    {
        global $DB;

        $view = $this->view();
        $late = $this->user($this->profile(0), $this->parent);
        $this->subscribe($view, User::class, $late);
        $DB->delete(CostViewTables::RECIPIENTS, [
            'plugin_finops_costviews_id' => $view->getID(), 'items_id' => Session::getLoginUserID(),
        ]);
        $reader = $this->user($this->reader, $this->parent);
        $this->subscribe($view, User::class, $reader);

        $this->assertSame(['views' => 1, 'queued' => 1, 'skipped' => 1], $this->runTask($view));
        $this->assertSame(['views' => 1, 'queued' => 0, 'skipped' => 1], $this->runTask($view, '2026-03-31'));
        // Le droit arrive en cours de mois : seul ce destinataire reçoit alors son message.
        $DB->update(Profile_User::getTable(), ['profiles_id' => $this->reader], ['users_id' => $late]);
        $this->assertSame(['views' => 1, 'queued' => 1, 'skipped' => 0], $this->runTask($view));
        $this->assertSame(['views' => 1, 'queued' => 0, 'skipped' => 0], $this->runTask($view));
        $this->assertCount(2, $this->queued($view));

        // Envoi interrompu : jamais rejoué.
        $DB->update(
            CostViewTables::SENDINGS,
            ['status' => CostViewSender::STATUS_PENDING],
            ['plugin_finops_costviews_id' => $view->getID()]
        );
        $this->assertSame(0, $this->runTask($view)['queued']);
        // Mois suivant sans coût : rien n'est envoyé.
        $this->assertSame(['views' => 1, 'queued' => 0, 'skipped' => 2], $this->runTask($view, '2026-04-01'));
        $this->assertSame(CostViewSender::STATUS_EMPTY, $this->sendingStatus($view, $reader));
        $this->assertCount(4, CostViewSender::history((int) $view->getID()));
    }

    public function testNoOtherTargetOfTheNotificationReceivesTheCosts(): void
    {
        global $DB, $CFG_GLPI;

        $CFG_GLPI['admin_email'] = 'finops-admin@example.test';
        $view = $this->view();
        $reader = $this->user($this->reader, $this->child);
        $other = $this->user($this->reader, $this->parent, true);
        $DB->delete(CostViewTables::RECIPIENTS, ['plugin_finops_costviews_id' => $view->getID()]);
        $this->subscribe($view, User::class, $reader);
        $notification = $DB->request([
            'FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => CostView::class],
        ])->current();
        $this->assertNotNull($notification, 'notification créée à l\'installation');
        foreach (
            [[Notification::USER_TYPE, Notification::GLOBAL_ADMINISTRATOR],
                [Notification::PROFILE_TYPE, $this->reader]] as [$type, $target]
        ) {
            $this->add(NotificationTarget::class, [
                'notifications_id' => $notification['id'], 'type' => $type, 'items_id' => $target,
            ]);
        }

        $this->assertSame(1, $this->runTask($view)['queued']);
        $this->assertSame([$this->email($reader)], array_keys($this->queued($view)));
        $this->assertNotSame($other, $reader);

        $target = new NotificationTargetCostView($this->parent, CostViewSender::EVENT, $view);
        $this->assertSame([CostViewSender::EVENT], array_keys($target->getEvents()));
        $this->assertCount(1, $target->notification_targets);
        $this->assertFalse($target->canNotificationContentBeDisclosed(CostViewSender::EVENT));
        $target->addDataForTemplate(CostViewSender::EVENT);
        $this->assertSame([], $target->data, 'aucune donnée sans résultat calculé');
    }

    public function testNothingLeavesWhenTheAuthorLostTheRightOrMailIsOff(): void
    {
        global $DB, $CFG_GLPI;

        $author = $this->user($this->manager, $this->parent, true);
        $reader = $this->user($this->reader, $this->parent);
        $this->actAs($author, READ | UPDATE, [$this->parent, $this->child]);
        $view = $this->view(['period' => 'last_12_months']);
        $this->assertTrue(CostViewRecipients::add($view, User::class, $reader));
        $this->assertSame([$author, $reader], CostViewRecipients::userIds((int) $view->getID()));

        $CFG_GLPI['use_notifications'] = 0;
        $this->assertSame(['views' => 0, 'queued' => 0, 'skipped' => 0], $this->runTask($view));
        $CFG_GLPI['use_notifications'] = 1;

        // Lecture seule : l'auteur se l'envoie encore, plus aux autres.
        $DB->update(Profile_User::getTable(), ['profiles_id' => $this->reader], ['users_id' => $author]);
        $this->assertSame(['views' => 1, 'queued' => 1, 'skipped' => 1], $this->runTask($view));
        $this->assertSame([$this->email($author)], array_keys($this->queued($view)));
        $this->assertSame(CostViewSender::STATUS_OWNER, $this->sendingStatus($view, $reader));

        // Compte sans adresse : signalé dans le journal, pas compté comme envoyé.
        $DB->delete('glpi_useremails', ['users_id' => $author]);
        $this->assertSame(2, $this->runTask($view, '2026-04-01')['skipped']);
        $this->assertSame(CostViewSender::STATUS_NOT_QUEUED, $this->sendingStatus($view, $author));
        $DB->update('glpi_users', ['is_active' => 0], ['id' => $author]);
        $this->assertSame(0, $this->runTask($view)['queued']);
    }

    public function testClosingFrequencyWaitsForTheClosedMonth(): void
    {
        $view = $this->view(['frequency' => 'closing']);
        $reader = $this->user($this->reader, $this->parent, true);
        $this->assertTrue(CostViewRecipients::add($view, User::class, $reader));

        $this->assertSame(0, $this->runTask($view)['views']);
        ClosedMonth::close([$this->parent], '2026-02', 0, 2, '2026-03-09 10:00:00');
        $this->assertSame(1, $this->runTask($view)['views']);
        $this->assertArrayHasKey($this->email($reader), $this->queued($view));
    }

    public function testAViewIsReadByItsAuthorItsGroupAndItsRecipientsOnly(): void
    {
        $group = $this->add(Group::class, ['name' => 'FinOps vue', 'entities_id' => 0, 'is_recursive' => 1]);
        $private = (int) $this->view()->getID();
        $shared = (int) $this->view(['groups_id' => $group])->getID();
        $reader = $this->user($this->reader, $this->child);
        $listed = static fn (): array => array_column(CostView::listing(), 'id');
        foreach ([READ, UPDATE, PURGE] as $right) {
            $this->assertTrue($this->allowed($private, $right));
        }
        $received = $this->view();
        $this->assertTrue(CostViewRecipients::add($received, User::class, $reader));

        $this->actAs($reader, READ, [$this->child]);
        $this->assertFalse($this->allowed($private, READ));
        $this->assertFalse($this->allowed($shared, READ));
        $this->assertTrue($this->allowed((int) $received->getID(), READ));
        $this->assertFalse($this->allowed((int) $received->getID(), UPDATE));
        $this->assertSame([(int) $received->getID()], $listed());
        // Seulement les coûts de son entité, à l'écran comme dans le fichier.
        $report = CostViewReport::build(
            $received->fields,
            CostViewAccess::forSession($received->fields),
            self::TODAY
        );
        $this->assertSame(['EUR' => 40.0, 'USD' => 5.0], $report['totals']);
        $csv = CostViewReport::csv($report, 'service');
        $this->assertStringContainsString('Storage', $csv);
        $this->assertStringNotContainsString('Compute', $csv);

        $this->actAs($reader, READ, [$this->child], [$group]);
        $this->assertTrue($this->allowed($shared, READ));
        $this->assertFalse($this->allowed($shared, UPDATE));
        $this->actAs($reader, READ | UPDATE, [$this->parent, $this->child], [$group]);
        $this->assertTrue($this->allowed($shared, UPDATE));
        $this->assertTrue($this->allowed($shared, PURGE));
        $this->assertFalse($this->allowed($private, UPDATE));

        $this->actAs($reader, 0, [$this->child], [$group]);
        $this->assertFalse($this->allowed($shared, READ));
        $this->assertSame([], CostViewAccess::forSession($received->fields));
    }

    public function testAReaderKeepsPersonalViewsAndWritesToNobodyElse(): void
    {
        $group = $this->add(Group::class, ['name' => 'FinOps vue', 'entities_id' => 0, 'is_recursive' => 1]);
        $other = $this->user($this->reader, $this->parent);
        $reader = $this->user($this->reader, $this->parent);
        $noRight = $this->user($this->profile(0), $this->parent);

        $this->actAs($reader, READ, [$this->parent]);
        $view = $this->view(['users_id' => $other]);
        $this->assertSame($reader, (int) $view->fields['users_id'], 'auteur : toujours la session');
        $this->assertSame([$reader], CostViewRecipients::userIds((int) $view->getID()));
        $this->assertFalse(CostViewRecipients::add($view, User::class, $other));
        $this->assertFalse(CostViewRecipients::add($view, Group::class, $group));
        $id = (int) $view->getID();
        $this->assertFalse($view->update(['id' => $id, 'groups_id' => $group]));
        $this->assertFalse($view->update(['id' => $id, 'name' => ' ']));
        $this->assertFalse($view->update(['id' => $id, 'entities_id' => 0]));
        $this->assertTrue($view->update(['id' => $id, 'users_id' => $other, 'name' => 'Mine', 'period' => 'x']));
        $this->assertSame([$reader, 'Mine', 'previous_month'], [
            (int) $view->fields['users_id'], $view->fields['name'], $view->fields['period'],
        ]);

        $this->actAs($reader, READ | UPDATE, [$this->parent]);
        $this->assertTrue($view->update(['id' => $id, 'groups_id' => $group]));
        $this->assertTrue(CostViewRecipients::add($view, User::class, $other));
        $this->assertTrue(CostViewRecipients::add($view, User::class, $other), 'déjà destinataire');
        $this->assertTrue(CostViewRecipients::add($view, Group::class, $group));
        $this->assertFalse(CostViewRecipients::add($view, User::class, $noRight));
        $this->assertFalse(CostViewRecipients::add($view, Entity::class, $this->parent));
        $this->assertFalse(CostViewRecipients::add(new CostView(), User::class, $reader), 'vue non enregistrée');
        $recipients = CostViewRecipients::listing($view->fields);
        $this->assertCount(3, $recipients);
        CostViewRecipients::remove($id, $recipients[0]['id']);
        $this->assertCount(2, CostViewRecipients::listing($view->fields));

        $view->delete(['id' => $id], true);
        $this->assertSame(0, countElementsInTable(CostViewTables::RECIPIENTS, ['plugin_finops_costviews_id' => $id]));
    }

    public function testReportGroupsFiltersAndSorts(): void
    {
        $build = fn (array $input): array => CostViewReport::build(
            $input + ['group_by' => 'service', 'period' => 'previous_month', 'provider' => self::PROVIDER,
                'account' => '', 'service' => ''],
            [$this->parent, $this->child],
            self::TODAY
        );
        $this->assertSame(['Compute', 'Storage', 'Storage'], array_column($build([])['rows'], 'label'));
        $this->assertSame(['EUR' => 100.0], $build(['service' => 'Compute'])['totals']);
        $this->assertSame([], $build(['account' => 'none'])['rows']);
        $this->assertSame([], $build(['period' => 'current_month'])['rows']);
        $months = $build(['group_by' => 'month', 'period' => 'last_12_months']);
        $this->assertSame(['2026-02', '2026-02'], array_column($months['rows'], 'label'));
        $this->assertSame([140.0, 5.0], array_column($months['rows'], 'amount'));
        $entities = array_column($build(['group_by' => 'entity'])['rows'], 'label');
        $this->assertCount(3, $entities);
        $this->assertNotContains((string) $this->parent, $entities);
        $this->assertContains(self::PROVIDER, CostViewReport::choices()['provider']);
    }

    public function testTheTaskIsOffByDefaultAndThePageRenders(): void
    {
        global $DB;

        $declared = array_column(CronTasks::TASKS, null, 'name')[CostViewSender::CRON_NAME];
        $this->assertSame([CostView::class, CronTask::STATE_DISABLE], [
            $declared['itemtype'], $declared['options']['state'],
        ]);
        $where = ['itemtype' => CostView::class, 'name' => CostViewSender::CRON_NAME];
        $task = $DB->request(['FROM' => CronTask::getTable(), 'WHERE' => $where])->current();
        $this->assertNotNull($task);
        try {
            $DB->update(CronTask::getTable(), ['state' => CronTask::STATE_DISABLE], $where);
            $this->assertFalse(CostView::sendingIsOn());
            $DB->update(CronTask::getTable(), ['state' => CronTask::STATE_WAITING], $where);
            $this->assertTrue(CostView::sendingIsOn());
        } finally {
            $DB->update(CronTask::getTable(), ['state' => $task['state']], $where);
        }
        $this->assertArrayHasKey('description', CostView::cronInfo(CostViewSender::CRON_NAME));
        $this->assertSame([], CostView::cronInfo('other'));

        // Sans fréquence choisie, une vue n'est jamais envoyée.
        $view = $this->view(['frequency' => '']);
        $this->assertSame('none', $view->fields['frequency']);
        $this->assertSame(0, $this->runTask($view)['views']);

        $selected = CostView::present($view->fields);
        $report = CostViewReport::build($view->fields, CostViewAccess::forSession($view->fields), self::TODAY);
        $base = [
            'tabs' => [], 'page_url' => '/costview.php', 'export_url' => '/export.php', 'rows' => [$selected],
            'statuses' => CostViewSender::statuses(), 'choices' => CostViewReport::choices(), 'entity' => 0,
            'groupings' => CostView::groupings(), 'periods' => CostView::periods(),
            'frequencies' => CostView::frequencies(), 'history' => [['date' => '2026-03-10 08:00:00', 'user' => 'x',
                'period' => '2026-03', 'status' => 'queued']],
            'recipients' => [['id' => 7, 'is_group' => false, 'name' => 'x', 'reads' => false]],
        ];
        $render = static fn (array $with): string => TemplateRenderer::getInstance()
            ->render('@finops/costviews.html.twig', $with + $base);
        $page = $render(['selected' => ['frequency' => 'weekly'] + $selected, 'report' => $report, 'editable' => true,
            'creating' => false, 'can_share' => true, 'sending_on' => false]);
        foreach (['name="purge"', 'name="add_group"', 'alert-warning', '100.00 EUR', 'Monthly review'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $reader = $render(['selected' => $selected, 'report' => ['rows' => []] + $report, 'editable' => false,
            'creating' => false, 'can_share' => false, 'sending_on' => true]);
        $this->assertStringNotContainsString('<form', $reader);
        $this->assertStringContainsString('name="add"', $render(['selected' => null, 'report' => null,
            'editable' => false, 'creating' => true, 'can_share' => false, 'sending_on' => true]));
    }

    public function testTheAutomaticActionReportsItsVolume(): void
    {
        global $DB, $CFG_GLPI;

        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(CostView::class, CostViewSender::CRON_NAME));
        // Les autres vues de l'instance ne partent pas pendant ce test.
        $others = array_column(iterator_to_array($DB->request([
            'FROM' => CostViewTables::VIEWS, 'WHERE' => ['NOT' => ['frequency' => 'none']],
        ]), false), 'frequency', 'id');
        $DB->update(CostViewTables::VIEWS, ['frequency' => 'none'], ['id' => ['>', 0]]);
        try {
            $this->assertSame(0, CostView::cronCostviewreports($task));
            $this->view(['provider' => 'finops-no-such-provider']);
            $this->assertSame(1, CostView::cronCostviewreports($task));
            $CFG_GLPI['use_notifications'] = 0;
            $this->assertSame(0, CostView::cronCostviewreports($task));
        } finally {
            foreach ($others as $id => $frequency) {
                $DB->update(CostViewTables::VIEWS, ['frequency' => $frequency], ['id' => $id]);
            }
        }
    }
}
