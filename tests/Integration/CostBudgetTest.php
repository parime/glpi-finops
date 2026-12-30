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

use Budget;
use CronTask;
use Entity;
use GlpiPlugin\Finops\BudgetAlert;
use GlpiPlugin\Finops\BudgetMath;
use GlpiPlugin\Finops\BudgetMonitor;
use GlpiPlugin\Finops\BudgetTicket;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\CostBudget;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Install\BudgetTables;
use GlpiPlugin\Finops\Install\CostTables;
use GlpiPlugin\Finops\NotificationTargetCostBudget;
use Notification;
use NotificationTemplate;
use PHPUnit\Framework\TestCase;
use Session;
use Ticket;

/**
 * Budgets et alertes (issue #9) sur des coûts importés par l'import CSV dans la base de test :
 * portées (entité, fournisseur, compte, centre de coût, étiquette), devise, entités filles,
 * projection, statuts, alertes enregistrées une seule fois par période, notification, lien avec un
 * budget natif de GLPI. Données fictives, supprimées à la fin. Aucun texte traduit comparé.
 */
final class CostBudgetTest extends TestCase
{
    private const PROVIDER = 'finops-test-budget';
    private const TODAY = '2026-03-10';

    /** @var array<string, string> */
    private array $config = [];
    private int $import = 0;
    private int $childImport = 0;
    private int $parent = 0;
    private int $child = 0;
    /** @var list<int> */
    private array $budgets = [];
    private int $coreBudget = 0;
    /** @var list<int> */
    private array $tickets = [];

    protected function setUp(): void
    {
        $this->config = Config::load();
        Config::save(['budget_warning' => '80', 'budget_critical' => '100', 'cost_center_tag' => 'cost-center']
            + $this->config);
        Session::changeActiveEntities(0, true);

        // Entité de test (fille de la racine) et sa propre fille : la base partagée peut contenir
        // d'autres coûts dans la racine.
        $suffix = bin2hex(random_bytes(3));
        $this->parent = (int) (new Entity())->add(['name' => 'FinOps budget ' . $suffix, 'entities_id' => 0]);
        $this->child = (int) (new Entity())->add(['name' => 'FinOps budget child ' . $suffix,
            'entities_id' => $this->parent]);
        $this->assertGreaterThan(0, $this->child);
        Session::changeActiveEntities(0, true);

        // Dix jours à 10 EUR sur le compte acct-1 (centre de coût CC1, env=prod), plus un compte
        // acct-2 (5 EUR par jour, centre de coût CC2) et une ligne en dollars, ignorée par un budget
        // en euros.
        $p = self::PROVIDER;
        $csv = "date,provider,account,service,resource,cost,currency,tags\n";
        for ($day = 1; $day <= 10; $day++) {
            $date = sprintf('2026-03-%02d', $day);
            $csv .= "$date,$p,acct-1,Compute,vm-main,10,EUR,cost-center=CC1;env=prod\n";
            $csv .= "$date,$p,acct-2,Storage,disk-side,5,EUR,Cost-Center=cc2;env=dev\n";
        }
        $csv .= "2026-03-05,$p,acct-1,Compute,vm-usd,999,USD,cost-center=CC1\n";
        // Un autre fournisseur, hors des budgets par fournisseur.
        $csv .= "2026-03-05,$p-other,acct-9,Compute,vm-other,1000,EUR,\n";
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString($csv);
        $this->import = (new CostImporter())->import($parsed, $this->parent, 'budget-test.csv')['import'];

        // Entité fille avec 100 EUR le 2026-03-03.
        $parsed = (new CsvCostParser('EUR', 1048576))->parseString(
            "date,provider,account,service,resource,cost,currency\n2026-03-03,$p,acct-child,Compute,vm-child,100,EUR\n"
        );
        $this->childImport = (new CostImporter())->import($parsed, $this->child, 'budget-child.csv')['import'];
    }

