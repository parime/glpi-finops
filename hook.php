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

use GlpiPlugin\Finops\Install\Backup;
use GlpiPlugin\Finops\Install\BackupException;
use GlpiPlugin\Finops\Install\CronTasks;
use GlpiPlugin\Finops\Install\Installer;

/*
 * Sauvegarde des données avant toute migration et avant la désinstallation (composant commun
 * « Sauvegarde » du modèle de plugin, src/Install/Backup.php, #127) : si elle échoue, rien n'est
 * modifié.
 */

function plugin_finops_install(): bool
{
    // Copie des données avant migration (mise à jour seulement : rien à copier à la première
    // installation). Une copie déjà prise pour cette version, avant une migration en échec, est gardée.
    // Son en-tête porte la version des données (enregistrée ci-dessous à la fin de l'installation)
    // et la version cible.
    $backup = Backup::forPlugin();
    try {
        $backup->beforeMigration();
    } catch (BackupException $e) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('The backup before the update failed, so the update was not run: %s', 'finops'),
            $e->getMessage(),
        )), false, ERROR);

        return false;
    }

    // Tables, droit et tâches automatiques (src/Install/CronTasks.php) dans Installer::install().
    if (!(new Installer())->install(new Migration(PLUGIN_FINOPS_VERSION))) {
        return false;
    }

    // Données désormais dans la version du code : la prochaine copie d'avant migration la portera.
    $backup->recordDataVersion();

    return true;
}

function plugin_finops_uninstall(): bool
{
    // Export complet avant suppression, restaurable par plugins:finops:backup:restore. Le cœur
    // ignore la valeur renvoyée par cette fonction : en cas d'échec, l'exception interrompt la
    // désinstallation avant toute suppression (le plugin reste installé).
    $backup = Backup::forPlugin();
    try {
        $name = $backup->create(Backup::REASON_UNINSTALL);
    } catch (BackupException $e) {
        $message = sprintf(
            __('The data backup failed, so nothing was deleted: %s', 'finops'),
            $e->getMessage(),
        );
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
        // Le cœur a déjà retiré les tâches automatiques du plugin avant de l'appeler : elles sont
        // réenregistrées (réglages par défaut), le plugin restant installé.
        CronTasks::restoreAfterRefusedUninstall();

        throw new BackupException($message, 0, $e);
    }
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Plugin data saved in %s before uninstallation.', 'finops'),
        $backup->directory . '/' . $name,
    )), false, INFO);

    $backup->forgetDataVersion();

    return (new Installer())->uninstall(new Migration(PLUGIN_FINOPS_VERSION));
}
