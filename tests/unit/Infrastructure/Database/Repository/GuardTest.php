<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Repository;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;

/**
 * Covers the checks applied before every write.
 */
final class GuardTest extends TestCase
{
    public function testAcceptsStoredIds(): void
    {
        self::assertSame('6b1354000a1b2c3d4e000001', Guard::objectId('6b1354000a1b2c3d4e000001'));
        self::assertNull(Guard::nullableObjectId(null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIds(): iterable
    {
        yield 'uppercase' => ['6B1354000A1B2C3D4E000001'];
        yield 'too short' => ['6b1354000a1b2c3d4e00000'];
        yield 'not hex' => ['6b1354000a1b2c3d4e00000g'];
        yield 'trailing newline' => ["6b1354000a1b2c3d4e000001\n"];
    }

    /**
     * @dataProvider invalidIds
     */
    public function testRejectsAnythingElse(string $value): void
    {
        $this->expectException(InvalidObjectId::class);

        Guard::nullableObjectId($value);
    }

    public function testEnumsAcceptOnlyTheirValues(): void
    {
        self::assertSame('post', Guard::oneOf('fk_type', 'post', ['post', 'comment']));
        self::assertNull(Guard::nullableOneOf('target_type', null, ['post']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid fk_type "Post"; expected one of post, comment.');
        Guard::oneOf('fk_type', 'Post', ['post', 'comment']);
    }
}