    protected function tearDown(): void
    {
        global $DB;

        foreach ($this->tickets as $id) {
            (new Ticket())->delete(['id' => $id], true);
        }
        $DB->delete(BudgetTables::TICKETS, ['plugin_finops_costbudgets_id' => $this->budgets ?: [0]]);
        foreach ($this->budgets as $id) {
            (new CostBudget())->delete(['id' => $id], true);
        }
        $DB->delete(BudgetTables::ALERTS, ['plugin_finops_costbudgets_id' => $this->budgets ?: [0]]);
        foreach ([$this->import, $this->childImport] as $import) {
            (new CostImport())->delete(['id' => $import], true);
        }
        $DB->delete(CostTables::LINES, ['provider' => [self::PROVIDER, self::PROVIDER . '-other']]);
        $DB->delete(CostTables::RESOURCES, ['provider' => [self::PROVIDER, self::PROVIDER . '-other']]);
        if ($this->coreBudget > 0) {
            (new Budget())->delete(['id' => $this->coreBudget], true);
        }
        foreach ([$this->child, $this->parent] as $entity) {
            if ($entity > 0) {
                (new Entity())->delete(['id' => $entity], true);
            }
        }
        Config::save($this->config);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function budget(array $input): int
    {
        $budget = new CostBudget();
        // Les valeurs données l'emportent sur celles par défaut.
        $id = (int) $budget->add($input + [
            'entities_id' => $this->parent, 'name' => 'Test ' . bin2hex(random_bytes(3)), 'period' => 'month',
            'currency' => 'EUR', 'scope_type' => 'provider', 'scope_value' => self::PROVIDER,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->budgets[] = $id;

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(int $id): array
    {
        $budget = new CostBudget();
        $this->assertTrue($budget->getFromDB($id));

        return BudgetMonitor::evaluate($budget->fields, self::TODAY);
    }

    public function testScopesSelectTheRightCostLines(): void
    {
        // Fournisseur : acct-1 (100) + acct-2 (50) en euros, dollars ignorés.
        $e = $this->evaluate($this->budget(['amount' => 1000]));
        $this->assertSame(150.0, $e['consumed']);
        $this->assertSame('2026-03-10', $e['last_date']);
        $this->assertSame('2026-03', $e['period_key']);
        // Compte.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'scope_type' => 'account', 'scope_value' => 'acct-2']));
        $this->assertSame(50.0, $e['consumed']);
        // Centre de coût : clé de l'étiquette et valeur comparées sans la casse.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'scope_type' => 'cost_center', 'scope_value' => 'cc1']));
        $this->assertSame(100.0, $e['consumed']);
        $e = $this->evaluate($this->budget(['amount' => 1000, 'scope_type' => 'cost_center', 'scope_value' => 'CC2']));
        $this->assertSame(50.0, $e['consumed']);
        // Étiquette clé=valeur.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'scope_type' => 'tag', 'scope_value' => 'env=dev']));
        $this->assertSame(50.0, $e['consumed']);
        // Entité seule : tous les fournisseurs en euros (150 + 1000), pas l'entité fille.
        $e = $this->evaluate($this->budget(['amount' => 5000, 'scope_type' => 'entity', 'scope_value' => 'ignored']));
        $this->assertSame(1150.0, $e['consumed']);
        // Entité et ses filles.
        $e = $this->evaluate($this->budget(['amount' => 5000, 'scope_type' => 'entity', 'is_recursive' => 1]));
        $this->assertSame(1250.0, $e['consumed']);
        // Devise du budget : rien en dollars sur acct-2.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'currency' => 'USD', 'scope_type' => 'account',
            'scope_value' => 'acct-1']));
        $this->assertSame(999.0, $e['consumed']);
        $this->assertSame('2026-03-05', $e['last_date']);
    }

    public function testProjectionAndStatusPerPeriod(): void
    {
        // 150 sur 10 jours : 465 projetés sur le mois ; budget 1000 : dans les clous.
        $e = $this->evaluate($this->budget(['amount' => 1000]));
        $this->assertSame(465.0, $e['projected']);
        $this->assertSame(15, $e['ratio']);
        $this->assertSame(850.0, $e['remaining']);
        $this->assertSame(BudgetMath::STATUS_OK, $e['status']);
        $this->assertSame([], $e['levels']);
        // Budget 400 : 37 % consommés mais projection au-dessus : en risque.
        $e = $this->evaluate($this->budget(['amount' => 400]));
        $this->assertSame(BudgetMath::STATUS_AT_RISK, $e['status']);
        $this->assertSame([BudgetMath::LEVEL_PROJECTION], $e['levels']);
        // Même budget sans surveillance de la projection : dans les clous.
        $e = $this->evaluate($this->budget(['amount' => 400, 'alert_projection' => 0]));
        $this->assertSame(BudgetMath::STATUS_OK, $e['status']);
        // Budget 180 : 83 %, seuil d'alerte atteint.
        $e = $this->evaluate($this->budget(['amount' => 180]));
        $this->assertSame(BudgetMath::STATUS_WARNING, $e['status']);
        $this->assertSame([BudgetMath::LEVEL_WARNING, BudgetMath::LEVEL_PROJECTION], $e['levels']);
        // Budget 100 : dépassé.
        $e = $this->evaluate($this->budget(['amount' => 100]));
        $this->assertSame(BudgetMath::STATUS_EXCEEDED, $e['status']);
        $this->assertSame(-50.0, $e['remaining']);
        // Seuils propres au budget : 50 % d'alerte.
        $e = $this->evaluate($this->budget(['amount' => 280, 'warning_threshold' => 50, 'critical_threshold' => 120]));
        $this->assertSame(BudgetMath::STATUS_WARNING, $e['status']);
        // Trimestre : 69 jours écoulés sur 90.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'period' => 'quarter']));
        $this->assertSame('2026-Q1', $e['period_key']);
        $this->assertSame(round(150 / 69 * 90, 4), $e['projected']);
        // Année.
        $e = $this->evaluate($this->budget(['amount' => 1000, 'period' => 'year']));
        $this->assertSame('2026', $e['period_key']);
        $this->assertSame('2026-12-31', $e['period_end']);
        // Période sans donnée.
        $budget = new CostBudget();
        $budget->getFromDB($this->budget(['amount' => 1000]));
        $e = BudgetMonitor::evaluate($budget->fields, '2025-06-15');
        $this->assertSame(0.0, $e['consumed']);
        $this->assertNull($e['projected']);
        $this->assertSame(BudgetMath::STATUS_NO_DATA, $e['status']);
    }

    public function testInputIsValidatedAndBounded(): void
    {
        $budget = new CostBudget();
        // Sans nom, sans montant, sans valeur de portée, étiquette sans « = » : refusés.
        $e = $this->parent;
        $this->assertFalse($budget->add(['entities_id' => $e, 'amount' => 10, 'scope_type' => 'entity']));
        $this->assertFalse($budget->add(['entities_id' => $e, 'name' => 'x', 'amount' => 0, 'scope_type' => 'entity']));
        $this->assertFalse($budget->add(['entities_id' => $e, 'name' => 'x', 'amount' => 10,
            'scope_type' => 'provider']));
        $this->assertFalse($budget->add(['entities_id' => $e, 'name' => 'x', 'amount' => 10, 'scope_type' => 'tag',
            'scope_value' => 'env']));

        $id = $this->budget(['name' => " <b>Prod</b>\t", 'amount' => '1 234,5', 'currency' => 'usd',
            'period' => 'decade', 'scope_type' => 'nowhere', 'scope_value' => 'kept?', 'warning_threshold' => '9999',
            'critical_threshold' => 'abc', 'users_id' => -4]);
        $this->assertTrue($budget->getFromDB($id));
        $this->assertSame('<b>Prod</b>', $budget->fields['name']);
        $this->assertSame('1234.5000', $budget->fields['amount']);
        $this->assertSame('USD', $budget->fields['currency']);
        $this->assertSame('month', $budget->fields['period']);
        $this->assertSame('entity', $budget->fields['scope_type']);
        $this->assertSame('', $budget->fields['scope_value']);
        $this->assertSame(BudgetMath::MAX_THRESHOLD, (int) $budget->fields['warning_threshold']);
        $this->assertSame(100, (int) $budget->fields['critical_threshold']);
        $this->assertSame(0, (int) $budget->fields['users_id']);
        $this->assertSame(1, (int) $budget->fields['is_active']);
        $this->assertSame(1, (int) $budget->fields['alert_projection']);

        // Modification partielle : les champs absents sont gardés ; passage à une portée fournisseur.
        $this->assertTrue($budget->update(['id' => $id, 'scope_type' => 'provider', 'scope_value' => self::PROVIDER,
            'is_active' => 0]));
        $this->assertTrue($budget->getFromDB($id));
        $this->assertSame('USD', $budget->fields['currency']);
        $this->assertSame(self::PROVIDER, $budget->fields['scope_value']);
        $this->assertSame(0, (int) $budget->fields['is_active']);
    }

    public function testAlertsAreRecordedOncePerPeriodAndNotified(): void
    {
        $exceeded = $this->budget(['amount' => 100]);
        $atRisk = $this->budget(['amount' => 400]);
        $fine = $this->budget(['amount' => 1000]);
        $inactive = $this->budget(['amount' => 10, 'is_active' => 0]);
        $where = ['id' => [$exceeded, $atRisk, $fine, $inactive]];

        $result = BudgetMonitor::check($where, self::TODAY, false);
        $this->assertSame(3, $result['checked']);
        // Dépassé : seuil + dépassement ; en risque : projection.
        $this->assertSame(3, $result['alerts']);
        $history = BudgetAlert::history($exceeded);
        $this->assertCount(2, $history);
        $this->assertSame(['exceeded', 'warning'], array_column($history, 'level'));
        $this->assertSame('2026-03', $history[0]['period_key']);
        $this->assertSame(150.0, $history[0]['consumed']);
        $this->assertSame(150, $history[0]['ratio']);
        $this->assertSame([], BudgetAlert::history($fine));
        $this->assertSame([], BudgetAlert::history($inactive));

        // Deuxième passage le même mois : rien de nouveau ; statut et date gardés sur le budget.
        $result = BudgetMonitor::check($where, '2026-03-15', false);
        $this->assertSame(0, $result['alerts']);
        $budget = new CostBudget();
        $this->assertTrue($budget->getFromDB($exceeded));
        $this->assertSame(BudgetMath::STATUS_EXCEEDED, $budget->fields['last_status']);
        $this->assertNotEmpty($budget->fields['last_check']);

        // Autre période : le mois suivant, sans coût, ne déclenche rien ; un budget annuel dépassé
        // est noté dans sa propre période (2026).
        $this->assertSame(0, BudgetMonitor::check($where, '2026-04-10', false)['alerts']);
        $yearly = $this->budget(['amount' => 100, 'period' => 'year']);
        $this->assertSame(2, BudgetMonitor::check(['id' => [$yearly]], self::TODAY, false)['alerts']);
        $this->assertSame('2026', BudgetAlert::history($yearly)[0]['period_key']);

        // Tâche automatique enregistrée et exécutable.
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(CostBudget::class, BudgetMonitor::CRON_NAME));
        $this->assertSame(1, CostBudget::cronBudgetalerts($task));

        // Historique supprimé avec le budget.
        (new CostBudget())->delete(['id' => $exceeded], true);
        $this->assertSame([], BudgetAlert::history($exceeded));
    }

