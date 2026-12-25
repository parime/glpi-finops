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

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Aws\SigV4;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Signature SigV4 vérifiée sur les vecteurs officiels de la suite de tests d'AWS
 * (https://github.com/awslabs/aws-c-auth/tree/main/tests/aws-signing-test-suite/v4, licence
 * Apache-2.0) : identifiants AKIDEXAMPLE et clé secrète d'exemple d'AWS, région us-east-1, service
 * « service », date 2015-08-30T12:36:00Z. Chaque cas reprend request.txt (méthode, adresse,
 * en-têtes, corps), header-canonical-request.txt et header-signature.txt du dossier du même nom.
 */
final class SigV4Test extends TestCase
{
    private const KEY = 'AKIDEXAMPLE';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY';
    private const TIME = 1440938160; // 2015-08-30T12:36:00Z
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /**
     * @return array<string, array{string, string, array<string, string>, string, string, string, string}>
     *     méthode, adresse, en-têtes, corps, jeton de session, requête canonique, signature.
     */
    public static function vectors(): array
    {
        $date = "x-amz-date:20150830T123600Z\n";

        return [
            'get-vanilla' => [
                'GET', 'https://example.amazonaws.com/', [], '', '',
                "GET\n/\n\nhost:example.amazonaws.com\n{$date}\nhost;x-amz-date\n" . self::EMPTY_HASH,
                '5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31',
            ],
            'post-vanilla' => [
                'POST', 'https://example.amazonaws.com/', [], '', '',
                "POST\n/\n\nhost:example.amazonaws.com\n{$date}\nhost;x-amz-date\n" . self::EMPTY_HASH,
                '5da7c1a2acd57cee7505fc6676e4e544621c30862966e37dddb68e92efbe5d6b',
            ],
            'get-vanilla-query-order-key-case' => [
                'GET', 'https://example.amazonaws.com/?Param2=value2&Param1=value1', [], '', '',
                "GET\n/\nParam1=value1&Param2=value2\nhost:example.amazonaws.com\n{$date}\nhost;x-amz-date\n"
                    . self::EMPTY_HASH,
                'b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500',
            ],
            'get-vanilla-query-unreserved' => [
                'GET',
                'https://example.amazonaws.com/?-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'
                    . '=-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz',
                [], '', '',
                "GET\n/\n-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz"
                    . "=-._~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz\n"
                    . "host:example.amazonaws.com\n{$date}\nhost;x-amz-date\n" . self::EMPTY_HASH,
                '9c3e54bfcdf0b19771a7f523ee5669cdf59bc7cc0884027167c21bb143a40197',
            ],
            'get-header-value-trim' => [
                'GET', 'https://example.amazonaws.com/', ['My-Header1' => ' value1', 'My-Header2' => ' "a   b   c"'],
                '', '',
                "GET\n/\n\nhost:example.amazonaws.com\nmy-header1:value1\nmy-header2:\"a b c\"\n{$date}\n"
                    . "host;my-header1;my-header2;x-amz-date\n" . self::EMPTY_HASH,
                'acc3ed3afb60bb290fc8d2dd0098b9911fcaa05412b367055dee359757a9c736',
            ],
            'post-header-key-sort' => [
                'POST', 'https://example.amazonaws.com/', ['My-Header1' => 'value1'], '', '',
                "POST\n/\n\nhost:example.amazonaws.com\nmy-header1:value1\n{$date}\nhost;my-header1;x-amz-date\n"
                    . self::EMPTY_HASH,
                'c5410059b04c1ee005303aed430f6e6645f61f4dc9e1461ec8f8916fdf18852c',
            ],
            'post-x-www-form-urlencoded' => [
                'POST', 'https://example.amazonaws.com/',
                [
                    'Content-Type'         => 'application/x-www-form-urlencoded',
                    'Content-Length'       => '13',
                    'X-Amz-Content-Sha256' => hash('sha256', 'Param1=value1'),
                ],
                'Param1=value1', '',
                "POST\n/\n\ncontent-length:13\ncontent-type:application/x-www-form-urlencoded\n"
                    . "host:example.amazonaws.com\n"
                    . "x-amz-content-sha256:9095672bbd1f56dfc5b65f3e153adc8731a4a654192329106275f4c7b24d0b6e\n"
                    . "{$date}\ncontent-length;content-type;host;x-amz-content-sha256;x-amz-date\n"
                    . '9095672bbd1f56dfc5b65f3e153adc8731a4a654192329106275f4c7b24d0b6e',
                'd3875051da38690788ef43de4db0d8f280229d82040bfac253562e56c3f20e0b',
            ],
            'get-vanilla-with-session-token' => [
                'GET', 'https://example.amazonaws.com/', [], '',
                '6e86291e8372ff2a2260956d9b8aae1d763fbf315fa00fa31553b73ebf194267',
                "GET\n/\n\nhost:example.amazonaws.com\n{$date}"
                    . "x-amz-security-token:6e86291e8372ff2a2260956d9b8aae1d763fbf315fa00fa31553b73ebf194267\n\n"
                    . "host;x-amz-date;x-amz-security-token\n" . self::EMPTY_HASH,
                '07ec1639c89043aa0e3e2de82b96708f198cceab042d4a97044c66dd9f74e7f8',
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('vectors')]
    public function testOfficialVector(
        string $method,
        string $url,
        array $headers,
        string $body,
        string $token,
        string $canonical,
        string $signature
    ): void {
        $added = SigV4::sign(
            $method,
            $url,
            $headers,
            $body,
            self::KEY,
            self::SECRET,
            'us-east-1',
            'service',
            self::TIME,
            $token
        );
        $this->assertSame('20150830T123600Z', $added['X-Amz-Date']);
        $signedNames = [];
        preg_match('/SignedHeaders=([^,]+),/', $added['Authorization'], $m);
        $signedNames = explode(';', $m[1] ?? '');
        $all = ['host' => 'example.amazonaws.com'];
        foreach ($headers + $added as $name => $value) {
            $all[strtolower($name)] = $value;
        }
        $signed = array_intersect_key($all, array_flip($signedNames));
        $parts = parse_url($url);
        [$computed] = SigV4::canonicalRequest(
            $method,
            (string) ($parts['path'] ?? '/'),
            (string) ($parts['query'] ?? ''),
            $signed,
            hash('sha256', $body)
        );
        $this->assertSame($canonical, $computed);
        $this->assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders='
                . $m[1] . ', Signature=' . $signature,
            $added['Authorization']
        );
        if ($token !== '') {
            $this->assertSame($token, $added['X-Amz-Security-Token']);
        }
    }

    /** Chaîne à signer du vecteur post-x-www-form-urlencoded (header-string-to-sign.txt). */
    public function testStringToSignOfTheOfficialVector(): void
    {
        $canonical = self::vectors()['post-x-www-form-urlencoded'][5];
        $this->assertSame(
            "AWS4-HMAC-SHA256\n20150830T123600Z\n20150830/us-east-1/service/aws4_request\n"
                . 'b1edd1d03544c25390e32085d55b57acc9a3961bb59415ff86c45c3d89d16cfb',
            SigV4::stringToSign(
                '20150830T123600Z',
                SigV4::scope('20150830T123600Z', 'us-east-1', 'service'),
                $canonical
            )
        );
    }

    public function testUriEncodeFollowsTheAwsRules(): void
    {
        $this->assertSame('a%20b%2Fc~d-e_f.g%2B', SigV4::uriEncode('a b/c~d-e_f.g+'));
        $this->assertSame('%C3%A9', SigV4::uriEncode('é'));
    }
}
