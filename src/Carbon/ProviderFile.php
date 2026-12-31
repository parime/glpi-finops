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

namespace GlpiPlugin\Finops\Carbon;

use GlpiPlugin\Finops\Import\CsvCostParser;

/**
 * Fichier d'émissions d'un fournisseur (issue #21), reconnu à ses colonnes et ramené à des lignes communes en
 * kg CO2e. Rien n'est écrit ici. Seuls sont lus les formats décrits par la documentation officielle ; aucun
 * champ n'est deviné :
 *
 * - AWS : AWS Data Exports, table CARBON_EMISSIONS, en CSV (tonnes, converties en kg). Une ligne par mois,
 *   compte, produit et région. https://docs.aws.amazon.com/cur/latest/userguide/carbon-emissions-columns.html
 *   Les colonnes du scope 3 sont exigées : sans elles, le total d'un ancien fichier ne serait pas comparable ;
 * - Google Cloud : table carbon_footprint de l'export BigQuery, en JSON (une ligne par objet), ou résultat de
 *   la requête publiée par Google, en CSV ou en JSON, qui ne donne que les émissions selon le lieu.
 *   https://docs.cloud.google.com/carbon-footprint/docs/data-schema
 *   https://docs.cloud.google.com/carbon-footprint/docs/export#exporting_to_google_sheets_or_csv ;
 * - Azure : rapport ItemDetailsReport par ressource de l'API Carbon optimization, réponse de l'API ou fichier
 *   du script publié par Microsoft (une ligne par objet), en kg.
 *   https://learn.microsoft.com/en-us/rest/api/carbon/carbon-service/query-carbon-emission-reports
 *   https://learn.microsoft.com/en-us/azure/carbon-optimization/tutorial-export-python
 *   Le mois et les scopes demandés ne sont pas dans la réponse : la personne qui importe les donne. Le scope 2
 *   d'Azure est celui du marché (« Scope 2 Market »,
 *   https://learn.microsoft.com/en-us/azure/carbon-optimization/view-emissions). L'export CSV du portail Azure
 *   n'est pas lu : Microsoft ne publie pas le nom de ses colonnes.
 *
 * Les trois couvrent les scopes 1, 2 et 3 du fournisseur. Les totaux « marché » et « lieu » restent séparés.
 *
 * @phpstan-type Emission array{usage_month: string, provider: string, account: string, service: string,
 *     region: string, resource: string, kg_market: ?float, kg_location: ?float, model_version: string,
 *     source_key: string, line: int}
 * @phpstan-type Parsed array{rows: list<Emission>, errors: list<array{line: int, code: string}>, rejected: int,
 *     fatal: ?string, missing: list<string>, format: string}
 */
final class ProviderFile
{
    public const AWS = 'aws-carbon';
    public const GCP = 'gcp-carbon';
    public const AZURE = 'azure-carbon';

    // Erreurs de fichier, en plus de celles de CsvCostParser.
    public const E_FORMAT = 'format';
    public const E_REPORT = 'report';
    public const E_PAGES = 'pages';
    public const E_MONTH = 'month';
    public const E_SCOPES = 'scopes';
    public const E_MODELS = 'models';
    // Erreurs de ligne.
    public const E_JSON = 'json';
    public const E_PERIOD = 'period';
    public const E_UNIT = 'unit';
    public const E_ACCOUNT = 'account';
    public const E_VALUE = 'value';
    public const E_DUPLICATE = 'duplicate';

    private const AWS_UNIT = 'mtco2e';
    private const AWS_COLUMNS = [
        'usage_period_start', 'usage_period_end', 'usage_account_id', 'product_code', 'region_code', 'location',
        'model_version', 'total_mbm_emissions_value', 'total_mbm_emissions_unit', 'total_lbm_emissions_value',
        'total_lbm_emissions_unit', 'total_scope_3_mbm_emissions_value', 'total_scope_3_lbm_emissions_value',
    ];
    /** Colonnes qui suffisent à reconnaître un fichier, même incomplet. */
    private const AWS_MARKS = ['usage_period_start', 'total_mbm_emissions_value'];

    /** Champ de la table de Google => nom dans la requête publiée par Google (null : absent de la requête). */
    private const GCP_FIELDS = [
        'usage_month'                                  => 'usage_month',
        'billing_account_id'                           => 'billing_account_id',
        'project.number'                               => 'project_number',
        'project.id'                                   => 'project_id',
        'service.id'                                   => 'service_id',
        'service.description'                          => 'service_description',
        'location.location'                            => 'location',
        'location.region'                              => 'region',
        'carbon_model_version'                         => 'carbon_model_version',
        'carbon_footprint_total_kgCO2e.location_based' => 'carbon_footprint_total_location_based',
        'carbon_footprint_total_kgCO2e.market_based'   => null,
    ];

