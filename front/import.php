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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\AiAccount;
use GlpiPlugin\Finops\AwsAccount;
use GlpiPlugin\Finops\AzureSubscription;
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\ClosedMonth;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\ConfigPage;
use GlpiPlugin\Finops\CostImport;
use GlpiPlugin\Finops\ExchangeRate;
use GlpiPlugin\Finops\GcpAccount;
use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\PendingUpload;
use GlpiPlugin\Finops\Import\UploadedCsv;
use GlpiPlugin\Finops\ImportSource;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\OpenCostCluster;
use GlpiPlugin\Finops\OutscaleAccount;
use GlpiPlugin\Finops\OvhAccount;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\SangforAccount;
use GlpiPlugin\Finops\ScalewayAccount;
use GlpiPlugin\Finops\VirtPlatform;

// Import d'un fichier de coûts (Gestion > FinOps > Import) : dépôt, aperçu, confirmation, journal.
// Droit d'import du plugin (CREATE) ; supprimer un import exige PURGE. CSRF contrôlé par GLPI
// sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, CREATE);

$pageUrl = Menu::url(Menu::TAB_IMPORT);
$parser = new CsvCostParser(Config::defaultCurrency(), Config::maxUploadBytes());
$preview = null;

if (isset($_POST['upload'])) {
    $file = $_FILES['cost_file'] ?? null;
    $entity = (int) ($_POST['entities_id'] ?? -1);
    $error = '';
    if (!Session::haveAccessToEntity($entity)) {
        $error = __('Choose an entity you have access to.', 'finops');
    } else {
        $error = UploadedCsv::error($file);
        if ($error === '') {
            $parsed = $parser->parseFile((string) $file['tmp_name']);
            if ($parsed['fatal'] !== null) {
                $error = CostImporter::errorLabel($parsed['fatal'], $parsed['missing']);
            } elseif ($parsed['rows'] === []) {
                $error = __('No valid cost line in the file.', 'finops');
            } else {
                $pending = PendingUpload::store((string) $file['tmp_name'], basename((string) $file['name']), $entity);
                if ($pending === null) {
                    $error = __('The file cannot be read.', 'finops');
                } else {
                    $importer = new CostImporter();
                    $parsed = $importer->prepare($parsed, $entity);
                    $preview = $importer->preview($parsed, $entity) + $pending + [
                        'errors'      => array_map(
                            static fn (array $e): array => [
                                'line'    => $e['line'],
                                'message' => CostImporter::errorLabel($e['code']),
                            ],
                            $parsed['errors']
                        ),
                        'entity_name' => Dropdown::getDropdownName('glpi_entities', $entity),
                        // Export FOCUS reconnu à ses colonnes (issue #105).
                        'focus'       => $parsed['format'] === CsvCostParser::FORMAT_FOCUS,
                        // Export AWS Cost and Usage Report reconnu à ses colonnes (issue #3).
                        'aws_cur'     => $parsed['format'] === CsvCostParser::FORMAT_AWS_CUR,
                        // Export Azure Cost Management, réel ou amorti si le fichier le dit (issue #4).
                        'azure'         => $parsed['format'] === CsvCostParser::FORMAT_AZURE,
                        'azure_variant' => $parsed['variant'],
                        // Export de facturation Google Cloud, standard ou détaillé (issue #5).
                        'gcp'             => $parsed['format'] === CsvCostParser::FORMAT_GCP ? $parsed['variant'] : '',
                        'skipped_message' => $parsed['skipped'] > 0
                            ? GcpAccount::skippedMessage($parsed['skipped'])
                            : '',
                    ];
                }
            }
        }
    }
    if ($error !== '') {
        Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
        Html::redirect($pageUrl);
    }
} elseif (isset($_POST['confirm'])) {
    $pending = PendingUpload::get((string) ($_POST['token'] ?? ''));
    if ($pending === null || !Session::haveAccessToEntity($pending['entity'])) {
        $message = __('The preview has expired: upload the file again.', 'finops');
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl);
    }
    $parsed = $parser->parseFile($pending['path']);
    PendingUpload::clear();
    if ($parsed['fatal'] !== null) {
        $message = CostImporter::errorLabel($parsed['fatal'], $parsed['missing']);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl);
    }
    $result = (new CostImporter())->importFile($parsed, $pending['entity'], $pending['filename']);
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Import done: %1$d new lines, %2$d already known, %3$d rejected.', 'finops'),
        $result['created'],
        $result['known'],
        $result['rejected']
    )), false, INFO);
    if ($result['corrected'] > 0) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            _n('%d amount corrected.', '%d amounts corrected.', $result['corrected'], 'finops'),
            $result['corrected']
        )), false, INFO);
    }
    if ($result['skipped'] > 0) {
        Session::addMessageAfterRedirect(
            htmlescape(GcpAccount::skippedMessage($result['skipped'])),
            false,
            WARNING
        );
    }
    if ($result['frozen'] > 0) {
        // Mois clos (issue #22) : lignes non importées.
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            _n(
                '%d line belongs to a closed month and was not imported.',
                '%d lines belong to a closed month and were not imported.',
                $result['frozen'],
                'finops'
            ),
            $result['frozen']
        )), false, WARNING);
    }
    Html::redirect(Menu::url(Menu::TAB_OVERVIEW));
} elseif (isset($_POST['cancel'])) {
    PendingUpload::clear();
    Html::redirect($pageUrl);
} elseif (isset($_POST['purge'])) {
    $import = new CostImport();
    $id = (int) ($_POST['id'] ?? 0);
    // Coûts d'un mois clos (issue #22) : suppression refusée tant que le mois n'est pas rouvert.
    if (
        CostImport::canPurge() && $import->getFromDB($id)
        && Session::haveAccessToEntity((int) $import->fields['entities_id'])
        && ClosedMonth::importIsFrozen($id, (int) $import->fields['entities_id'])
    ) {
        $message = __(
            'This import contains costs of a closed month: reopen the month before deleting it.',
            'finops'
        );
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        Html::redirect($pageUrl);
    }
    // Droit PURGE et entité de l'import vérifiés par can() (qui refuse aussi un mois clos).
    $import->check($id, PURGE);
    $import->delete(['id' => $id], true);
    Session::addMessageAfterRedirect(htmlescape(__('Import deleted with its cost lines.', 'finops')), false, INFO);
    Html::redirect($pageUrl);
}