    public function testNotificationIsSeededAndFilled(): void
    {
        $this->assertSame(
            count(BudgetMonitor::EVENTS),
            countElementsInTable(Notification::getTable(), ['itemtype' => CostBudget::class])
        );
        $this->assertGreaterThan(
            0,
            countElementsInTable(NotificationTemplate::getTable(), ['itemtype' => CostBudget::class])
        );
        $this->assertContains(CostBudget::class, $GLOBALS['CFG_GLPI']['notificationtemplates_types']);

        $id = $this->budget(['amount' => 100, 'users_id' => Session::getLoginUserID()]);
        $budget = new CostBudget();
        $this->assertTrue($budget->getFromDB($id));
        $target = new NotificationTargetCostBudget(0, BudgetMonitor::EVENT_EXCEEDED, $budget);
        $this->assertArrayHasKey(BudgetMonitor::EVENT_EXCEEDED, $target->getEvents());
        $target->addDataForTemplate(BudgetMonitor::EVENT_EXCEEDED, ['evaluation' => $this->evaluate($id)]);
        $this->assertSame($budget->fields['name'], $target->data['##budget.name##']);
        $this->assertSame('150.00', $target->data['##budget.consumed##']);
        $this->assertSame('100.00', $target->data['##budget.amount##']);
        $this->assertSame('150', $target->data['##budget.ratio##']);
        $this->assertSame('465.00', $target->data['##budget.projected##']);
        $this->assertSame('2026-03', $target->data['##budget.period##']);
        $this->assertStringContainsString('front/budget.php?id=' . $id, $target->data['##budget.url##']);
        // Cible « Responsable du budget » proposée dans Configuration > Notifications (l'ajout du
        // destinataire lui-même passe par le moteur de notification du cœur).
        $target->addAdditionalTargets(BudgetMonitor::EVENT_EXCEEDED);
        $this->assertArrayHasKey(
            Notification::USER_TYPE . '_' . NotificationTargetCostBudget::TARGET_OWNER,
            $target->notification_targets
        );
    }

