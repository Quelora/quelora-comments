<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Id;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;
use Quelora\Comments\Infrastructure\Id\ObjectId;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Covers the ObjectId layout with the test vectors of specs/identifiers.md, and uniqueness and ordering.
 */
final class ObjectIdGeneratorTest extends TestCase
{
    private const RANDOM = "\x0a\x1b\x2c\x3d\x4e";

    /**
     * @return iterable<string, array{int, int, string}> Timestamp, counter of the id, expected id.
     */
    public static function specVectors(): iterable
    {
        yield 'first counter value' => [1796428800, 1, '6b1354000a1b2c3d4e000001'];
        yield 'largest counter value' => [1796428800, 0xFFFFFF, '6b1354000a1b2c3d4effffff'];
        yield 'counter zero' => [1796428801, 0, '6b1354010a1b2c3d4e000000'];
    }

    /**
     * @dataProvider specVectors
     */
    public function testReproducesTheSpecVectors(int $timestamp, int $counter, string $expected): void
    {
        // The generator increments before use, so start one below the wanted counter (wrapping below zero).
        $generator = new ObjectIdGenerator(static fn (): int => $timestamp, self::RANDOM, ($counter - 1) & 0xFFFFFF);

        self::assertSame($expected, $generator->generate());
    }

    public function testCounterWrapsAfterItsLargestValue(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 1796428800, self::RANDOM, 0xFFFFFE);

        self::assertSame('6b1354000a1b2c3d4effffff', $generator->generate());
        self::assertSame('6b1354000a1b2c3d4e000000', $generator->generate());
    }

    public function testIdsOfOneSecondAreUniqueAndIncreasingUntilTheCounterWraps(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 1796428800, self::RANDOM, 0);

        $previous = '';
        $seen = [];
        for ($i = 0; $i < 100000; ++$i) {
            $id = $generator->generate();
            self::assertGreaterThan($previous, $id);
            $seen[$id] = true;
            $previous = $id;
        }

        self::assertCount(100000, $seen);
    }

    public function testIdsStayUniqueAcrossACounterWrap(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 1796428800, self::RANDOM, 0xFFFFFF - 50000);

        $seen = [];
        for ($i = 0; $i < 100000; ++$i) {
            $seen[$generator->generate()] = true;
        }

        self::assertCount(100000, $seen);
    }

    public function testLaterSecondsSortAfterEarlierOnes(): void
    {
        $now = 1796428800;
        // Start just before a wrap: ordering across seconds must not depend on the counter.
        $generator = new ObjectIdGenerator(static function () use (&$now): int {
            return $now;
        }, self::RANDOM, 0xFFFFFF);

        $first = $generator->generate();
        ++$now;
        $second = $generator->generate();

        self::assertGreaterThan($first, $second);
    }

    public function testSystemGeneratorProducesValidIdsWithTheCurrentTime(): void
    {
        $before = time();
        $id = ObjectIdGenerator::fromSystem()->generate();
        $after = time();

        self::assertTrue(ObjectId::isValid($id));
        self::assertGreaterThanOrEqual($before, ObjectId::timestamp($id));
        self::assertLessThanOrEqual($after, ObjectId::timestamp($id));
    }

    public function testRejectsARandomPartOfTheWrongLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ObjectIdGenerator(static fn (): int => 0, "\x00\x01", 0);
    }

    public function testRejectsACounterOutOfRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ObjectIdGenerator(static fn (): int => 0, self::RANDOM, 0x1000000);
    }

    public function testRejectsATimestampThatDoesNotFitInFourBytes(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 0x100000000, self::RANDOM, 0);

        $this->expectException(InvalidArgumentException::class);
        $generator->generate();
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function candidates(): iterable
    {
        yield 'valid' => ['6b1354000a1b2c3d4e000001', true];
        yield 'uppercase' => ['6B1354000A1B2C3D4E000001', false];
        yield 'too short' => ['6b1354000a1b2c3d4e00000', false];
        yield 'too long' => ['6b1354000a1b2c3d4e0000011', false];
        yield 'not hex' => ['6b1354000a1b2c3d4e00000g', false];
        yield 'trailing newline' => ["6b1354000a1b2c3d4e000001\n", false];
        yield 'integer' => [123, false];
        yield 'null' => [null, false];
        yield 'array' => [['6b1354000a1b2c3d4e000001'], false];
    }

    /**
     * @dataProvider candidates
     */
    public function testValidatesIds(mixed $value, bool $valid): void
    {
        self::assertSame($valid, ObjectId::isValid($value));
    }

    public function testAnIdAtAGivenTimeCarriesThatTimeAndSharesTheCounter(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 1796428801, self::RANDOM, 0);

        self::assertSame('6b1354000a1b2c3d4e000001', $generator->generateAt(1796428800));
        self::assertSame('6b1354010a1b2c3d4e000002', $generator->generate());
    }

    public function testRefusesATimeOutsideFourBytes(): void
    {
        $generator = new ObjectIdGenerator(static fn (): int => 1796428800, self::RANDOM, 0);

        $this->expectException(InvalidArgumentException::class);
        $generator->generateAt(-1);
    }

    public function testReadsTheTimestamp(): void
    {
        self::assertSame(1796428801, ObjectId::timestamp('6b1354010a1b2c3d4e000000'));
    }

    public function testRefusesTheTimestampOfAnInvalidId(): void
    {
        $this->expectException(InvalidObjectId::class);
        ObjectId::timestamp('not-an-id');
    }
}
