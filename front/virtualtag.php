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
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Finops\Allocation;
use GlpiPlugin\Finops\AllocationMath;
use GlpiPlugin\Finops\Menu;
use GlpiPlugin\Finops\PageTitle;
use GlpiPlugin\Finops\VirtualTag;
use GlpiPlugin\Finops\VirtualTagMath;
use GlpiPlugin\Finops\VirtualTagPreview;

// Étiquettes virtuelles (issue #168), Gestion > FinOps > Répartition > Étiquettes virtuelles. Lecture :
// droit READ du plugin ; créer, modifier et aperçu d'une saisie : droit UPDATE dans l'entité de
// l'étiquette ; supprimer : droit PURGE. CSRF contrôlé par GLPI sur chaque POST.
Session::checkRight(Menu::RIGHTNAME, READ);

$pageUrl = Menu::url(Menu::TAB_VIRTUAL_TAGS);
$tag = new VirtualTag();
// Étiquette existante et droit vérifié : pour GLPI, l'identifiant 0 est un nouvel objet, que check() accepterait.
$load = static function (int $id, int $right) use ($tag): void {
    if ($id <= 0) {
        throw new NotFoundHttpException();
    }
    $tag->check($id, $right);
};

$form = null;
$effect = null;
$saving = isset($_POST['save']);
if (isset($_POST['purge'])) {
    $load((int) ($_POST['id'] ?? 0), PURGE);
    $tag->delete(['id' => $tag->getID()], true);
    Session::addMessageAfterRedirect(htmlescape(__('Virtual tag deleted.', 'finops')), false, INFO);
    Html::redirect($pageUrl);
} elseif ($saving || isset($_POST['preview'])) {
    $input = array_diff_key($_POST, ['save' => true, 'preview' => true, 'id' => true]);
    if (isset($_POST['id'])) {
        $load((int) $_POST['id'], UPDATE);
        $input['id'] = (int) $_POST['id'];
    } else {
        $input['entities_id'] = (int) ($input['entities_id'] ?? -1);
        $tag->check(-1, CREATE, $input);
    }
    $id = (int) ($input['id'] ?? 0);
    if ($saving) {
        $saved = $id > 0 ? $tag->update($input) : $tag->add($input);
        if ($saved !== false) {
            Session::addMessageAfterRedirect(htmlescape(__('Virtual tag saved.', 'finops')), false, INFO);
            // La fiche rouvre sur les mois choisis pour l'aperçu.
            Html::redirect($pageUrl . '?' . http_build_query(
                ['id' => $id > 0 ? $id : (int) $saved] + array_filter(
                    array_intersect_key($_POST, ['from' => true, 'to' => true]),
                    is_string(...)
                )
            ));
        }
        if ($id > 0) {
            $tag->getFromDB($id);
        }
    }
    // Aperçu, ou saisie refusée : le formulaire garde ce qui a été tapé, rien n'est enregistré.
    $clean = $saving ? false : $tag->validate($input);
    if ($clean !== false) {
        $form = VirtualTag::present($clean);
        $period = Allocation::period($_POST);
        $effect = VirtualTagPreview::build($clean, $period['from'], $period['to']);
    } else {
        $text = static fn (string $key): string => is_scalar($input[$key] ?? null) ? (string) $input[$key] : '';
        $form = [
            'id'            => $id,
            'entities_id'   => (int) $text('entities_id'),
            'is_recursive'  => $text('is_recursive') === '1',
            'is_active'     => $text('is_active') === '1',
            'name'          => $text('name'),
            'fallback'      => $text('fallback'),
            'default_value' => $text('default_value'),
            'comment'       => $text('comment'),
            'rows'          => VirtualTagMath::rows($input['rows'] ?? []),
        ];
    }
}

$period ??= Allocation::period($_POST + $_GET);
$editable = $form !== null;
if ($form === null && isset($_GET['id'])) {
    $load((int) $_GET['id'], READ);
    $form = VirtualTag::present($tag->fields);
    $effect = VirtualTagPreview::build($tag->fields, $period['from'], $period['to']);
    $editable = $tag->can((int) $_GET['id'], UPDATE);
} elseif ($form === null && !empty($_GET['new']) && VirtualTag::canCreate()) {
    $form = [
        'id' => 0, 'entities_id' => (int) Session::getActiveEntity(), 'is_recursive' => false, 'is_active' => true,
        'name' => '', 'fallback' => VirtualTagMath::FALLBACK_NONE, 'default_value' => '', 'comment' => '',
        'rows' => [],
    ];
    $editable = true;
}

Html::header(PageTitle::of('virtualtag'), '', 'management', Menu::class, Menu::TAB_VIRTUAL_TAGS);
TemplateRenderer::getInstance()->display('@finops/virtualtags.html.twig', [
    'tabs'           => Menu::tabs(Menu::TAB_ALLOCATION),
    'page_url'       => $pageUrl,
    'allocation_url' => Menu::url(Menu::TAB_ALLOCATION),
    'dimension'      => AllocationMath::DIMENSION_TAG,
    'rows'           => VirtualTag::listing(),
    'form'           => $form,
    'effect'         => $effect,
    'editable'       => $editable,
    'can_create'     => VirtualTag::canCreate(),
    'can_purge'      => $form !== null && $form['id'] > 0 && $tag->can($form['id'], PURGE),
    'period'         => $period,
    'fields_list'    => VirtualTag::fieldLabels(),
    'operators'      => VirtualTag::operatorLabels(),
    'modes'          => VirtualTag::modeLabels(),
    'fallbacks'      => VirtualTag::fallbackLabels(),
    'choices'        => $editable ? VirtualTag::choices() : [],
    'max_rules'      => VirtualTagMath::MAX_RULES,
    'cost_center'    => Allocation::costCenterTag(),
]);
Html::footer();
