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

namespace GlpiPlugin\Finops\Compat;

use GlpiPlugin\Finops\Menu;

/**
 * Point de passage des appels HTTP sortants du plugin (charte section 3), par le client du cœur
 * GLPI, donc avec son proxy et ses exclusions de proxy :
 * - GLPI 12 : Glpi\Toolbox\HttpClient, avec le contexte Menu::class (qu'un administrateur peut
 *   ajouter à GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS) ;
 * - GLPI 11 : méthode getGuzzleClient de Toolbox (Glpi\Toolbox\HttpClient n'y existe pas).
 *
 * Redirections jamais suivies ; délai total borné ; aucun en-tête de GLPI (session, cookie) transmis.
 * En GLPI 11, une adresse refusée par la liste d'adresses autorisées côté serveur de GLPI
 * (GLPI_SERVERSIDE_URL_ALLOWLIST, la même que pour les webhooks, flux RSS et calendriers externes
 * du cœur ; protocole et hôte, le port n'est pas contrôlé) n'est jamais appelée, avant toute
 * résolution DNS ; chaque transport du plugin
 * (Ovh\GuzzleTransport, Sangfor\GuzzleScpTransport) fait le même contrôle. GLPI 12 a retiré cette
 * liste au profit des contextes de réseaux privés de Glpi\Toolbox\HttpClient.
 * Version minimale du modèle : un plugin qui appelle des adresses saisies par un administrateur
 * reprend la version complète de GRC (contrôle des adresses internes, épinglage DNS).
 */
final class Http
{
    /** Contexte passé au client du cœur GLPI 12 (proxy et réseaux privés par contexte). */
    public const CONTEXT = Menu::class;

    /** Message de l'exception levée pour une adresse refusée par la liste de GLPI. */
    public const ERROR_URL_NOT_ALLOWED = 'url_not_allowed';

    /**
     * Message traduit d'une adresse refusée par la liste d'adresses autorisées côté serveur de GLPI.
     */
    public static function urlNotAllowedMessage(): string
    {
        return __(
            'GLPI refuses this address: its protocol or host does not match the server-side URL '
                . 'allowlist (GLPI_SERVERSIDE_URL_ALLOWLIST, config/local_define.php).',
            'finops'
        );
    }

    /**
     * Copie de l'adresse contrôlée par la liste de GLPI : schéma://hôte[/chemin][?requête], sans
     * port ni identifiants (crochets d'une adresse IPv6 conservés). La liste fait respecter le
     * protocole et l'hôte choisis par l'administrateur ; le port n'est pas contrôlé, pour ne pas
     * couper un connecteur configuré sur un port explicite. La requête part sur l'adresse complète.
     */
    public static function allowlistUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        return strtolower($parts['scheme']) . '://' . $parts['host'] . ($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Adresse acceptée par la liste d'adresses autorisées côté serveur de GLPI 11
     * (GLPI_SERVERSIDE_URL_ALLOWLIST, ou $allowlist pour les tests), protocole et hôte seulement
     * (allowlistUrl()). Toujours vrai en GLPI 12, qui n'a plus cette liste.
     *
     * @param list<string>|null $allowlist
     */
    public static function isAllowedByGlpi(string $url, ?array $allowlist = null): bool
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            return true;
        }
        $normalized = self::allowlistUrl($url);

        return $allowlist === null
            ? \Toolbox::isUrlSafe($normalized)
            : \Toolbox::isUrlSafe($normalized, $allowlist);
    }

    /**
     * Requête GET. Un code HTTP (2xx à 5xx) est renvoyé tel quel, jamais levé en exception ; un
     * échec réseau (nom inconnu, connexion refusée, délai dépassé) lève une exception.
     * Une adresse refusée par la liste de GLPI 11 lève une \RuntimeException de message
     * ERROR_URL_NOT_ALLOWED, sans aucun appel réseau.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>} en-têtes en minuscules
     */
    public static function get(string $url, array $headers = [], int $timeout = 10): array
    {
        if (!self::isAllowedByGlpi($url)) {
            throw new \RuntimeException(self::ERROR_URL_NOT_ALLOWED);
        }
        $timeout = max(1, $timeout);

        return class_exists(\Glpi\Toolbox\HttpClient::class)
            ? self::getWithGlpi12($url, $headers, $timeout)
            : self::getWithGlpi11($url, $headers, $timeout);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function getWithGlpi12(string $url, array $headers, int $timeout): array
    {
        $options = [
            'headers'       => $headers,
            'timeout'       => $timeout,
            'max_duration'  => $timeout,
            'max_redirects' => 0,
        ];
        try {
            $response = (new \Glpi\Toolbox\HttpClient(self::CONTEXT))->request('GET', $url, $options);
        } catch (\Throwable $e) {
            // Le client du cœur lève une exception pour toute réponse 3xx, 4xx ou 5xx, qui porte la
            // réponse (HttpExceptionInterface de Symfony) ; sans réponse, c'est un échec réseau.
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            if (!is_object($response) || !method_exists($response, 'getStatusCode')) {
                throw $e;
            }
        }
        $flat = [];
        foreach ($response->getHeaders(false) as $name => $values) {
            $flat[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return [
            'status'  => (int) $response->getStatusCode(),
            'body'    => (string) $response->getContent(false),
            'headers' => $flat,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function getWithGlpi11(string $url, array $headers, int $timeout): array
    {
        $response = \Toolbox::getGuzzleClient(['timeout' => $timeout, 'connect_timeout' => $timeout])
            ->request('GET', $url, [
                'headers'         => $headers,
                'timeout'         => $timeout,
                'allow_redirects' => false,
                'http_errors'     => false,
            ]);
        $flat = [];
        foreach ($response->getHeaders() as $name => $values) {
            $flat[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return [
            'status'  => $response->getStatusCode(),
            'body'    => (string) $response->getBody(),
            'headers' => $flat,
        ];
    }

    /**
     * Option « proxy » de Guzzle d'après la configuration de GLPI (même forme que
     * Toolbox::getGuzzleClient() du cœur), à ajouter aux options du client ; vide sans proxy configuré.
     *
     * Le schéma http:// désigne la connexion au proxy lui-même, comme dans le cœur GLPI : pour une
     * adresse https://, Guzzle ouvre un tunnel CONNECT et le TLS reste de bout en bout avec le
     * serveur distant, le proxy ne voit pas le contenu.
     *
     * @param array<string, mixed> $cfg $CFG_GLPI
     * @param (callable(string): string)|null $decrypt déchiffre le mot de passe du proxy (GLPIKey par
     *     défaut)
     * @return array{proxy?: string}
     */
    public static function proxyOption(array $cfg, ?callable $decrypt = null): array
    {
        if (empty($cfg['proxy_name'])) {
            return [];
        }
        $credentials = '';
        if (!empty($cfg['proxy_user'])) {
            $decrypt ??= static fn (string $secret): string => (string) (new \GLPIKey())->decrypt($secret);
            $password = (string) $decrypt((string) ($cfg['proxy_passwd'] ?? ''));
            $credentials = rawurlencode((string) $cfg['proxy_user']) . ':' . rawurlencode($password) . '@';
        }

        return ['proxy' => sprintf(
            'http://%s%s:%d', // NOSONAR : schéma de la connexion au proxy, HTTPS tunnelé par CONNECT
            $credentials,
            (string) $cfg['proxy_name'],
            (int) ($cfg['proxy_port'] ?? 0)
        )];
    }
}