    public function testCoreBudgetLinkAndListing(): void
    {
        $this->coreBudget = (int) (new Budget())->add(['name' => 'Enveloppe cloud test',
            'entities_id' => $this->parent, 'value' => 5000]);
        $this->assertGreaterThan(0, $this->coreBudget);
        $linked = $this->budget(['amount' => 100, 'budgets_id' => $this->coreBudget]);
        $this->budget(['amount' => 1000]);

        $rows = CostBudget::forCoreBudget($this->coreBudget);
        $this->assertSame([$linked], array_column($rows, 'id'));
        $this->assertSame('Enveloppe cloud test', $rows[0]['core_budget']['name']);

        // Liste des entités de la session, les plus graves d'abord ; filtres par statut.
        $ids = array_column(CostBudget::listing('', self::TODAY), 'id');
        $this->assertSame($linked, array_values(array_intersect($ids, $this->budgets))[0]);
        $exceeded = array_column(CostBudget::listing('exceeded', self::TODAY), 'id');
        $this->assertContains($linked, $exceeded);
        $this->assertNotContains($this->budgets[1], $exceeded);
        $summary = BudgetMonitor::summary(self::TODAY);
        $this->assertGreaterThanOrEqual(2, $summary['total']);
        $this->assertGreaterThanOrEqual(1, $summary['exceeded']);
    }

