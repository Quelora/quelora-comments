<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Repository;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\Row;
use UnexpectedValueException;

/**
 * Covers typed reads of wpdb rows and the exact text written to `double` columns.
 */
final class RowTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const ROW = [
        'name' => 'abc',
        'nothing' => null,
        'count' => '-3',
        'flag' => '0',
        'other_flag' => '1',
        'score' => '0.25',
        'config' => '{"a":{"b":[1,2]}}',
        'scalar_json' => '"text"',
    ];

    public function testReadsTypedValues(): void
    {
        self::assertSame('abc', Row::string(self::ROW, 'name'));
        self::assertNull(Row::nullableString(self::ROW, 'nothing'));
        self::assertSame(-3, Row::int(self::ROW, 'count'));
        self::assertNull(Row::nullableInt(self::ROW, 'nothing'));
        self::assertFalse(Row::bool(self::ROW, 'flag'));
        self::assertTrue(Row::bool(self::ROW, 'other_flag'));
        self::assertSame(0.25, Row::float(self::ROW, 'score'));
        self::assertSame(['a' => ['b' => [1, 2]]], Row::json(self::ROW, 'config'));
        self::assertNull(Row::json(self::ROW, 'nothing'));
        self::assertNull(Row::json(self::ROW, 'scalar_json'));
    }

    public function testANullWhereAValueIsRequiredIsAnError(): void
    {
        $this->expectException(UnexpectedValueException::class);

        Row::string(self::ROW, 'nothing');
    }

    public function testAMissingColumnIsAnError(): void
    {
        $this->expectException(UnexpectedValueException::class);

        Row::nullableString(self::ROW, 'missing');
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function doubles(): iterable
    {
        yield 'small ranking score keeps its digits' => [1.5e-7, '1.5E-7'];
        yield 'shortest round trip' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'integral' => [3.0, '3.0'];
        yield 'negative' => [-0.5, '-0.5'];
    }

    /**
     * @dataProvider doubles
     */
    public function testWritesDoublesExactly(float $value, string $text): void
    {
        self::assertSame($text, Repository::decimal($value));
        self::assertSame($value, (float) $text);
    }

    public function testRefusesNonFiniteDoubles(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Repository::decimal(NAN);
    }
}
