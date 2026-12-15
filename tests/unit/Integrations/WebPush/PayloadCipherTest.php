<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PayloadCipher;

/**
 * RFC 8291 message encryption (aes128gcm, RFC 8188), checked against the example of RFC 8291 Appendix A.
 */
final class PayloadCipherTest extends TestCase
{
    public function testTheSharedSecretIsTheRfcsEcdhSecret(): void
    {
        $this->assertSame(
            WebPushVectors::ECDH,
            Base64Url::encode(P256::sharedSecret(
                WebPushVectors::raw(WebPushVectors::AS_PRIVATE),
                WebPushVectors::raw(WebPushVectors::AS_PUBLIC),
                WebPushVectors::raw(WebPushVectors::UA_PUBLIC)
            ))
        );
        // Both sides agree.
        $this->assertSame(
            WebPushVectors::ECDH,
            Base64Url::encode(P256::sharedSecret(
                WebPushVectors::raw(WebPushVectors::UA_PRIVATE),
                WebPushVectors::raw(WebPushVectors::UA_PUBLIC),
                WebPushVectors::raw(WebPushVectors::AS_PUBLIC)
            ))
        );
    }

    public function testTheKeysAreTheRfcsContentKeyAndNonce(): void
    {
        $keys = PayloadCipher::keys(
            WebPushVectors::raw(WebPushVectors::ECDH),
            WebPushVectors::raw(WebPushVectors::AUTH),
            WebPushVectors::raw(WebPushVectors::UA_PUBLIC),
            WebPushVectors::raw(WebPushVectors::AS_PUBLIC),
            WebPushVectors::raw(WebPushVectors::SALT)
        );

        $this->assertSame(WebPushVectors::CEK, Base64Url::encode($keys['cek']));
        $this->assertSame(WebPushVectors::NONCE, Base64Url::encode($keys['nonce']));
    }

    public function testTheRfcsExampleEncryptsToItsBody(): void
    {
        $cipher = new PayloadCipher(
            static fn (): array => [
                WebPushVectors::raw(WebPushVectors::AS_PRIVATE),
                WebPushVectors::raw(WebPushVectors::AS_PUBLIC),
            ],
            static fn (): string => WebPushVectors::raw(WebPushVectors::SALT)
        );

        $body = $cipher->encrypt(
            WebPushVectors::PLAINTEXT,
            WebPushVectors::raw(WebPushVectors::UA_PUBLIC),
            WebPushVectors::raw(WebPushVectors::AUTH)
        );

        $this->assertSame(WebPushVectors::BODY, Base64Url::encode($body));
    }

    public function testAFreshMessageOpensWithTheBrowsersKeysOnly(): void
    {
        [$uaPrivate, $uaPublic] = P256::generate();
        $auth = random_bytes(16);
        $message = (string) json_encode(['title' => 'Ana replied', 'body' => 'Hello']);

        $body = (new PayloadCipher())->encrypt($message, $uaPublic, $auth);

        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $this->assertSame(21 + 65 + strlen($message) + 1 + 16, strlen($body));
        $this->assertSame($message, WebPushVectors::decrypt($body, $uaPrivate, $uaPublic, $auth));
        $this->assertNull(WebPushVectors::decrypt($body, $uaPrivate, $uaPublic, random_bytes(16)));
        // A new ephemeral key and salt for every message.
        $again = (new PayloadCipher())->encrypt($message, $uaPublic, $auth);
        $this->assertNotSame(substr($body, 0, 86), substr($again, 0, 86));
    }

    public function testTheLongestMessageFitsOneRecordAndALongerOneIsRefused(): void
    {
        [, $uaPublic] = P256::generate();
        $auth = random_bytes(16);

        $body = (new PayloadCipher())->encrypt(str_repeat('a', PayloadCipher::MAX_PLAINTEXT), $uaPublic, $auth);
        $this->assertLessThanOrEqual(4096 - 16 + 86, strlen($body));

        $this->expectException(InvalidArgumentException::class);
        (new PayloadCipher())->encrypt(str_repeat('a', PayloadCipher::MAX_PLAINTEXT + 1), $uaPublic, $auth);
    }

    public function testKeysOfTheWrongSizeAreRefused(): void
    {
        [, $uaPublic] = P256::generate();

        $this->expectException(InvalidArgumentException::class);
        (new PayloadCipher())->encrypt('x', $uaPublic, random_bytes(15));
    }
}
