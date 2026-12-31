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

namespace GlpiPlugin\Finops\Gcp;

/**
 * Clé d'un compte de service de Google Cloud (fichier JSON téléchargé de la console) et assertion JWT
 * signée en RS256 par l'extension OpenSSL de PHP, sans bibliothèque ajoutée. Références :
 * - champs du fichier : https://docs.cloud.google.com/iam/docs/keys-create-delete
 * - en-tête, champs et signature du JWT :
 *   https://developers.google.com/identity/protocols/oauth2/service-account#authorizingrequests
 *
 * Seuls l'adresse du compte, la clé privée et son identifiant sont gardés. Les adresses du fichier
 * (token_uri, auth_uri...) sont ignorées : le jeton est toujours demandé à TOKEN_URL.
 */
final class ServiceAccountKey
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    /** Lecture seule, portée acceptée par jobs.query, jobs.getQueryResults et tables.get. */
    public const SCOPE = 'https://www.googleapis.com/auth/bigquery.readonly';
    /** Durée maximale d'une assertion d'après la documentation : une heure. */
    public const LIFETIME = 3600;
    public const MIN_BITS = 2048;
    private const MAX_LENGTH = 16384;
    private const EMAIL = '/^[a-z0-9][a-z0-9._-]*@[a-z0-9.-]*gserviceaccount\.com$/D';

    private function __construct(
        public readonly string $email,
        public readonly string $project,
        private readonly string $keyId,
        private readonly \OpenSSLAsymmetricKey $key,
        private readonly string $pem,
    ) {
    }

    /**
     * @throws GcpException R_KEY si le texte n'est pas la clé JSON d'un compte de service.
     */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        $data = strlen($json) <= self::MAX_LENGTH ? json_decode(trim($json), true, 4) : null;
        $field = static fn (string $name): string => is_array($data) && is_string($data[$name] ?? null)
            ? $data[$name]
            : '';
        $pem = $field('private_key');
        // Clé écrite en toutes lettres seulement : OpenSSL lirait aussi un chemin « file:// ».
        $key = str_starts_with($pem, '-----BEGIN ') ? openssl_pkey_get_private($pem) : false;
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (
            $key === false || $details === false || $field('type') !== 'service_account'
            || preg_match(self::EMAIL, $field('client_email')) !== 1
            || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < self::MIN_BITS
        ) {
            throw new GcpException(GcpException::R_KEY);
        }

        return new self($field('client_email'), $field('project_id'), $field('private_key_id'), $key, $pem);
    }

    /** Ce qui est chiffré et gardé : rien de plus que ce qui sert à signer. */
    public function toJson(): string
    {
        return (string) json_encode([
            'type'           => 'service_account',
            'project_id'     => $this->project,
            'private_key_id' => $this->keyId,
            'private_key'    => $this->pem,
            'client_email'   => $this->email,
        ], JSON_UNESCAPED_SLASHES);
    }

    /** Assertion JWT : base64url(en-tête).base64url(champs).base64url(signature RSA SHA-256). */
    public function assertion(int $now, string $scope = self::SCOPE): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT'] + ($this->keyId === '' ? [] : ['kid' => $this->keyId]);
        $claims = [
            'iss'   => $this->email,
            'scope' => $scope,
            'aud'   => self::TOKEN_URL,
            'exp'   => $now + self::LIFETIME,
            'iat'   => $now,
        ];
        $input = self::base64Url((string) json_encode($header, JSON_UNESCAPED_SLASHES)) . '.'
            . self::base64Url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign($input, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new GcpException(GcpException::R_KEY);
        }

        return $input . '.' . self::base64Url($signature);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