    public function testProposedTicketIsCreatedOnRequestAndLinked(): void
    {
        $exceeded = $this->budget(['amount' => 100, 'users_id' => Session::getLoginUserID()]);
        $fine = $this->budget(['amount' => 1000]);

        // Jamais de ticket créé par la surveillance : seulement sur la demande de l'utilisateur.
        $before = countElementsInTable(Ticket::getTable());
        BudgetMonitor::check(['id' => [$exceeded, $fine]], self::TODAY, false);
        $this->assertSame($before, countElementsInTable(Ticket::getTable()));
        $this->assertCount(0, BudgetTicket::forBudget($exceeded));

        // Budget dans les clous : rien à proposer.
        $budget = new CostBudget();
        $this->assertTrue($budget->getFromDB($fine));
        $refused = BudgetTicket::propose($budget, 0, self::TODAY);
        $this->assertSame(0, $refused['id']);
        $this->assertNotSame('', $refused['error']);

        // Budget dépassé : ticket prérempli dans l'entité du budget, relié au budget.
        $this->assertTrue($budget->getFromDB($exceeded));
        $result = BudgetTicket::propose($budget, 0, self::TODAY);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertTrue($result['created']);
        $this->tickets[] = $result['id'];
        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($result['id']));
        $this->assertSame($this->parent, (int) $ticket->fields['entities_id']);
        $this->assertStringContainsString((string) $budget->fields['name'], (string) $ticket->fields['name']);
        $content = html_entity_decode((string) $ticket->fields['content']);
        $this->assertStringContainsString('150.00 EUR', $content);
        $this->assertStringContainsString('2026-03', $content);
        $this->assertStringContainsString('front/budget.php?id=' . $exceeded, $content);
        $linked = BudgetTicket::forBudget($exceeded);
        $this->assertCount(1, $linked);
        $this->assertSame($result['id'], $linked[0]['tickets_id']);
        $this->assertSame(BudgetMath::LEVEL_EXCEEDED, $linked[0]['level']);
        $this->assertSame('2026-03', $linked[0]['period_key']);
        $this->assertTrue($linked[0]['is_open']);
        $this->assertSame(1, BudgetTicket::openCount($exceeded));
        $this->assertSame([$exceeded], array_column(BudgetTicket::forTicket($result['id']), 'id'));
        // Onglet FinOps du ticket relié.
        $this->assertNotSame('', (new BudgetTicket())->getTabNameForItem($ticket));