    private const AZURE_TYPE = 'ResourceItemDetailsData';

    /** @var array<string, Emission> */
    private array $rows = [];

    /** @var list<array{line: int, code: string}> */
    private array $errors = [];
    private int $rejected = 0;
    private bool $mixedModels = false;

    private function __construct(private readonly string $format, private readonly string $month)
    {
    }

    /**
     * @param string $month Mois du rapport Azure (AAAA-MM), que son fichier ne porte pas ; ignoré ailleurs.
     * @param bool $allScopes Rapport Azure demandé avec les scopes 1, 2 et 3.
     * @return Parsed
     */
    public static function parse(string $content, string $month = '', bool $allScopes = false): array
    {
        [$content, $error] = CsvCostParser::checkText($content);
        if ($error !== null) {
            return self::fatal($error);
        }
        $first = ltrim($content)[0];
        [$items, $format, $error, $missing] = $first === '{' || $first === '['
            ? self::readJson(trim($content))
            : self::readCsv($content);
        if ($error === null && $format === self::AZURE) {
            $error = match (true) {
                preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month) !== 1 => self::E_MONTH,
                !$allScopes => self::E_SCOPES,
                default     => null,
            };
        }
        if ($error !== null) {
            return self::fatal($error, $missing, $format);
        }
        $file = new self($format, $month);
        foreach ($items as $line => $item) {
            $file->add($item, $line);
        }

