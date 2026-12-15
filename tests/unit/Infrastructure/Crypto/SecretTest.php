<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Crypto;

use Error;
use LogicException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * Covers decision D46 at the value level: a secret only shows its plaintext through reveal().
 */
final class SecretTest extends TestCase
{
    private const PLAINTEXT = 'sk-live-very-secret';

    public function testRevealsThePlaintextOnlyWhenAsked(): void
    {
        self::assertSame(self::PLAINTEXT, Secret::of(self::PLAINTEXT)->reveal());
    }

    public function testMasksAStoredSecretAndShowsAnAbsentOneAsEmpty(): void
    {
        self::assertSame('********', Secret::of(self::PLAINTEXT)->masked());
        self::assertTrue(Secret::of(self::PLAINTEXT)->hasValue());
        self::assertSame('', Secret::none()->masked());
        self::assertFalse(Secret::none()->hasValue());
        self::assertFalse(Secret::of('')->hasValue());
    }

    public function testRecognizesTheMask(): void
    {
        self::assertTrue(Secret::isMask('********'));
        self::assertFalse(Secret::isMask('*******'));
        self::assertFalse(Secret::isMask(null));
    }

    public function testJsonEncodingGivesTheMask(): void
    {
        $json = (string) json_encode(['apiKey' => Secret::of(self::PLAINTEXT), 'none' => Secret::none()]);

        self::assertSame('{"apiKey":"********","none":""}', $json);
    }

    public function testDebugOutputDoesNotLeak(): void
    {
        $secret = Secret::of(self::PLAINTEXT);

        ob_start();
        var_dump($secret);
        $dumps = (string) ob_get_clean();
        $dumps .= print_r($secret, true);
        $dumps .= var_export($secret, true);
        $dumps .= print_r((array) $secret, true);
        $dumps .= print_r(get_object_vars($secret), true);

        self::assertStringNotContainsString(self::PLAINTEXT, $dumps);
    }

    public function testCannotBeSerialized(): void
    {
        $this->expectException(LogicException::class);
        serialize(Secret::of(self::PLAINTEXT));
    }

    public function testCannotBeCloned(): void
    {
        $this->expectException(LogicException::class);
        $secret = Secret::of(self::PLAINTEXT);
        $copy = clone $secret;
        self::assertSame($secret->reveal(), $copy->reveal());
    }

    public function testCannotBeUsedAsAString(): void
    {
        $this->expectException(Error::class);
        $secret = Secret::of(self::PLAINTEXT);
        // @phpstan-ignore-next-line Deliberately wrong: string conversion must fail loudly.
        self::assertNotSame(self::PLAINTEXT, 'Key: ' . $secret);
    }
}
