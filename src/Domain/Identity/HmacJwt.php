<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use InvalidArgumentException;
use JsonException;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * Compact JSON Web Tokens signed with HMAC-SHA256, in the format of the original plugin's `generate_sso_token()`
 * (specs/public-api.md §7, "Session token contract"): header `{"alg":"HS256","typ":"JWT"}`, JSON with unescaped
 * slashes and Unicode, three base64url parts without padding.
 *
 * Decoding trusts nothing before the signature is checked, and the algorithm is pinned: the header's `alg` must be
 * exactly `HS256`, so neither `none` nor an asymmetric algorithm can make a forged token pass.
 */
final class HmacJwt
{
    public const ALGORITHM = 'HS256';

    /**
     * Longest token accepted. Issued tokens are well under 1 KiB; the bound keeps a hostile header from costing more
     * than one cheap length check.
     */
    private const MAX_LENGTH = 4096;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * Signs the claims.
     *
     * @param array<string, mixed>  $claims The payload; encodable as JSON.
     * @param array<string, string> $header Header members added after `alg` and `typ`, such as the `kid` of a cloud
     *                                      site key (specs/cloud-mode.md §4.2); they cannot replace those two.
     * @throws InvalidArgumentException When the secret is empty.
     * @throws JsonException            When a claim cannot be encoded.
     */
    public static function encode(array $claims, Secret $secret, array $header = []): string
    {
        if (!$secret->hasValue()) {
            throw new InvalidArgumentException('A token is never signed with an empty secret.');
        }
        $header = Base64Url::encode(
            json_encode(['alg' => self::ALGORITHM, 'typ' => 'JWT'] + $header, self::JSON_FLAGS)
        );
        $payload = Base64Url::encode(json_encode((object) $claims, self::JSON_FLAGS));

        return $header . '.' . $payload . '.' . Base64Url::encode(self::signature($header . '.' . $payload, $secret));
    }

    /**
     * The claims of a token whose header and signature are valid. Claim values are not checked here.
     *
     * @return array<string, mixed>
     * @throws InvalidToken When the token is malformed, uses another algorithm or carries a wrong signature, and
     *                      always when the secret is empty.
     */
    public static function decode(string $token, Secret $secret): array
    {
        if (!$secret->hasValue()) {
            // An empty key would make every signature computable by anyone.
            throw InvalidToken::badSignature();
        }
        if (strlen($token) > self::MAX_LENGTH || 2 !== substr_count($token, '.')) {
            throw InvalidToken::malformed();
        }
        [$headerPart, $payloadPart, $signaturePart] = explode('.', $token);

        $header = self::object(Base64Url::decode($headerPart));
        if (!array_key_exists('alg', $header) || self::ALGORITHM !== $header['alg']) {
            throw InvalidToken::unsupportedAlgorithm();
        }

        $signature = Base64Url::decode($signaturePart);
        $expected = self::signature($headerPart . '.' . $payloadPart, $secret);
        if (null === $signature || !hash_equals($expected, $signature)) {
            throw InvalidToken::badSignature();
        }

        return self::object(Base64Url::decode($payloadPart));
    }

    private static function signature(string $signingInput, Secret $secret): string
    {
        return hash_hmac('sha256', $signingInput, $secret->reveal(), true);
    }

    /**
     * The members of a decoded JSON object part.
     *
     * @return array<string, mixed>
     * @throws InvalidToken When the part is not base64url JSON text of an object.
     */
    private static function object(?string $json): array
    {
        if (null === $json) {
            throw InvalidToken::malformed();
        }
        try {
            $value = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidToken::malformed();
        }
        if (!is_object($value)) {
            throw InvalidToken::malformed();
        }

        /** @var array<string, mixed> */
        return get_object_vars($value);
    }
}
