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

namespace GlpiPlugin\Finops\Source;

/**
 * Fournisseurs d'IA générative en lecture seule (issue #171) : coûts quotidiens par projet, modèle et
 * clé d'API, lus sur clic par l'API de coûts d'OpenAI ou d'Anthropic. Comptes et clés : onglet
 * « Sources de coûts » de la configuration ; lecture : page d'import.
 */
final class AiProviderSource implements CostSource
{
    public function key(): string
    {
        return 'ai-provider';
    }

    public function label(): string
    {
        return __('Generative AI (OpenAI, Anthropic)', 'finops');
    }

    public function description(): string
    {
        return __(
            'Daily costs per project, model and API key, read on request from the cost API of the provider. '
            . 'Prompts and answers are never read.',
            'finops'
        );
    }

    public function icon(): string
    {
        return 'ti ti-sparkles';
    }

    public function kind(): string
    {
        return self::KIND_API;
    }

    public function isAvailable(): bool
    {
        return true;
    }
}
