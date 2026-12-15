<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Text;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Text\JsDate;

/**
 * Covers the approximation of `Date.parse`; every expectation was checked against Node.js 22.
 */
final class JsDateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function values(): iterable
    {
        yield 'default of the config' => ['2100-12-31T23:59:59Z', true];
        yield 'date only' => ['2100-12-31', true];
        yield 'nanoseconds and offset' => ['2100-12-31T23:59:59.123456789+02:00', true];
        yield 'offset without colon, no seconds' => ['2100-12-31T23:59+0200', true];
        yield 'day 30 of February rolls over' => ['2024-02-30', true];
        yield 'hour 24' => ['2024-01-01T24:00', true];
        yield 'RFC 2822' => ['Tue, 1 Jul 2003 10:52:37 +0200', true];
        yield 'RFC 2822 in GMT without weekday' => ['1 Jul 2003 10:52:37 GMT', true];
        yield 'month 13' => ['2024-13-01', false];
        yield 'month 0' => ['2024-00-10', false];
        yield 'day 0' => ['2024-01-00', false];
        yield 'day 32' => ['2024-01-32', false];
        yield 'hour 25' => ['2024-01-01T25:00', false];
        yield 'second 60' => ['2024-01-01T10:00:60', false];
        yield 'hour without minutes' => ['2024-01-01T10', false];
        yield 'empty' => ['', false];
        yield 'text' => ['garbage', false];
    }

    /**
     * @dataProvider values
     */
    public function testMatchesDateParse(string $value, bool $parses): void
    {
        self::assertSame($parses, JsDate::parses($value));
    }
}
