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

namespace GlpiPlugin\Finops\Import;

use GlpiPlugin\Finops\Gcp\BillingLines;
use Normalizer;

/**
 * Lecture sûre d'un fichier de coûts au format CSV commun (source « csv ») : date, fournisseur,
 * compte ou abonnement, service, ressource, coût, devise, étiquettes.
 *
 * Défenses : taille du fichier bornée avant toute lecture, fichier binaire (octet nul) ou contenant
 * du code PHP refusé, encodage converti en UTF-8, nombre de lignes et de colonnes borné, cellules
 * sans caractère de contrôle et tronquées, nombres et dates validés. Une ligne invalide est rejetée
 * avec son numéro et sa raison ; le reste du fichier est lu. Rien n'est écrit ici.
 *
 * Un export au format FOCUS (FinOps Open Cost and Usage Specification) est reconnu à ses colonnes et
 * lu d'après la spécification (voir FocusFormat) ; le résultat porte alors le format « focus ».
 * Un export AWS Cost and Usage Report (CUR historique ou CUR 2.0) est reconnu de même et lu d'après
 * la documentation d'AWS (voir AwsCurFormat) ; le résultat porte alors le format « aws-cur ».
 * Un export Azure Cost Management « Cost and usage details » (coût réel ou amorti) est reconnu de
 * même et lu d'après la documentation de Microsoft (voir AzureCostFormat) ; le résultat porte alors
 * le format « azure-cost » et, quand le fichier permet de le dire, le type d'export (« variant »).
 *
 * Le résultat de la requête du plugin sur l'export de facturation de Google Cloud (voir Gcp\BillingQuery)
 * est reconnu de même (voir Gcp\BillingLines) ; le résultat porte alors le format « gcp-billing » et, comme
 * variante, l'export standard ou détaillé.
 *
 * Un fichier compressé en gzip (.csv.gz, forme de livraison du CUR) est décompressé en mémoire, avec
 * la même limite de taille appliquée au contenu décompressé (protection contre les bombes gzip).
 */
final class CsvCostParser
{
    public const MAX_LINES = 200000;
    public const MAX_COLUMNS = 64;
    public const MAX_FIELD = 255;
    public const MAX_TAGS = 50;
    public const MAX_TAG_LENGTH = 100;
    public const MAX_ERRORS_KEPT = 100;
    public const MAX_AMOUNT = 1000000000000;

    public const ALLOWED_EXTENSIONS = ['csv', 'txt'];

    /** Fichier compressé : .csv.gz ou .txt.gz (issue #3). */
    public const GZIP_EXTENSION = 'gz';

    /** Colonnes reconnues et leurs synonymes (en-tête normalisé : minuscules, « _ » pour les séparateurs). */
    public const COLUMNS = [
        'date'     => ['date', 'usage_date', 'day', 'billing_date', 'usage_start_date'],
        'provider' => ['provider', 'cloud', 'vendor', 'supplier'],
        'account'  => [
            'account', 'account_id', 'account_name', 'subscription', 'subscription_id', 'project', 'project_id',
        ],
        'service'  => ['service', 'service_name', 'product', 'product_name', 'category', 'meter_category'],
        'resource' => ['resource', 'resource_id', 'resource_name', 'instance', 'instance_id'],
        'cost'     => ['cost', 'amount', 'total', 'cost_amount', 'unblended_cost'],
        'currency' => ['currency', 'currency_code', 'billing_currency'],
        'tags'     => ['tags', 'labels'],
        'region'   => ['region', 'region_id', 'region_code'],
    ];
    /** Noms français usuels des mêmes colonnes, écrits sans accent (l'en-tête est lu sans accent ni majuscule). */
    public const FRENCH = [
        'date'     => ['jour', 'date_usage', 'date_utilisation', 'date_consommation', 'date_facturation'],
        'provider' => ['fournisseur', 'prestataire'],
        'account'  => ['compte', 'id_compte', 'nom_compte', 'numero_compte', 'abonnement', 'projet'],
        'service'  => ['nom_service', 'produit', 'nom_produit', 'categorie'],
        'resource' => ['ressource', 'id_ressource', 'nom_ressource'],
        'cost'     => ['cout', 'montant', 'cout_total', 'montant_total'],
        'currency' => ['devise', 'code_devise', 'monnaie'],
        'tags'     => ['etiquettes', 'etiquette'],
        'region'   => ['nom_region', 'code_region'],
    ];
    public const REQUIRED = ['date', 'provider', 'cost'];
    /** Colonnes où un mauvais choix fausserait les coûts. */
    private const DECISIVE = ['date', 'provider', 'cost', 'currency'];

