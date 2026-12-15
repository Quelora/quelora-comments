<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\WebPush\P256;

/**
 * P-256 keys, ECDH and ES256 signatures with OpenSSL.
 */
final class P256Test extends TestCase
{
    public function testAGeneratedKeyPairHasTheRawSizesAndSigns(): void
    {
        [$private, $public] = P256::generate();

        $this->assertSame(P256::SCALAR_BYTES, strlen($private));
        $this->assertSame(P256::PUBLIC_KEY_BYTES, strlen($public));
        $this->assertSame("\x04", $public[0]);
        $this->assertTrue(P256::isPublicKey($public));

        $signature = P256::sign('header.claims', $private, $public);
        $this->assertSame(64, strlen($signature));
        $this->assertTrue(P256::verify('header.claims', $signature, $public));
        $this->assertFalse(P256::verify('header.claimz', $signature, $public));
        [, $other] = P256::generate();
        $this->assertFalse(P256::verify('header.claims', $signature, $other));
    }

    public function testTheRfcKeysAreAPair(): void
    {
        $signature = P256::sign(
            'data',
            WebPushVectors::raw(WebPushVectors::AS_PRIVATE),
            WebPushVectors::raw(WebPushVectors::AS_PUBLIC)
        );

        $this->assertTrue(P256::verify('data', $signature, WebPushVectors::raw(WebPushVectors::AS_PUBLIC)));
    }

    public function testThePublicKeyIsDerivedFromThePrivateScalar(): void
    {
        [$private, $public] = P256::generate();
        [, $other] = P256::generate();

        $this->assertSame($public, P256::publicKeyOf($private));
        $this->assertNotSame($other, P256::publicKeyOf($private));
        $this->assertSame(
            WebPushVectors::raw(WebPushVectors::AS_PUBLIC),
            P256::publicKeyOf(WebPushVectors::raw(WebPushVectors::AS_PRIVATE))
        );
    }

    public function testAPrivateScalarIsThirtyTwoBytesFromOneToTheOrderLessOne(): void
    {
        $order = (string) hex2bin('ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551');
        $orderLessOne = substr($order, 0, 31) . chr(ord($order[31]) - 1);
        $one = str_repeat("\x00", 31) . "\x01";

        $this->assertTrue(P256::isPrivateKey($one));
        $this->assertTrue(P256::isPrivateKey($orderLessOne));
        $this->assertNotNull(P256::publicKeyOf($orderLessOne));
        $refused = ['zero' => str_repeat("\x00", 32), 'n' => $order, 'max' => str_repeat("\xff", 32)];
        foreach ($refused as $name => $scalar) {
            $this->assertFalse(P256::isPrivateKey($scalar), $name);
            $this->assertNull(P256::publicKeyOf($scalar), $name);
        }
        foreach ([31, 33, 0] as $length) {
            $this->assertFalse(P256::isPrivateKey(str_repeat("\x01", $length)), (string) $length);
        }
    }

    public function testPointsOffTheCurveOrOfAnotherShapeAreNotKeys(): void
    {
        $public = WebPushVectors::raw(WebPushVectors::UA_PUBLIC);
        $offCurve = substr($public, 0, 64) . chr(ord($public[64]) ^ 1);

        $this->assertFalse(P256::isPublicKey($offCurve));
        $this->assertFalse(P256::isPublicKey("\x02" . substr($public, 1, 32)));
        $this->assertFalse(P256::isPublicKey(substr($public, 0, 64)));
        $this->assertFalse(P256::isPublicKey(''));
    }

    public function testSignaturesConvertBetweenDerAndRaw(): void
    {
        $raw = "\x00" . str_repeat("\x01", 31) . "\x80" . str_repeat("\x02", 31);

        $der = P256::rawToDer($raw);

        $this->assertSame("\x30", $der[0]);
        $this->assertSame($raw, P256::derToRaw($der));
        $this->assertNull(P256::derToRaw('not der'));
    }
}
