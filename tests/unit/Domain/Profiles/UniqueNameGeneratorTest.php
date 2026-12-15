<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;

/**
 * Covers the port of the original `generateUniqueName` (specs/data-model.md §4.3).
 */
final class UniqueNameGeneratorTest extends TestCase
{
    /**
     * Names the fake table holds.
     *
     * @var list<string>
     */
    private array $taken = [];

    /**
     * Values the fake random source returns, in order.
     *
     * @var list<int>
     */
    private array $randoms = [];

    /**
     * Every name checked, in order.
     *
     * @var list<string>
     */
    private array $checked = [];

    /**
     * Ranges the random source was asked for.
     *
     * @var list<array{int, int}>
     */
    private array $ranges = [];

    /**
     * @return iterable<string, array{string|null, string|null, string}>
     */
    public static function bases(): iterable
    {
        yield 'local part of the e-mail' => ['Nolan.Smith+news@example.org', 'Ignored', 'nolansmithnews'];
        yield 'the e-mail wins over the name' => ['ns@example.org', 'Nolan Smith', 'ns0'];
        yield 'name when the local part has no letter or digit' => ['..@example.org', 'Nolan Smith', 'nolansmith'];
        yield 'name when there is no e-mail' => [null, 'NolanSmith', 'nolansmith'];
        yield 'empty e-mail is skipped like null' => ['', 'Nolan', 'nolan'];
        yield 'accented letters are dropped, not transliterated' => [null, 'Jösé Müller', 'jsmller'];
        yield 'unicode lowercasing runs before the ASCII filter' => [null, "\u{212a}ELVIN", 'kelvin'];
        yield 'user when nothing is left' => [null, '漢字', 'user'];
        yield 'user without e-mail and name' => [null, null, 'user'];
        yield 'cut to 15 characters' => ['abcdefghijklmnopqrstuvwxyz@example.org', null, 'abcdefghijklmno'];
        yield 'padded to 3 characters with random digits' => ['a@example.org', null, 'a00'];
    }

    /**
     * @dataProvider bases
     */
    public function testBuildsTheBaseNameAsTheOriginal(?string $email, ?string $name, string $expected): void
    {
        $this->randoms = [0, 0];

        self::assertSame($expected, $this->generator()->generate($email, $name));
        self::assertSame([$expected], $this->checked, 'A free base is checked once and used.');
    }

    public function testPadsWithEachRandomDigit(): void
    {
        $this->randoms = [7, 3];

        self::assertSame('x73', $this->generator()->generate('x@example.org', null));
        self::assertSame([[0, 9], [0, 9]], $this->ranges);
    }

    public function testATakenNameGetsAFourDigitSuffixOnTheFirstElevenCharacters(): void
    {
        $this->taken = ['abcdefghijklmno'];
        $this->randoms = [4321];

        self::assertSame('abcdefghijk4321', $this->generator()->generate('abcdefghijklmnopq@example.org', null));
        self::assertSame([[1000, 9999]], $this->ranges);
    }

    public function testAShortTakenNameKeepsItsWholeBaseBeforeTheSuffix(): void
    {
        $this->taken = ['nolan', 'nolan1000'];
        $this->randoms = [1000, 9999];

        self::assertSame('nolan9999', $this->generator()->generate('nolan@example.org', null));
        self::assertSame(['nolan', 'nolan1000', 'nolan9999'], $this->checked);
    }

    public function testFallsBackToTheTimeAfterTenTakenSuffixes(): void
    {
        $this->taken = ['nolan', 'nolan1234'];
        $this->randoms = array_fill(0, 10, 1234);

        // 1796428812345 ms: `user` + the last 8 digits, unchecked, as in the original.
        self::assertSame('user28812345', $this->generator(1_796_428_812_345)->generate('nolan@example.org', null));
        self::assertCount(11, $this->checked);
    }

    private function generator(int $nowMs = 1_796_428_800_000): UniqueNameGenerator
    {
        return new UniqueNameGenerator(
            function (string $name): bool {
                $this->checked[] = $name;

                return in_array($name, $this->taken, true);
            },
            function (int $min, int $max): int {
                $this->ranges[] = [$min, $max];
                $value = array_shift($this->randoms);
                self::assertNotNull($value, 'The test supplies every random value.');

                return $value;
            },
            new FixedClock($nowMs)
        );
    }
}