    // Erreurs de fichier (le fichier entier est refusé).
    public const E_UNREADABLE = 'unreadable';
    public const E_TOO_LARGE = 'too_large';
    public const E_EMPTY = 'empty';
    public const E_BINARY = 'binary';
    public const E_CODE = 'code';
    public const E_COLUMNS = 'missing_columns';
    public const E_AMBIGUOUS = 'ambiguous_columns';
    public const E_TOO_MANY_COLUMNS = 'too_many_columns';
    public const E_TOO_MANY_LINES = 'too_many_lines';
    // Erreurs de ligne (la ligne seule est rejetée).
    public const E_DATE = 'date';
    public const E_PROVIDER = 'provider';
    public const E_COST = 'cost';
    public const E_CURRENCY = 'currency';
    public const E_SHAPE = 'shape';
    public const E_DATE_ORDER = 'date_order';

    // Format reconnu d'après l'en-tête.
    public const FORMAT_CSV = 'csv';
    public const FORMAT_FOCUS = 'focus';
    public const FORMAT_AWS_CUR = 'aws-cur';
    public const FORMAT_AZURE = 'azure-cost';
    public const FORMAT_GCP = 'gcp-billing';

    public function __construct(
        private readonly string $defaultCurrency = 'EUR',
        private readonly int $maxBytes = 5242880
    ) {
    }

    public static function isAllowedName(string $filename): bool
    {
        $filename = strtolower($filename);
        if (self::isGzipName($filename)) {
            $filename = substr($filename, 0, -strlen('.' . self::GZIP_EXTENSION));
        }

        return in_array(pathinfo($filename, PATHINFO_EXTENSION), self::ALLOWED_EXTENSIONS, true);
    }

