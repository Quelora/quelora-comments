<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\Input;

/**
 * Covers input reading as the original's controllers saw it (specs/public-api.md §2.9, §4.1).
 */
final class InputTest extends TestCase
{
    public function testIdsAre24HexCharactersOfEitherCaseReturnedInLowercase(): void
    {
        self::assertSame('65f0a1b2c3d4e5f6a7b8c9d0', Input::objectId('65f0a1b2c3d4e5f6a7b8c9d0'));
        self::assertSame('65f0a1b2c3d4e5f6a7b8c9d0', Input::objectId('65F0A1B2C3D4E5F6A7B8C9D0'));
        $invalid = [
            '',
            'not-an-entity',
            '65f0a1b2c3d4e5f6a7b8c9d',
            '65f0a1b2c3d4e5f6a7b8c9d0a',
            "65f0a1b2c3d4e5f6a7b8c9d0\n",
            'g5f0a1b2c3d4e5f6a7b8c9d0',
            null,
            12,
            ['65f0a1b2c3d4e5f6a7b8c9d0'],
        ];
        foreach ($invalid as $value) {
            self::assertNull(Input::objectId($value), var_export($value, true));
        }
    }

    public function testAnInvalidCursorMeansTheFirstPage(): void
    {
        self::assertSame('65f0a1b2c3d4e5f6a7b8c9d0', Input::cursor('65f0a1b2c3d4e5f6a7b8c9d0'));
        self::assertNull(Input::cursor('garbage'));
        self::assertNull(Input::cursor(null));
    }

    public function testOnlyTheExactStringTrueTurnsAFlagOn(): void
    {
        self::assertTrue(Input::flag('true'));
        foreach (['TRUE', 'True', '1', 'yes', true, 1, null, ''] as $value) {
            self::assertFalse(Input::flag($value), var_export($value, true));
        }
    }

    public function testTextIsAStringOnly(): void
    {
        self::assertSame('a', Input::text('a'));
        self::assertSame('', Input::text(''));
        self::assertNull(Input::text(['a', 'b']));
        self::assertNull(Input::text(1));
    }
}
