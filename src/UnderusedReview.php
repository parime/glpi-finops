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

use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Install\UnderusedTables;
use Session;
use User;

/**
 * Constat de sous-utilisation marqué « justifié » (issue #8) : une personne explique pourquoi la
 * ressource reste telle quelle (machine de secours, archive légale...) et fixe une date de revue. Le
 * constat quitte la liste à traiter jusqu'à cette date, puis y revient « à revoir ». Droit UPDATE du
 * plugin sur l'entité de la ressource.
 */
class UnderusedReview extends RecordBase
{
    public const RIGHTNAME = Menu::RIGHTNAME;

    /** Date de revue au plus tard, en jours. */
    public const MAX_REVIEW_DAYS = 1095;
    public const DEFAULT_REVIEW_DAYS = 90;
    public const MAX_COMMENT = 2000;

    public static function getTypeName($nb = 0)
    {
        return _n('Justified finding', 'Justified findings', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-shield-check';
    }

    /**
     * @param bool $full
     *
     * @return string
     */
    public static function getFormURL($full = true)
    {
        return Menu::url(Menu::TAB_OPTIMIZATION, [], (bool) $full);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Date de revue proposée par défaut.
     */
    public static function defaultReviewDate(?string $today = null): string
    {
        return (new \DateTimeImmutable($today ?? date('Y-m-d')))
            ->modify('+' . self::DEFAULT_REVIEW_DAYS . ' days')->format('Y-m-d');
    }

    /**
     * Marque le constat d'une ressource comme justifié (ou met à jour le marquage). Refusé sans droit
     * de modifier la ressource, sans commentaire, pour un constat inconnu ou une date de revue hors de
     * l'intervalle (demain à trois ans).
     *
     * @return string message d'erreur, '' si enregistré
     */
    public static function justify(
        int $resourceId,
        string $detection,
        string $comment,
        string $reviewDate,
        ?string $today = null
    ): string {
        $today ??= date('Y-m-d');
        $resource = new Resource();
        if (!$resource->can($resourceId, UPDATE)) {
            return __('You are not allowed to change this resource.', 'finops');
        }
        if (!in_array($detection, UnderusedMath::DETECTIONS, true)) {
            return __('Unknown finding.', 'finops');
        }
        $comment = trim(mb_substr($comment, 0, self::MAX_COMMENT));
        if ($comment === '') {
            return __('Explain why the resource is kept as it is.', 'finops');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $reviewDate);
        $max = (new \DateTimeImmutable($today))->modify('+' . self::MAX_REVIEW_DAYS . ' days')->format('Y-m-d');
        if ($date === false || $date->format('Y-m-d') !== $reviewDate || $reviewDate <= $today || $reviewDate > $max) {
            return __('Choose a review date between tomorrow and three years from now.', 'finops');
        }

        $values = [
            'comment'     => $comment,
            'review_date' => $reviewDate,
            'users_id'    => (int) Session::getLoginUserID(),
        ];
        $review = new self();
        if ($review->getFromDBByCrit(['plugin_finops_resources_id' => $resourceId, 'detection' => $detection])) {
            $saved = $review->update(['id' => $review->getID()] + $values);
        } else {
            $saved = $review->add($values + [
                'plugin_finops_resources_id' => $resourceId,
                'detection'                  => $detection,
                'entities_id'                => (int) $resource->fields['entities_id'],
            ]) !== false;
        }

        return $saved ? '' : __('The justification could not be saved.', 'finops');
    }

    /**
     * Retire le marquage : le constat revient dans la liste à traiter.
     */
    public static function reopen(int $resourceId, string $detection): bool
    {
        $resource = new Resource();
        if (!$resource->can($resourceId, UPDATE)) {
            return false;
        }
        $review = new self();
        if (!$review->getFromDBByCrit(['plugin_finops_resources_id' => $resourceId, 'detection' => $detection])) {
            return false;
        }

        return $review->delete(['id' => $review->getID()], true);
    }

    public function prepareInputForAdd($input)
    {
        $input['date_creation'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $input['date_mod'] = $input['date_creation'];

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        $input['date_mod'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        return $input;
    }

    /**
     * Marquages des ressources, par ressource et constat.
     *
     * @param list<int> $resourceIds
     * @return array<string, array{comment: string, review_date: string, user: string, date: string}>
     */
    public static function forResources(array $resourceIds): array
    {
        global $DB;

        if ($resourceIds === []) {
            return [];
        }
        $reviews = [];
        $users = [];
        $iterator = $DB->request([
            'FROM'  => UnderusedTables::REVIEWS,
            'WHERE' => ['plugin_finops_resources_id' => $resourceIds],
        ]);
        foreach ($iterator as $row) {
            $userId = (int) $row['users_id'];
            if (!isset($users[$userId])) {
                $user = new User();
                $users[$userId] = $userId > 0 && $user->getFromDB($userId) ? $user->getFriendlyName() : '';
            }
            $reviews[$row['plugin_finops_resources_id'] . "\x1F" . $row['detection']] = [
                'comment'     => (string) $row['comment'],
                'review_date' => (string) $row['review_date'],
                'user'        => $users[$userId],
                'date'        => (string) ($row['date_mod'] ?? $row['date_creation']),
            ];
        }

        return $reviews;
    }
}
