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
use GlpiPlugin\Finops\Carbon\FactorSets;
use GlpiPlugin\Finops\Carbon\ProviderFile;
use GlpiPlugin\Finops\CarbonImport;
use GlpiPlugin\Finops\Config;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\PendingUpload;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;

// Import des émissions données par un fournisseur (issue #21), Gestion > FinOps > Import : dépôt, aperçu,
// confirmation, journal. Droit d'import du plugin (CREATE) ; supprimer un import exige PURGE. CSRF contrôlé par
// GLPI sur chaque POST (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site sous GLPI 12).
Session::checkRight(Menu::RIGHTNAME, CREATE);

$pageUrl = Menu::url(Menu::TAB_CARBON_IMPORT);
$back = static function (string $message, int $type = ERROR) use ($pageUrl): never {
    Session::addMessageAfterRedirect(htmlescape($message), false, $type);
    Html::redirect($pageUrl);
};
if (!FactorSets::isEnabled()) {
    Html::redirect(Menu::url(Menu::TAB_CARBON));
}
$reader = new CsvCostParser('EUR', Config::maxUploadBytes());
$month = is_string($_POST['month'] ?? null) ? trim($_POST['month']) : '';
$scopes = !empty($_POST['scopes']);
$read = static function (string $path) use ($reader, $month, $scopes): array {
    [$content, $error] = $reader->readFile($path);

    return $error === null
        ? ProviderFile::parse($content, $month, $scopes)
        : ['fatal' => $error, 'missing' => [], 'rows' => [], 'errors' => [], 'rejected' => 0, 'format' => ''];
};
$preview = null;

if (isset($_POST['upload'])) {
    $file = $_FILES['carbon_file'] ?? null;
    $entity = (int) ($_POST['entities_id'] ?? -1);
    if (!Session::haveAccessToEntity($entity)) {
        $back(__('Choose an entity you have access to.', 'finops'));
    }
    $error = CarbonImport::uploadError($file);
    if ($error !== '') {
        $back($error);
    }
    $parsed = $read((string) $file['tmp_name']);
    if ($parsed['fatal'] !== null) {
        $back(CarbonImport::errorLabel($parsed['fatal'], $parsed['missing']));
    }
    $pending = $parsed['rows'] === []
        ? null
        : PendingUpload::store((string) $file['tmp_name'], basename((string) $file['name']), $entity);
    if ($pending === null) {
        $reason = $parsed['errors'] === [] ? '' : ' ' . CarbonImport::errorLabel($parsed['errors'][0]['code']);
        $back(__('No valid carbon line in the file.', 'finops') . $reason);
    }
    $months = array_values(array_unique(array_column($parsed['rows'], 'usage_month')));
    sort($months);
    $preview = CarbonImport::plan($parsed['rows'], $entity) + $pending + [
        'format'      => CarbonImport::formats()[$parsed['format']],
        'months'      => $months,
        'month'       => $month,
        'scopes'      => $scopes,
        'rejected'    => $parsed['rejected'],
        'errors'      => array_map(static fn (array $e): array => [
            'line' => $e['line'], 'message' => CarbonImport::errorLabel($e['code']),
        ], $parsed['errors']),
        'entity_name' => Dropdown::getDropdownName('glpi_entities', $entity),
    ];
} elseif (isset($_POST['confirm'])) {
    $pending = PendingUpload::get(is_string($_POST['token'] ?? null) ? $_POST['token'] : '');
    if ($pending === null || !Session::haveAccessToEntity($pending['entity'])) {
        $back(__('The preview has expired: upload the file again.', 'finops'));
    }
    $parsed = $read($pending['path']);
    PendingUpload::clear();
    if ($parsed['fatal'] !== null) {
        $back(CarbonImport::errorLabel($parsed['fatal'], $parsed['missing']));
    }
    $result = CarbonImport::import($parsed, $pending['entity'], $pending['filename']);
    $back(sprintf(
        __('Import done: %1$d new lines, %2$d corrected, %3$d already known, %4$d not imported.', 'finops'),
        $result['created'],
        $result['updated'] + $result['removed'],
        $result['known'],
        $result['rejected'] + $result['frozen'] + $result['older']
    ), INFO);
} elseif (isset($_POST['cancel'])) {
    PendingUpload::clear();
    Html::redirect($pageUrl);
} elseif (isset($_POST['purge'])) {
    $import = new CarbonImport();
    $id = (int) ($_POST['id'] ?? 0);
    // Droit PURGE et entité de l'import vérifiés par can(), qui refuse aussi un mois clos.
    $import->check($id, PURGE);
    $import->delete(['id' => $id], true);
    $back(__('Import deleted with its carbon figures.', 'finops'), INFO);
}

Html::header(PageTitle::of('carbonimport'), '', 'management', Menu::class, Menu::TAB_IMPORT);
TemplateRenderer::getInstance()->display('@finops/carbonimport.html.twig', [
    'tabs'       => Menu::tabs(Menu::TAB_IMPORT),
    'page_url'   => $pageUrl,
    'carbon_url' => Menu::url(Menu::TAB_CARBON),
    'preview'    => $preview,
    'entity'     => (int) Session::getActiveEntity(),
    'max_mb'     => (int) (Config::maxUploadBytes() / 1048576),
    'imports'    => CarbonImport::recent(),
    'can_purge'  => CarbonImport::canPurge(),
]);
Html::footer();
