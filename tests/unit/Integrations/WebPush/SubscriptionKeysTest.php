<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\WebPush\SubscriptionKeys;

/**
 * A subscription's `keys`: the browser's P-256 public key and its 16-byte secret, in base64 (the widget's `btoa`) or
 * base64url (`PushSubscription.toJSON()`).
 */
final class SubscriptionKeysTest extends TestCase
{
    public function testBothBase64AlphabetsAreRead(): void
    {
        $public = WebPushVectors::raw(WebPushVectors::UA_PUBLIC);
        $auth = WebPushVectors::raw(WebPushVectors::AUTH);

        $url = SubscriptionKeys::from(WebPushVectors::UA_PUBLIC, WebPushVectors::AUTH);
        $standard = SubscriptionKeys::from(base64_encode($public), base64_encode($auth));

        $this->assertNotNull($url);
        $this->assertNotNull($standard);
        $this->assertSame($public, $url->p256dh);
        $this->assertSame($auth, $url->auth);
        $this->assertSame($public, $standard->p256dh);
        $this->assertSame($auth, $standard->auth);
    }

    public function testKeysOfTheWrongSizeOrNotOnTheCurveAreRefused(): void
    {
        $public = WebPushVectors::raw(WebPushVectors::UA_PUBLIC);

        $this->assertNull(SubscriptionKeys::from(WebPushVectors::UA_PUBLIC, base64_encode(random_bytes(12))));
        $this->assertNull(SubscriptionKeys::from(base64_encode(substr($public, 0, 33)), WebPushVectors::AUTH));
        $this->assertNull(SubscriptionKeys::from(
            base64_encode(substr($public, 0, 64) . chr(ord($public[64]) ^ 1)),
            WebPushVectors::AUTH
        ));
        $this->assertNull(SubscriptionKeys::from('not base64!', WebPushVectors::AUTH));
        $this->assertNull(SubscriptionKeys::from(['p'], WebPushVectors::AUTH));
        $this->assertNull(SubscriptionKeys::from(WebPushVectors::UA_PUBLIC, null));
        $this->assertNull(SubscriptionKeys::from(str_repeat('A', 300), WebPushVectors::AUTH));
    }
}
