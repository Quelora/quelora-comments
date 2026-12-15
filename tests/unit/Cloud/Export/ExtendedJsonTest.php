<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Export;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\ExtendedJson;
use stdClass;

/**
 * Canonical Extended JSON v2 values (specs/migration-format.md "Package layout"): numbers typed as the cloud's driver
 * types a JavaScript number, dates as milliseconds, objects kept as objects.
 */
final class ExtendedJsonTest extends TestCase
{
    public function testObjectIdsAreLowercaseHex(): void
    {
        $this->assertSame(['$oid' => '6b1354000a1b2c3d4e000001'], ExtendedJson::oid('6b1354000a1b2c3d4e000001'));
        $this->assertNull(ExtendedJson::oidOrNull(null));

        $this->expectException(InvalidArgumentException::class);
        ExtendedJson::oid('6B1354000A1B2C3D4E000001');
    }

    public function testDatesAreUtcMillisecondsAsNumberLong(): void
    {
        $this->assertSame(
            ['$date' => ['$numberLong' => '1796472000123']],
            ExtendedJson::date('2026-12-05 12:00:00.123')
        );
        $this->assertSame(['$date' => ['$numberLong' => '-1000']], ExtendedJson::date('1969-12-31 23:59:59.000'));
        $this->assertNull(ExtendedJson::dateOrNull(null));
    }

    /**
     * @return array<string, array{int|float|string, array<string, string>}>
     */
    public static function numbers(): array
    {
        return [
            'counter text' => ['12', ['$numberInt' => '12']],
            'negative counter' => ['-3', ['$numberInt' => '-3']],
            'zero double column' => ['0', ['$numberInt' => '0']],
            'integral double text' => ['2.0', ['$numberInt' => '2']],
            'fraction' => ['0.25', ['$numberDouble' => '0.25']],
            'php float' => [0.1, ['$numberDouble' => '0.1']],
            'int32 max' => [2147483647, ['$numberInt' => '2147483647']],
            'above int32' => [2147483648, ['$numberDouble' => '2147483648.0']],
            'below int32 text' => ['-2147483649', ['$numberDouble' => '-2147483649.0']],
            'huge text' => ['99999999999999999999', ['$numberDouble' => '1.0e+20']],
            'exponent' => ['1e3', ['$numberInt' => '1000']],
        ];
    }

    /**
     * @dataProvider numbers
     * @param array<string, string> $expected
     */
    public function testNumbersFollowTheJavaScriptDriverRule(int|float|string $value, array $expected): void
    {
        $this->assertSame($expected, ExtendedJson::number($value));
    }

    public function testSpecialDoublesUseTheSpecificationSpelling(): void
    {
        $this->assertSame(['$numberDouble' => 'NaN'], ExtendedJson::number(NAN));
        $this->assertSame(['$numberDouble' => 'Infinity'], ExtendedJson::number(INF));
        $this->assertSame(['$numberDouble' => '-Infinity'], ExtendedJson::number(-INF));
    }

    public function testNonNumericTextIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExtendedJson::number('twelve');
    }

    public function testMixedColumnsKeepObjectsAndTypeTheirNumbers(): void
    {
        $value = ExtendedJson::column('{"limits":{"comment_text":200,"ratio":0.5},"tags":["a",1],"empty":{},'
            . '"list":[],"flag":true,"none":null,"0":"zero"}');

        $this->assertInstanceOf(stdClass::class, $value);
        $this->assertSame(
            '{"limits":{"comment_text":{"$numberInt":"200"},"ratio":{"$numberDouble":"0.5"}},'
            . '"tags":["a",{"$numberInt":"1"}],"empty":{},"list":[],"flag":true,"none":null,"0":"zero"}',
            json_encode($value)
        );
        $this->assertNull(ExtendedJson::column(null));
    }

    public function testALineIsCompactUtf8WithItsBreak(): void
    {
        $line = ExtendedJson::line(['text' => 'Ñandú / "quoted" 🦜', 'n' => ExtendedJson::number(1)]);

        $this->assertSame('{"text":"Ñandú / \"quoted\" 🦜","n":{"$numberInt":"1"}}' . "\n", $line);
    }

    public function testBooleansFromTinyInts(): void
    {
        $this->assertTrue(ExtendedJson::bool('1'));
        $this->assertFalse(ExtendedJson::bool('0'));
    }
}