        // Deuxième demande pour la même période : le ticket ouvert est réutilisé.
        $again = BudgetTicket::propose($budget, 0, self::TODAY);
        $this->assertSame($result['id'], $again['id']);
        $this->assertFalse($again['created']);
        $this->assertCount(1, BudgetTicket::forBudget($exceeded));

        // Depuis une alerte de l'historique, une fois le premier ticket résolu : nouveau ticket
        // relié à cette alerte ; une alerte d'un autre budget est refusée.
        $this->assertTrue($ticket->update(['id' => $result['id'], 'status' => Ticket::SOLVED]));
        $alert = BudgetAlert::history($exceeded)[0];
        $fromAlert = BudgetTicket::propose($budget, $alert['id'], self::TODAY);
        $this->assertTrue($fromAlert['created']);
        $this->tickets[] = $fromAlert['id'];
        $this->assertSame($alert['id'], BudgetTicket::forBudget($exceeded)[0]['alerts_id']);
        $other = new CostBudget();
        $this->assertTrue($other->getFromDB($fine));
        $this->assertSame(0, BudgetTicket::propose($other, $alert['id'], self::TODAY)['id']);

        // Suppression du budget : les liens partent, les tickets restent dans GLPI.
        (new CostBudget())->delete(['id' => $exceeded], true);
        $this->assertSame(
            0,
            countElementsInTable(BudgetTables::TICKETS, ['plugin_finops_costbudgets_id' => $exceeded])
        );
        $this->assertTrue($ticket->getFromDB($fromAlert['id']));
    }

    public function testLinkedItemsFollowTheirReadRight(): void
    {
        $this->coreBudget = (int) (new Budget())->add(['name' => 'Enveloppe liée test',
            'entities_id' => $this->parent, 'value' => 5000]);
        $id = $this->budget(['amount' => 100, 'budgets_id' => $this->coreBudget,
            'users_id' => Session::getLoginUserID()]);
        $budget = new CostBudget();
        $this->assertTrue($budget->getFromDB($id));
        $this->tickets[] = $ticket = BudgetTicket::propose($budget, 0, self::TODAY)['id'];
        $this->assertGreaterThan(0, $ticket);

        $shown = CostBudget::present($budget->fields, self::TODAY);
        $this->assertSame('Enveloppe liée test', $shown['core_budget']['name']);
        $this->assertNotSame('', $shown['core_budget']['url']);
        $this->assertNotSame('', $shown['owner']['url']);
        $this->assertSame(Ticket::getFormURLWithID($ticket), BudgetTicket::forBudget($id)[0]['url']);

        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile'] = ['budget' => 0, 'user' => 0, 'ticket' => 0] + $profile;
        try {
            $hidden = CostBudget::present($budget->fields, self::TODAY);
            $linked = BudgetTicket::forBudget($id);
        } finally {
            $_SESSION['glpiactiveprofile'] = $profile;
        }
        $this->assertSame(['name' => '#' . $this->coreBudget, 'url' => ''], $hidden['core_budget']);
        $this->assertSame('', $hidden['owner']['url']);
        $this->assertSame(['#' . $ticket, ''], [$linked[0]['name'], $linked[0]['url']]);
    }
}
