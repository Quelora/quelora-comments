<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Identity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\BearerToken;

/**
 * Covers how the token is read from the `Authorization` header (the original `authMiddleware` rules).
 */
final class BearerTokenTest extends TestCase
{
    public function testReadsTheTokenAfterTheBearerPrefix(): void
    {
        self::assertSame('a.b.c', BearerToken::fromHeader('Bearer a.b.c'));
        self::assertSame('a.b.c', BearerToken::fromHeader('Bearer a.b.c extra'));
        self::assertTrue(BearerToken::present('Bearer a.b.c'));
    }

    public function testAHeaderWithoutTheBearerFormIsMissing(): void
    {
        foreach ([null, '', 'bearer a.b.c', 'Basic dXNlcjpwYXNz', 'Bearer'] as $header) {
            self::assertFalse(BearerToken::present($header));
            self::assertNull(BearerToken::fromHeader($header));
        }
    }

    public function testPlaceholderTokensAreNoToken(): void
    {
        foreach (['Bearer ', 'Bearer null', 'Bearer undefined', 'Bearer  '] as $header) {
            self::assertTrue(BearerToken::present($header), $header);
            self::assertNull(BearerToken::fromHeader($header), $header);
        }
    }
}
