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

namespace GlpiPlugin\Finops\Aws;

/**
 * Client en lecture seule de l'API AWS Cost Explorer : seule l'opération GetCostAndUsage est
 * appelée, en POST signé SigV4, avec un nombre d'appels borné par lecture (chaque appel, page
 * comprise, est facturé par AWS).
 *
 * Sources officielles :
 * - adresse unique https://ce.us-east-1.amazonaws.com :
 *   https://docs.aws.amazon.com/cost-management/latest/userguide/ce-api.html et
 *   https://docs.aws.amazon.com/general/latest/gr/billing.html ;
 * - requête (Content-Type application/x-amz-json-1.1, X-Amz-Target
 *   AWSInsightsIndexService.GetCostAndUsage) :
 *   https://docs.aws.amazon.com/aws-cost-management/latest/APIReference/API_GetCostAndUsage.html ;
 * - nom de signature « ce » dans la région us-east-1 : métadonnées du modèle publié par AWS
 *   (signingName, targetPrefix),
 *   https://github.com/boto/botocore/blob/develop/botocore/data/ce/2017-10-25/service-2.json ;
 * - facturation par requête paginée :
 *   https://docs.aws.amazon.com/cost-management/latest/userguide/ce-api-best-practices.html.
 */
final class CostExplorerClient
{
    public const ENDPOINT = 'https://ce.us-east-1.amazonaws.com/';
    public const REGION = 'us-east-1';
    public const SERVICE = 'ce';
    public const TARGET = 'AWSInsightsIndexService.GetCostAndUsage';
    public const CONTENT_TYPE = 'application/x-amz-json-1.1';

    /** Identifiant de clé d'accès : 16 à 128 caractères [\w] (type AccessKey de l'API IAM). */
    public const ACCESS_KEY_PATTERN = '/^\w{16,128}$/';
    /** Clé secrète : aucun format publié ; caractères visibles seulement, longueur bornée. */
    public const SECRET_PATTERN = '/^[\x21-\x7E]{16,256}$/';

    private int $calls = 0;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly CeTransport $transport,
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly int $maxCalls,
        ?\Closure $clock = null
    ) {
        if (
            preg_match(self::ACCESS_KEY_PATTERN, $accessKeyId) !== 1
            || preg_match(self::SECRET_PATTERN, $secretAccessKey) !== 1
        ) {
            throw new AwsException(AwsException::R_KEYS);
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Appels déjà faits (donc facturés) par ce client. */
    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * Un appel GetCostAndUsage ; renvoie la réponse JSON décodée (objet).
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function getCostAndUsage(array $request): array
    {
        if ($this->calls >= $this->maxCalls) {
            throw new AwsException(AwsException::R_TOO_MUCH);
        }
        $this->calls++;
        $body = (string) json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'X-Amz-Target' => self::TARGET,
        ];
        $headers += SigV4::sign(
            'POST',
            self::ENDPOINT,
            $headers,
            $body,
            $this->accessKeyId,
            $this->secretAccessKey,
            self::REGION,
            self::SERVICE,
            ($this->clock)()
        );
        [$status, $answer] = $this->transport->post(self::ENDPOINT, $headers, $body);
        $decoded = self::decode($answer);
        if ($status < 200 || $status >= 300) {
            $type = is_array($decoded) ? AwsException::errorType((string) ($decoded['__type'] ?? '')) : '';
            throw AwsException::fromResponse($status, $type);
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new AwsException(AwsException::R_RESPONSE, 'HTTP ' . $status);
        }

        return $decoded;
    }

    private static function decode(string $body): mixed
    {
        try {
            return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