        return $file->result();
    }

    /**
     * @return array{0: array<int, array<string, mixed>|null>, 1: string, 2: ?string, 3: list<string>}
     *     Lignes par numéro (null : illisible), format, erreur, colonnes absentes.
     */
    private static function readCsv(string $content): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [[], '', CsvCostParser::E_UNREADABLE, []];
        }
        fwrite($stream, $content);
        rewind($stream);
        $delimiter = CsvCostParser::guessDelimiter((string) strtok($content, "\r\n"));
        $header = array_map(
            static fn (?string $name): string => strtolower(trim((string) $name)),
            fgetcsv($stream, null, $delimiter, '"', '') ?: []
        );
        $format = match (true) {
            array_diff(self::AWS_MARKS, $header) === [] => self::AWS,
            in_array(self::GCP_FIELDS['carbon_footprint_total_kgCO2e.location_based'], $header, true) => self::GCP,
            default => '',
        };
        $required = $format === self::AWS ? self::AWS_COLUMNS : array_values(array_filter(self::GCP_FIELDS));
        $missing = array_values(array_diff($required, $header));
        $error = match (true) {
            count($header) > CsvCostParser::MAX_COLUMNS => CsvCostParser::E_TOO_MANY_COLUMNS,
            $format === ''  => self::E_FORMAT,
            $missing !== [] => CsvCostParser::E_COLUMNS,
            default         => null,
        };
        $items = [];
        $line = 1;
        while ($error === null && ($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells !== [null]) {
                $items[$line] = count($cells) === count($header) ? array_combine($header, $cells) : null;
            }
            $error = count($items) > CsvCostParser::MAX_LINES ? CsvCostParser::E_TOO_MANY_LINES : null;
        }
        fclose($stream);

        return [$items, $format, $error, $format === '' ? [] : $missing];
    }

    /**
     * Un objet par ligne, tableau d'objets, ou réponse de l'API d'Azure.
     *
     * @return array{0: array<int, array<string, mixed>|null>, 1: string, 2: ?string, 3: list<string>}
     */
    private static function readJson(string $content): array
    {
        $whole = json_decode($content, true, 8);
        $list = [];
        if (!is_array($whole)) {
            foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $index => $text) {
                if (trim($text) !== '') {
                    $list[$index + 1] = json_decode($text, true, 8);
                }
            }
        } elseif (is_array($whole['value'] ?? null)) {
            // Réponse de l'API d'Azure : une page suivante annoncée rendrait le total faux.
            if (($whole['skipToken'] ?? '') !== '') {
                return [[], self::AZURE, self::E_PAGES, []];
            }
            $list = $whole['value'];
        } else {
            $list = array_is_list($whole) ? $whole : [$whole];
        }
        if (count($list) > CsvCostParser::MAX_LINES) {
            return [[], '', CsvCostParser::E_TOO_MANY_LINES, []];
        }
        $items = [];
        $shift = array_is_list($list) ? 1 : 0;
        $format = '';
        foreach ($list as $line => $item) {
            $item = is_array($item) ? self::flatten($item) : null;
            $items[(int) $line + $shift] = $item;
            if ($format === '' && $item !== null) {
                $format = isset($item['dataType']) ? self::AZURE : (isset($item['usage_month']) ? self::GCP : '');
            }
            if ($format === self::AZURE && $item !== null && ($item['dataType'] ?? '') !== self::AZURE_TYPE) {
                return [[], $format, self::E_REPORT, []];
            }
        }

        return [$items, $format, $format === '' ? self::E_FORMAT : null, []];
    }

    /**
     * @param array<array-key, mixed> $item
     * @return array<string, mixed> Champs imbriqués nommés « parent.enfant ».
     */
    private static function flatten(array $item, string $prefix = ''): array
    {
        $flat = [];
        foreach ($item as $name => $value) {
            if (is_array($value)) {
                $flat += self::flatten($value, $prefix . $name . '.');
            } else {
                $flat[$prefix . $name] = $value;
            }
        }

        return $flat;
    }

    /**
     * @param array<string, mixed>|null $item
     */
    private function add(?array $item, int $line): void
    {
        if ($item === null) {
            $this->reject($line, self::E_JSON);

            return;
        }
        $row = match ($this->format) {
            self::AWS => self::aws($item),
            self::GCP => self::gcp($item),
            default   => self::azure($item, $this->month),
        };
        if (is_string($row)) {
            $this->reject($line, $row);

            return;
        }
        $row['source_key'] = hash('sha256', (string) json_encode([$this->format, $row['usage_month'], ...$row['id']]));
        unset($row['id']);
        $known = $this->rows[$row['source_key']] ?? null;
        if ($known === null) {
            $this->rows[$row['source_key']] = $row + ['line' => $line];
        } elseif ($known['model_version'] !== $row['model_version']) {
            $this->mixedModels = true;
        } elseif ([$known['kg_market'], $known['kg_location']] !== [$row['kg_market'], $row['kg_location']]) {
            // La même ligne répétée à l'identique (script lancé deux fois) est ignorée ; deux valeurs, refusées.
            $this->reject($line, self::E_DUPLICATE);
        }
    }

    private function reject(int $line, string $code): void
    {
        $this->rejected++;
        if (count($this->errors) < CsvCostParser::MAX_ERRORS_KEPT) {
            $this->errors[] = ['line' => $line, 'code' => $code];
        }
    }

    /**
     * @return Parsed
     */
    private function result(): array
    {
        // Deux versions de la méthode du fournisseur pour un même compte et un même mois : l'une remplace
        // l'autre, elles ne s'additionnent pas. Le fichier entier est refusé.
        $models = [];
        foreach ($this->rows as $row) {
            $models[$row['account'] . '|' . $row['usage_month']][$row['model_version']] = true;
        }
        if ($this->mixedModels || array_filter($models, static fn (array $v): bool => count($v) > 1) !== []) {
            return self::fatal(self::E_MODELS, [], $this->format);
        }

        return [
            'rows'     => array_values($this->rows),
            'errors'   => $this->errors,
            'rejected' => $this->rejected,
            'fatal'    => null,
            'missing'  => [],
            'format'   => $this->format,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|string Ligne, avec ce qui l'identifie (id), ou code d'erreur.
     */
    private static function aws(array $item): array|string
    {
        $start = CsvCostParser::parseDate(self::text($item, 'usage_period_start'));
        $end = CsvCostParser::parseDate(self::text($item, 'usage_period_end'));
        if ($start === null || $end === null || !self::isOneMonth($start, $end)) {
            return self::E_PERIOD;
        }
        $kilos = [];
        foreach (['mbm', 'lbm'] as $method) {
            $value = $item['total_' . $method . '_emissions_value'];
            $kilos[$method] = self::kilos($value, 1000.0);
            $unit = strtolower(self::text($item, 'total_' . $method . '_emissions_unit'));
            if ($kilos[$method] !== null && $unit !== self::AWS_UNIT) {
                return self::E_UNIT;
            }
        }
        $account = self::text($item, 'usage_account_id');
        $region = self::text($item, 'region_code');

        return self::row([
            'usage_month'   => substr($start, 0, 7),
            'provider'      => Providers::AWS,
            'account'       => $account,
            'service'       => self::text($item, 'product_code'),
            'region'        => $region !== '' ? $region : self::text($item, 'location'),
            'resource'      => '',
            'kg_market'     => $kilos['mbm'],
            'kg_location'   => $kilos['lbm'],
            'model_version' => self::text($item, 'model_version', 64),
        ], [
            $account, self::text($item, 'product_code'), $region, self::text($item, 'location'),
        ], [$item['total_mbm_emissions_value'], $item['total_lbm_emissions_value']]);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|string
     */
    private static function gcp(array $item): array|string
    {
        foreach (self::GCP_FIELDS as $field => $alias) {
            $item[$field] ??= $alias === null ? null : $item[$alias] ?? null;
        }
        $date = CsvCostParser::parseDate(self::text($item, 'usage_month'));
        if ($date === null) {
            return self::E_PERIOD;
        }
        $number = self::text($item, 'project.number');
        $project = self::text($item, 'project.id');
        $billing = self::text($item, 'billing_account_id');
        $service = self::text($item, 'service.description');
        $region = self::text($item, 'location.region');
        $location = self::text($item, 'location.location');
        $market = $item['carbon_footprint_total_kgCO2e.market_based'];
        $local = $item['carbon_footprint_total_kgCO2e.location_based'];

        return self::row([
            'usage_month'   => substr($date, 0, 7),
            'provider'      => Providers::GCP,
            // Même compte que les coûts de Google Cloud : le projet, sinon le compte de facturation.
            'account'       => $project ?: $number ?: $billing,
            'service'       => $service !== '' ? $service : self::text($item, 'service.id'),
            'region'        => $region !== '' ? $region : $location,
            'resource'      => '',
            'kg_market'     => self::kilos($market),
            'kg_location'   => self::kilos($local),
            'model_version' => self::text($item, 'carbon_model_version', 64),
        ], [
            $billing, $number !== '' ? $number : $project, self::text($item, 'service.id'), $region, $location,
        ], [$market, $local]);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|string
     */
    private static function azure(array $item, string $month): array|string
    {
        $resource = strtolower(self::text($item, 'resourceId'));
        $value = $item['latestMonthEmissions'] ?? null;

        return self::row([
            'usage_month'   => $month,
            'provider'      => Providers::AZURE,
            'account'       => $resource === '' ? '' : strtolower(self::text($item, 'subscriptionId')),
            'service'       => self::text($item, 'resourceType'),
            'region'        => Providers::region(Providers::AZURE, self::text($item, 'location')),
            'resource'      => $resource,
            'kg_market'     => self::kilos($value),
            'kg_location'   => null,
            'model_version' => '',
        ], [self::text($item, 'subscriptionId'), $resource], [$value]);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $identity
     * @param list<mixed> $values Valeurs lues : une valeur présente mais illisible rejette la ligne.
     * @return array<string, mixed>|string
     */
    private static function row(array $row, array $identity, array $values): array|string
    {
        if ($row['account'] === '') {
            return self::E_ACCOUNT;
        }
        foreach ($values as $value) {
            if ($value !== null && trim((string) $value) !== '' && self::kilos($value) === null) {
                return self::E_VALUE;
            }
        }
        if ($row['kg_market'] === null && $row['kg_location'] === null) {
            return self::E_VALUE;
        }

        return $row + ['id' => $identity];
    }

    /**
     * Émissions en kg à 6 décimales ; null si la valeur est absente ou illisible.
     */
    private static function kilos(mixed $value, float $factor = 1.0): ?float
    {
        $value = is_string($value) ? trim($value) : $value;
        if (!is_numeric($value)) {
            return null;
        }
        $kilos = (float) $value * $factor;

        return is_finite($kilos) && $kilos >= 0.0 && $kilos <= CsvCostParser::MAX_AMOUNT ? round($kilos, 6) : null;
    }

    /** Fin de période : dernier jour du mois, ou premier jour du suivant (borne exclue). */
    private static function isOneMonth(string $start, string $end): bool
    {
        $first = new \DateTimeImmutable(substr($start, 0, 7) . '-01');

        return substr($start, 8) === '01'
            && in_array($end, [$first->format('Y-m-t'), $first->modify('+1 month')->format('Y-m-d')], true);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function text(array $item, string $field, int $max = CsvCostParser::MAX_FIELD): string
    {
        $value = $item[$field] ?? '';

        return is_scalar($value) ? CsvCostParser::clean((string) $value, $max) : '';
    }

    /**
     * @param list<string> $missing
     * @return Parsed
     */
    private static function fatal(string $code, array $missing = [], string $format = ''): array
    {
        return [
            'rows' => [], 'errors' => [], 'rejected' => 0, 'fatal' => $code, 'missing' => $missing, 'format' => $format,
        ];
    }
}
