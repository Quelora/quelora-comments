<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PayloadCipher;
use RuntimeException;

/**
 * The example of RFC 8291 Appendix A (base64url, as the RFC prints it), and the browser's side of a push message:
 * decrypting a body as the user agent would, to check what the site sends.
 */
final class WebPushVectors
{
    public const PLAINTEXT = 'When I grow up, I want to be a watermelon';
    public const AS_PRIVATE = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';
    public const AS_PUBLIC = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl'
        . '7A8';
    public const UA_PRIVATE = 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94';
    public const UA_PUBLIC = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
    public const SALT = 'DGv6ra1nlYgDCS1FRnbzlw';
    public const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';
    public const ECDH = 'kyrL1jIIOHEzg3sM2ZWRHDRB62YACZhhSlknJ672kSs';
    public const CEK = 'oIhVW04MRdy2XN9CiKLxTg';
    public const NONCE = '4h_95klXJ5E_qnoN';
    public const BODY = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocIn'
        . 'mYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Q'
        . 'ulcy4a-fN';

    /**
     * Raw bytes of a vector.
     */
    public static function raw(string $base64url): string
    {
        $raw = Base64Url::decode($base64url);
        if (null === $raw) {
            throw new RuntimeException('Bad vector.');
        }

        return $raw;
    }

    /**
     * Decrypts an aes128gcm body (one record) as the user agent whose keys are given; null when it does not open.
     */
    public static function decrypt(string $body, string $uaPrivate, string $uaPublic, string $auth): ?string
    {
        $salt = substr($body, 0, 16);
        $idLength = ord($body[20]);
        $asPublic = substr($body, 21, $idLength);
        $record = substr($body, 21 + $idLength);
        $secret = P256::sharedSecret($uaPrivate, $uaPublic, $asPublic);
        $keys = PayloadCipher::keys($secret, $auth, $uaPublic, $asPublic, $salt);
        $plain = openssl_decrypt(
            substr($record, 0, -16),
            'aes-128-gcm',
            $keys['cek'],
            OPENSSL_RAW_DATA,
            $keys['nonce'],
            substr($record, -16)
        );
        if (false === $plain || "\x02" !== substr($plain, -1)) {
            return null;
        }

        return substr($plain, 0, -1);
    }
}
