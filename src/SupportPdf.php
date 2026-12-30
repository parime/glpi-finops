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

use Glpi\Application\View\TemplateRenderer;
use GLPIPDF;

/**
 * Relevé du temps passé en PDF, à remettre au client (issue #156) : une partie par entité, avec les
 * soldes de ses forfaits à la fin du mois, ses tâches et ses frais forfaitaires. Mêmes données que l'écran
 * (SupportStatement::build(), SupportCredits::rows()) : un mois clos relit sa copie. Bibliothèque PDF
 * de GLPI, police choisie par l'utilisateur dans ses préférences. Montants seulement s'ils sont
 * demandés ; ni nom de technicien, ni centre de coût, ni contenu des tâches.
 */
final class SupportPdf
{
    /** Tâches au plus dans un PDF ; au-delà, l'export CSV les contient toutes. */
    public const MAX_LINES = 2000;

    /** Tâches par tableau : TCPDF 7 (GLPI 12) garde en mémoire tout le tableau qu'il met en page. */
    private const LINES_PER_TABLE = 50;

    /**
     * Raison qui empêche de produire le PDF, vide s'il peut l'être : remis à un client, il est complet.
     *
     * @param array<string, mixed> $statement Résultat de SupportStatement::build().
     */
    public static function refusal(array $statement): string
    {
        if ($statement['level'] !== SupportAccess::FULL) {
            return __(
                'The PDF statement needs the right to see all tickets and private tasks: no task may be missing.',
                'finops'
            );
        }

        return count($statement['lines']) > self::MAX_LINES
            ? sprintf(
                __('Too many tasks for a PDF (%d at most): choose one entity, or use the CSV export.', 'finops'),
                self::MAX_LINES
            )
            : '';
    }

    /**
     * Parties du document, une par client.
     *
     * @param array<string, mixed> $statement Résultat de SupportStatement::build().
     * @return list<array<string, mixed>>
     */
    public static function sections(array $statement, string $month): array
    {
        $credits = SupportCredits::rows($statement['open'], $statement['closed'], $month);
        $clients = array_column($statement['clients'], null, 'id');
        // Un client sans tâche ce mois reçoit quand même le solde de ses forfaits.
        $names = SupportNames::tree('glpi_entities', array_values(array_diff(
            array_keys($credits),
            array_keys($clients)
        )));
        foreach ($names as $id => $name) {
            $clients[$id] = ['id' => $id, 'entity' => $name, 'closed' => null, 'hours' => [], 'amounts' => []];
        }
        $fees = [];
        foreach ($statement['fees'] as $fee) {
            $fees[$fee['entities_id']][] = ['label' => SupportFees::label($fee)] + $fee;
        }
        $lines = [];
        foreach ($statement['lines'] as $line) {
            $lines[$line['entities_id']][] = $line;
        }
        $sections = [];
        foreach ($clients as $id => $client) {
            $sections[] = [
                'entity'  => $client['entity'],
                'closed'  => $client['closed'],
                'hours'   => $client['hours'],
                'amounts' => $client['amounts'],
                'credits' => $credits[$id] ?? [],
                'lines'   => $lines[$id] ?? [],
                'fees'    => $fees[$id] ?? [],
            ];
        }
        usort($sections, static fn (array $a, array $b): int => strnatcasecmp($a['entity'], $b['entity']));

        return $sections;
    }

    /**
     * Morceaux HTML d'une partie, à écrire l'un après l'autre : en-tête et soldes, tâches, totaux.
     *
     * @param array<string, mixed> $section Partie de sections().
     * @return list<string>
     */
    public static function html(array $section, string $month, bool $amounts): array
    {
        $blocks = [['block' => 'head']];
        foreach (array_chunk($section['lines'], self::LINES_PER_TABLE) as $lines) {
            $blocks[] = ['block' => 'lines', 'lines' => $lines];
        }
        $blocks[] = ['block' => 'foot'];

        return array_map(
            static fn (array $block): string => TemplateRenderer::getInstance()->render(
                '@finops/pdf/supportstatement.html.twig',
                $block + $section + [
                    'month'        => $month,
                    'with_amounts' => $amounts,
                    'statuses'     => SupportStatement::statuses(),
                ]
            ),
            $blocks
        );
    }

    /**
     * Fichier PDF du relevé.
     *
     * @param array<string, mixed> $statement Résultat de SupportStatement::build().
     * @param array{entity: int, recursive: bool, month: string} $filters
     * @return array{filename: string, content: string}
     */
    public static function file(array $statement, array $filters, bool $amounts): array
    {
        $pdf = new GLPIPDF(
            ['font' => $_SESSION['glpipdffont'] ?? 'helvetica', 'font_size' => 9],
            count($statement['lines']),
            sprintf(__('Time spent statement, %s', 'finops'), $filters['month']),
            false
        );
        foreach (self::sections($statement, $filters['month']) as $section) {
            $pdf->AddPage();
            foreach (self::html($section, $filters['month'], $amounts) as $html) {
                $pdf->writeHTML($html);
            }
        }

        return [
            'filename' => sprintf('finops-time-%d-%s.pdf', $filters['entity'], $filters['month']),
            'content'  => (string) $pdf->Output('', 'S'),
        ];
    }
}
