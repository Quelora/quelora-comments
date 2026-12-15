<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Identity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;

/**
 * Covers the strict base64url codec of the token parts.
 */
final class Base64UrlTest extends TestCase
{
    public function testRoundTripsBytesWithoutPadding(): void
    {
        foreach (['', 'a', 'ab', 'abc', "\xff\xfe\xfd\x00", random_bytes(64)] as $bytes) {
            $text = Base64Url::encode($bytes);
            self::assertStringNotContainsString('=', $text);
            self::assertStringNotContainsString('+', $text);
            self::assertStringNotContainsString('/', $text);
            if ('' !== $bytes) {
                self::assertSame($bytes, Base64Url::decode($text));
            }
        }
        self::assertSame('_-8', Base64Url::encode("\xff\xef"));
    }

    public function testRefusesEverySpellingButTheCanonicalOne(): void
    {
        self::assertSame('ab', Base64Url::decode('YWI'));
        self::assertNull(Base64Url::decode('YWI='), 'Padding');
        self::assertNull(Base64Url::decode('YW I'), 'Whitespace');
        self::assertNull(Base64Url::decode('+-8'), 'Standard alphabet');
        self::assertNull(Base64Url::decode('YR'), 'Unused bits set');
        self::assertNull(Base64Url::decode('Y'), 'Impossible length');
        self::assertNull(Base64Url::decode(''));
    }
}