Html::header(PageTitle::of('import'), '', 'management', Menu::class, Menu::TAB_IMPORT);
TemplateRenderer::getInstance()->display('@finops/import.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_IMPORT),
    'page_url'   => $pageUrl,
    'preview'    => $preview,
    'entity'     => (int) Session::getActiveEntity(),
    'max_mb'     => (int) (Config::maxUploadBytes() / 1048576),
    'currency'   => Config::defaultCurrency(),
    'columns'    => CsvCostParser::COLUMNS,
    'required'   => CsvCostParser::REQUIRED,
    'imports'    => CostImport::recent(),
    'can_purge'  => CostImport::canPurge(),
    // Taux de change mensuels (issue #25), si une devise de référence est choisie.
    'reference'     => ExchangeRate::reference(),
    'rates'         => ExchangeRate::reference() === '' ? [] : ExchangeRate::listing(),
    'rates_missing' => ExchangeRate::missing(date('Y-m-d')),
    'rates_url'     => Menu::url('exchangerate'),
    'rates_limit'   => ExchangeRate::MAX_ROWS,
    'rates_month'   => (new DateTimeImmutable('first day of last month'))->format('Y-m'),
    'can_rate'        => ExchangeRate::canManage(),
    'can_delete_rate' => ExchangeRate::canManage(PURGE),
    // Fichiers lus automatiquement d'un dossier ou d'un stockage objet (issue #24).
    'file_sources'  => ImportSource::listing(true),
    'file_action'   => Menu::url('importsource'),
    'file_config'   => ImportSource::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    'file_task_on'  => ImportSource::taskIsOn(),
    // Émissions données par les fournisseurs (issue #21), si l'empreinte carbone est activée.
    'carbon_import_url' => FactorSets::isEnabled() ? Menu::url(Menu::TAB_CARBON_IMPORT) : '',
    // Lecture des fournisseurs d'IA générative (issue #171).
    'ai_accounts'   => AiAccount::listing(),
    'ai_url'        => Menu::url('aiprovider'),
    'ai_config'     => AiAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des comptes AWS par Cost Explorer (issue #3).
    'aws_accounts'  => AwsAccount::listing(),
    'aws_url'       => Menu::url('aws'),
    'aws_config'    => AwsAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des abonnements Azure par l'API Cost Details (issue #4).
    'azure_subscriptions' => AzureSubscription::listing(),
    'azure_url'           => Menu::url('azure'),
    'azure_config'        => AzureSubscription::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture de l'export de facturation Google Cloud dans BigQuery (issue #5).
    'gcp_accounts'  => GcpAccount::listing(),
    'gcp_url'       => Menu::url('gcp'),
    'gcp_config'    => GcpAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    'gcp_queries'   => GcpAccount::exampleQueries(),
    // Lecture des comptes OVHcloud (issue #26).
    'ovh_accounts'  => OvhAccount::listing(),
    'ovh_url'       => Menu::url('ovh'),
    'ovh_config'    => OvhAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des plateformes Sangfor SCP (issue #11).
    'sangfor_accounts' => SangforAccount::listing(),
    'sangfor_url'      => Menu::url('sangfor'),
    'sangfor_config'   => SangforAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des plateformes de virtualisation sur site (issue #10).
    'virt_platforms'   => VirtPlatform::listing(),
    'virt_url'         => Menu::url('virtualization'),
    'virt_config'      => VirtPlatform::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des organisations Scaleway par l'API Billing (issue #27).
    'scaleway_accounts' => ScalewayAccount::listing(),
    'scaleway_url'      => Menu::url('scaleway'),
    'scaleway_config'   => ScalewayAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des comptes OUTSCALE (issue #28).
    'outscale_accounts' => OutscaleAccount::listing(),
    'outscale_url'      => Menu::url('outscale'),
    'outscale_config'   => OutscaleAccount::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
    // Lecture des clusters Kubernetes par OpenCost (issue #131).
    'opencost_clusters' => OpenCostCluster::listing(),
    'opencost_url'      => Menu::url('opencost'),
    'opencost_config'   => OpenCostCluster::canCreate() ? ConfigPage::url(ConfigPage::TAB_SOURCES) : '',
]);
Html::footer();
