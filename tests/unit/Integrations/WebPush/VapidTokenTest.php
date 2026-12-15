<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\VapidToken;

/**
 * RFC 8292 VAPID: the `Authorization: vapid t=…, k=…` header and its ES256 JWT.
 */
final class VapidTokenTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testTheHeaderCarriesASignedTokenForTheEndpointsOriginAndThePublicKey(): void
    {
        [$private, $public] = P256::generate();
        $vapid = new VapidToken($private, $public, 'mailto:admin@example.org');

        $header = $vapid->header('https://fcm.googleapis.com/fcm/send/abc:def', self::NOW);

        $this->assertMatchesRegularExpression(
            '/^vapid t=([A-Za-z0-9_-]+\.){2}[A-Za-z0-9_-]+, k=[A-Za-z0-9_-]+$/D',
            $header
        );
        preg_match('/^vapid t=(\S+), k=(\S+)$/D', $header, $parts);
        $this->assertSame(Base64Url::encode($public), $parts[2]);
        [$head, $claims, $signature] = explode('.', $parts[1]);
        $this->assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode((string) Base64Url::decode($head), true));
        $this->assertSame(
            ['aud' => 'https://fcm.googleapis.com', 'exp' => self::NOW + 43_200, 'sub' => 'mailto:admin@example.org'],
            json_decode((string) Base64Url::decode($claims), true)
        );
        $raw = (string) Base64Url::decode($signature);
        $this->assertSame(64, strlen($raw));
        // The signature verifies with the public key, as the push service checks it (OpenSSL takes DER).
        $spki = (string) hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $public;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $this->assertSame(1, openssl_verify($head . '.' . $claims, P256::rawToDer($raw), $pem, OPENSSL_ALGO_SHA256));
    }

    public function testTheAudienceIsTheOriginWithAnUnusualPort(): void
    {
        $this->assertSame('https://push.example.com', VapidToken::audience('https://push.example.com/a/b?c=d'));
        $this->assertSame('https://push.example.com:8443', VapidToken::audience('https://push.example.com:8443/x'));
        $this->assertSame('https://updates.push.services.mozilla.com', VapidToken::audience(
            'https://updates.push.services.mozilla.com/wpush/v2/gAAAA'
        ));
    }
}
