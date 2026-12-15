<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Http\TransportCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The transport wrapper of the cloud's client sub-objects (specs/cloud-mode.md §3.1 item 5): AES-256-CBC keyed with
 * `sha256(cid)`, as `ref/quelora-common/utils/cipher.js` writes it.
 */
final class TransportCipherTest extends TestCase
{
    private const CID = 'QU-TESTCID1-ABCDE';

    /**
     * `encryptJSON({moderation: {enabled: true, apiKey: "synthetic-provider-key"}, language: {default: "en"},
     * "ñ": "ü"}, generateKeyFromString("QU-TESTCID1-ABCDE"))`, run with the reference `cipher.js`.
     */
    private const REFERENCE = 'db24b4aa494602a1c090d2ab346dd2e4:'
        . 'fe687ec0877164dc0b3120adcead70a9b89e10959c0cfe5a8238306f52e1e8556314d7719522257cc24cb2c07380a3b2019462055d8a'
        . 'ce00f4a05f25e2bd10b25d5eb414cd08f643d1a1d8dd18030280281e44968c03f84863aabc844a927f63ac246b49d29c0ac19661aa76'
        . '358f6f80';

    public function testAReferenceWrapperIsRemoved(): void
    {
        self::assertSame(
            [
                'moderation' => ['enabled' => true, 'apiKey' => 'synthetic-provider-key'],
                'language' => ['default' => 'en'],
                'ñ' => 'ü',
            ],
            TransportCipher::unwrap(self::REFERENCE, self::CID)
        );
    }

    public function testAWrapperOfAnotherCidIsRefused(): void
    {
        $this->expectException(UndecryptableSecret::class);

        TransportCipher::unwrap(self::REFERENCE, 'QU-OTHERCID-XXXXX');
    }

    public function testWrapAndUnwrapAreInverse(): void
    {
        $value = ['a' => ['b' => [1, 2]], 'c' => 'd'];

        self::assertSame($value, TransportCipher::unwrap(TransportCipher::wrap($value, self::CID), self::CID));
    }

    public function testTextThatIsNotAWrapperIsRefused(): void
    {
        $this->expectException(UndecryptableSecret::class);

        TransportCipher::unwrap('not-a-wrapper', self::CID);
    }
}