    /** Nom de fichier compressé en gzip (.csv.gz, .txt.gz). */
    public static function isGzipName(string $filename): bool
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === self::GZIP_EXTENSION;
    }

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    public function parseFile(string $path): array
    {
        [$content, $error] = $this->readFile($path);

        return $error === null ? $this->parseString($content) : self::fatal($error);
    }

    /**
     * Contenu d'un fichier déposé, de taille bornée, décompressé si c'est un gzip.
     *
     * @return array{0: string, 1: ?string} Contenu et code d'erreur (null : lu).
     */
    public function readFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return ['', self::E_UNREADABLE];
        }
        $size = filesize($path);
        if ($size === false || $size > $this->maxBytes) {
            return ['', self::E_TOO_LARGE];
        }
        $content = file_get_contents($path, false, null, 0, $this->maxBytes + 1);
        if ($content === false) {
            return ['', self::E_UNREADABLE];
        }
        if (str_starts_with($content, "\x1F\x8B")) {
            $content = $this->gunzip($path);
            if (!is_string($content)) {
                return ['', $content === null ? self::E_UNREADABLE : self::E_TOO_LARGE];
            }
        }

        return [$content, null];
    }

    /**
     * Texte en UTF-8 sans marque d'ordre ; un contenu vide, binaire ou avec du code PHP est refusé.
     *
     * @return array{0: string, 1: ?string} Texte et code d'erreur (null : accepté).
     */
    public static function checkText(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (trim($content) === '') {
            return ['', self::E_EMPTY];
        }
        if (str_contains($content, "\0")) {
            return ['', self::E_BINARY];
        }
        if (preg_match('/<\?(php|=)/i', $content) === 1) {
            return ['', self::E_CODE];
        }

        return [
            mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252'),
            null,
        ];
    }

    /**
     * Décompression gzip bornée : lecture par blocs, arrêtée dès que le contenu dépasse la taille
     * maximale (rendu false), sans jamais décompresser tout le fichier d'un coup.
     */
    private function gunzip(string $path): string|false|null
    {
        $handle = @gzopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $content = '';
        while (!gzeof($handle)) {
            $chunk = gzread($handle, 65536);
            if ($chunk === false) {
                gzclose($handle);
                return null;
            }
            $content .= $chunk;
            if (strlen($content) > $this->maxBytes) {
                gzclose($handle);
                return false;
            }
        }
        gzclose($handle);

        return $content;
    }

    /**
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     * @param ?string $month Mois connu du contenu (AAAA-MM), pour l'ordre des dates d'un rapport
     *     Azure demandé par l'API (AzureCostFormat::dateOrder()).
     */
    public function parseString(string $content, ?string $month = null): array
    {
        if (strlen($content) > $this->maxBytes) {
            return self::fatal(self::E_TOO_LARGE);
        }
        [$content, $error] = self::checkText($content);
        if ($error !== null) {
            return self::fatal($error);
        }

        $firstLine = strtok($content, "\r\n");
        $delimiter = self::guessDelimiter($firstLine === false ? '' : $firstLine);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return self::fatal(self::E_UNREADABLE);
        }
        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv($stream, null, $delimiter, '"', '');
        if (!is_array($header)) {
            fclose($stream);
            return self::fatal(self::E_EMPTY);
        }
        $format = self::detectFormat($header);
        if (count($header) > self::maxColumns($format)) {
            fclose($stream);
            return self::fatal(self::E_TOO_MANY_COLUMNS);
        }
        if ($format === self::FORMAT_GCP) {
            return self::readGcp($stream, $delimiter, $header);
        }
        $ambiguous = $format === self::FORMAT_CSV ? self::ambiguous($header) : [];
        if ($ambiguous !== []) {
            fclose($stream);
            return self::fatal(self::E_AMBIGUOUS, $ambiguous);
        }
        $map = match ($format) {
            self::FORMAT_FOCUS   => FocusFormat::mapHeader($header),
            self::FORMAT_AWS_CUR => AwsCurFormat::mapHeader($header),
            self::FORMAT_AZURE   => AzureCostFormat::mapHeader($header),
            default              => self::mapHeader($header),
        };
        $tagColumns = $format === self::FORMAT_AWS_CUR ? AwsCurFormat::tagColumns($header) : [];
        $required = match ($format) {
            self::FORMAT_AWS_CUR => AwsCurFormat::REQUIRED,
            self::FORMAT_AZURE   => AzureCostFormat::REQUIRED,
            default              => self::REQUIRED,
        };
        $missing = array_values(array_diff($required, array_keys($map)));
        if ($missing !== []) {
            fclose($stream);
            return self::fatal(self::E_COLUMNS, $missing);
        }
        // Export Azure : ordre jour/mois des dates et type d'export, déduits du fichier entier.
        $dateOrder = null;
        $variant = '';
        if ($format === self::FORMAT_AZURE) {
            [$dateOrder, $variant] = self::scanAzure($stream, $delimiter, $header, $map, $month);
        }

        $commitments = new CommitmentColumns($format, $header, $variant);
        $rows = $errors = [];
        $rejected = 0;
        $occurrences = [];
        $line = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($line > self::MAX_LINES + 1) {
                fclose($stream);
                return self::fatal(self::E_TOO_MANY_LINES);
            }
            if ($cells === [null] || implode('', array_map('strval', $cells)) === '') {
                continue;
            }
            $result = $this->parseRow($cells, $map, count($header), $format, $tagColumns, $dateOrder);
            if (is_string($result)) {
                $rejected++;
                if (count($errors) < self::MAX_ERRORS_KEPT) {
                    $errors[] = ['line' => $line, 'code' => $result];
                }
                continue;
            }
            // Clé de la source : la même ligne réimportée garde sa clé (import idempotent) ; deux
            // lignes identiques d'un même fichier restent deux lignes (numéro d'occurrence).
            $base = hash('sha256', implode("\x1F", $result));
            $occurrences[$base] = ($occurrences[$base] ?? 0) + 1;
            $result['source_key'] = hash('sha256', $base . '#' . $occurrences[$base]);
            // Région (issue #168) : hors de la clé, pour qu'un fichier déjà importé reste reconnu.
            $result['region'] = $this->region($cells, $map, $format);
            $result['line'] = (string) $line;
            // Engagements (issue #20) : hors de la clé, eux aussi.
            $result += $commitments->read($cells);
            $rows[] = $result;
        }
        fclose($stream);

        return [
            'rows'     => $rows,
            'errors'   => $errors,
            'rejected' => $rejected,
            'fatal'    => null,
            'missing'  => [],
            'format'   => $format,
            'variant'  => $variant,
        ];
    }

    /**
     * Résultat de la requête sur l'export de Google Cloud : ses lignes gardent leur clé quand un montant
     * est révisé.
     *
     * @param resource $stream
     * @param list<string|null> $header
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    private static function readGcp($stream, string $delimiter, array $header): array
    {
        $lines = new BillingLines();
        $line = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if (++$line > self::MAX_LINES + 1) {
                fclose($stream);
                return self::fatal(self::E_TOO_MANY_LINES);
            }
            if ($cells !== [null]) {
                $lines->add(BillingLines::named($header, $cells), $line);
            }
        }
        fclose($stream);

        return $lines->result() + [
            'fatal'   => null,
            'missing' => [],
            'format'  => self::FORMAT_GCP,
            'variant' => BillingLines::kindOf($header),
        ];
    }

    /**
     * Premier passage sur un export Azure (lignes bornées par MAX_LINES) : ordre jour/mois des dates
     * à barres et type d'export (réel ou amorti), puis retour au début des données.
     *
     * @param resource $stream
     * @param list<string|null> $header
     * @param array<string, list<int>> $map
     * @return array{0: ?string, 1: string}
     */
    private static function scanAzure($stream, string $delimiter, array $header, array $map, ?string $month): array
    {
        $chargeType = AzureCostFormat::position($header, 'chargetype');
        $pricingModel = AzureCostFormat::position($header, 'pricingmodel');
        $dates = [];
        $variants = [];
        $line = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false && ++$line <= self::MAX_LINES + 1) {
            foreach ($map['date'] as $position) {
                $date = trim((string) ($cells[$position] ?? ''));
                if ($date !== '') {
                    if (AzureCostFormat::isSlashDate($date)) {
                        $dates[] = $date;
                    }
                    break;
                }
            }
            $variant = AzureCostFormat::variantOf(
                $chargeType === null ? '' : (string) ($cells[$chargeType] ?? ''),
                $pricingModel === null ? '' : (string) ($cells[$pricingModel] ?? '')
            );
            if ($variant !== '') {
                $variants[$variant] = true;
            }
        }
        rewind($stream);
        fgetcsv($stream, null, $delimiter, '"', '');

        return [
            AzureCostFormat::dateOrder($dates, $month),
            count($variants) === 1 ? (string) array_key_first($variants) : '',
        ];
    }

    /**
     * Format reconnu d'après l'en-tête : FOCUS, AWS CUR, Azure, Google Cloud, sinon CSV commun.
     *
     * @param list<string|null> $header
     */
    public static function detectFormat(array $header): string
    {
        if (count($header) <= FocusFormat::MAX_COLUMNS && FocusFormat::detect($header)) {
            return self::FORMAT_FOCUS;
        }
        if (count($header) <= AwsCurFormat::MAX_COLUMNS && AwsCurFormat::detect($header)) {
            return self::FORMAT_AWS_CUR;
        }
        if (count($header) <= AzureCostFormat::MAX_COLUMNS && AzureCostFormat::detect($header)) {
            return self::FORMAT_AZURE;
        }
        if (BillingLines::detect($header)) {
            return self::FORMAT_GCP;
        }

        return self::FORMAT_CSV;
    }

    private static function maxColumns(string $format): int
    {
        return match ($format) {
            self::FORMAT_FOCUS   => FocusFormat::MAX_COLUMNS,
            self::FORMAT_AWS_CUR => AwsCurFormat::MAX_COLUMNS,
            self::FORMAT_AZURE   => AzureCostFormat::MAX_COLUMNS,
            default              => self::MAX_COLUMNS,
        };
    }

    /**
     * @param list<string|null> $cells
     * @param array<string, list<int>> $map Colonne commune => positions, la première non vide l'emporte.
     * @param array<int, string> $tagColumns Colonnes d'étiquettes du CUR historique (position => clé).
     * @param ?string $dateOrder Ordre jour/mois des dates à barres d'un export Azure (null : inconnu).
     * @return array<string, string>|string Ligne au format commun, ou code d'erreur.
     */
    private function parseRow(
        array $cells,
        array $map,
        int $width,
        string $format = self::FORMAT_CSV,
        array $tagColumns = [],
        ?string $dateOrder = null
    ): array|string {
        if (count($cells) > max($width, self::maxColumns($format))) {
            return self::E_SHAPE;
        }
        $focus = $format === self::FORMAT_FOCUS;
        $aws = $format === self::FORMAT_AWS_CUR;
        $azure = $format === self::FORMAT_AZURE;
        $raw = static function (string $column) use ($cells, $map, $focus, $azure): string {
            foreach ($map[$column] ?? [] as $position) {
                $value = (string) ($cells[$position] ?? '');
                if ($focus) {
                    $value = FocusFormat::value($value);
                }
                if ($azure) {
                    $value = AzureCostFormat::value($column, $value);
                }
                if (trim($value) !== '') {
                    return $value;
                }
            }

            return '';
        };
        $get = static fn (string $column): string => self::clean($raw($column));

        if ($azure && AzureCostFormat::isSlashDate($get('date')) && $dateOrder === null) {
            return self::E_DATE_ORDER;
        }
        $date = self::parseDate($azure ? AzureCostFormat::date($get('date'), $dateOrder) : $get('date'));
        if ($date === null) {
            return self::E_DATE;
        }
        $provider = match ($format) {
            self::FORMAT_FOCUS   => FocusFormat::provider($get('provider')),
            self::FORMAT_AWS_CUR => AwsCurFormat::PROVIDER,
            self::FORMAT_AZURE   => FocusFormat::provider($get('provider')) ?: AzureCostFormat::PROVIDER,
            default              => strtolower($get('provider')),
        };
        if (preg_match('/^[a-z0-9][a-z0-9 ._-]{0,63}$/', $provider) !== 1) {
            return self::E_PROVIDER;
        }
        // Montants FOCUS et AWS (double en CUR 2.0) : décimal libre ou notation scientifique.
        $cost = self::parseAmount($focus || $aws || $azure ? FocusFormat::amount($get('cost')) : $get('cost'));
        if ($cost === null) {
            return self::E_COST;
        }
        $currency = strtoupper($get('currency'));
        if ($currency === '') {
            $currency = $this->defaultCurrency;
        } elseif (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return self::E_CURRENCY;
        }

        return [
            'usage_date'  => $date,
            'usage_month' => substr($date, 0, 7),
            'provider'    => $provider,
            'account'     => $get('account'),
            'service'     => $get('service'),
            'resource'    => $get('resource'),
            'cost'        => $cost,
            'currency'    => $currency,
            'tags'        => self::parseTags(match (true) {
                $aws    => AwsCurFormat::tags($cells, $tagColumns),
                $azure  => AzureCostFormat::tags($raw('tags')),
                default => $raw('tags'),
            }),
        ];
    }

    /**
     * Région de la ligne (issue #168), vide quand le fichier ne la donne pas.
     *
     * @param list<string|null> $cells
     * @param array<string, list<int>> $map
     */
    private function region(array $cells, array $map, string $format): string
    {
        foreach ($map['region'] ?? [] as $position) {
            $value = (string) ($cells[$position] ?? '');
            $value = self::clean($format === self::FORMAT_FOCUS ? FocusFormat::value($value) : $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param list<string|null> $header
     * @return array<string, list<int>> Colonne commune => position (une seule par colonne).
     */
    private static function mapHeader(array $header): array
    {
        $names = array_map(static fn (?string $name): string => self::normalize((string) $name), $header);
        $map = [];
        // Un nom anglais l'emporte sur un nom français de la même colonne, puis le premier trouvé.
        foreach ([self::COLUMNS, self::FRENCH] as $known) {
            foreach ($names as $position => $name) {
                $column = self::columnOf($name, $known);
                if ($column !== null) {
                    $map[$column] ??= [$position];
                }
            }
        }

        return $map;
    }

    /** Nom de colonne comparable : sans accent, en minuscules, « _ » pour les séparateurs. */
    private static function normalize(string $name): string
    {
        $plain = Normalizer::normalize($name, Normalizer::FORM_D);
        $plain = preg_replace('/\p{Mn}+/u', '', $plain === false ? $name : $plain);

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $plain))), '_');
    }

    /**
     * @param array<string, list<string>> $known
     */
    private static function columnOf(string $normalized, array $known): ?string
    {
        foreach ($known as $column => $names) {
            if (in_array($normalized, $names, true)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Noms français entre lesquels choisir changerait le montant, le jour ou le fournisseur (« Coût » et
     * « Montant »), quand aucun nom anglais ne tranche. Ailleurs (« Compte » et « Projet »), le premier l'emporte.
     *
     * @param list<string|null> $header
     * @return list<string> Noms tels qu'écrits dans le fichier, vide si tout est clair.
     */
    private static function ambiguous(array $header): array
    {
        $english = $french = [];
        foreach ($header as $name) {
            $normalized = self::normalize((string) $name);
            $english[] = self::columnOf($normalized, self::COLUMNS);
            $column = self::columnOf($normalized, self::FRENCH);
            if ($column !== null) {
                $french[$column][] = str_replace(',', ' ', self::clean((string) $name));
            }
        }
        $names = [];
        foreach (array_diff_key($french, array_flip(array_filter($english))) as $column => $list) {
            if (count($list) > 1 && in_array($column, self::DECISIVE, true)) {
                $names = array_merge($names, $list);
            }
        }

        return $names;
    }

    public static function guessDelimiter(string $line): string
    {
        $best = ',';
        $count = 0;
        foreach ([',', ';', "\t", '|'] as $candidate) {
            $n = substr_count($line, $candidate);
            if ($n > $count) {
                [$best, $count] = [$candidate, $n];
            }
        }

        return $best;
    }

    /** Cellule nettoyée : sans caractère de contrôle, sans espace autour, tronquée. */
    public static function clean(string $value, int $max = self::MAX_FIELD): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return mb_substr(trim($value), 0, $max);
    }

    /** Date AAAA-MM-JJ (heure ignorée) ou JJ/MM/AAAA, entre 2000 et 2100. */
    public static function parseDate(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ][0-9:.]+(?:Z|[+-]\d{2}:?\d{2})?)?$/', $value, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $value, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } else {
            return null;
        }
        if ($y < 2000 || $y > 2100 || !checkdate($mo, $d, $y)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /**
     * Montant en texte décimal (6 décimales au plus), accepte « 1234.5 », « 1 234,50 », « 1,234.50 ».
     */
    public static function parseAmount(string $value): ?string
    {
        $value = str_replace([' ', "\u{00A0}", "\u{202F}", "'"], '', $value);
        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');
        if ($comma !== false && $dot !== false) {
            $value = $comma > $dot
                ? str_replace(',', '.', str_replace('.', '', $value))
                : str_replace(',', '', $value);
        } elseif ($comma !== false) {
            $value = str_replace(',', '.', $value);
        }
        if (preg_match('/^-?\d{1,13}(\.\d{1,12})?$/', $value) !== 1 || abs((float) $value) > self::MAX_AMOUNT) {
            return null;
        }

        return number_format((float) $value, 6, '.', '');
    }

    /**
     * Étiquettes « clé=valeur;clé2=valeur2 » (aussi « : » et « | ») ou objet JSON, en JSON trié.
     */
    public static function parseTags(string $value): string
    {
        $value = trim($value);
        $tags = [];
        if (str_starts_with($value, '{')) {
            $decoded = json_decode($value, true, 2);
            foreach (is_array($decoded) ? $decoded : [] as $key => $tag) {
                if (is_scalar($tag)) {
                    $tags[(string) $key] = (string) $tag;
                }
            }
        } elseif ($value !== '') {
            foreach (preg_split('/[;|]/', $value) ?: [] as $pair) {
                $parts = preg_split('/[=:]/', $pair, 2) ?: [];
                if (trim($parts[0] ?? '') !== '') {
                    $tags[$parts[0]] = $parts[1] ?? '';
                }
            }
        }
        $clean = [];
        foreach ($tags as $key => $tag) {
            $key = self::clean((string) $key, self::MAX_TAG_LENGTH);
            if ($key !== '' && count($clean) < self::MAX_TAGS) {
                $clean[$key] = self::clean($tag, self::MAX_TAG_LENGTH);
            }
        }
        ksort($clean, SORT_STRING);

        return $clean === [] ? '' : (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $missing
     * @return array{rows: list<array<string, string>>, errors: list<array{line: int, code: string}>,
     *     rejected: int, fatal: ?string, missing: list<string>, format: string,
     *     variant: string}
     */
    private static function fatal(string $code, array $missing = []): array
    {
        return [
            'rows'     => [],
            'errors'   => [],
            'rejected' => 0,
            'fatal'    => $code,
            'missing'  => $missing,
            'format'   => self::FORMAT_CSV,
            'variant'  => '',
        ];
    }
}
