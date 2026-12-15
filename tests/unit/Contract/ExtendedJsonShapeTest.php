<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Tests\Contract\Harness\ExtendedJsonShape;
use UnexpectedValueException;

/**
 * The strict canonical Extended JSON reader of the export round trip: it accepts what `bson`'s EJSON.parse(…,
 * { relaxed: false }) types, and refuses the relaxed forms a canonical package must not hold.
 */
final class ExtendedJsonShapeTest extends TestCase
{
    public function testTypesEveryCanonicalValueAndListsItsPaths(): void
    {
        $line = '{"_id":{"$oid":"6a0000000000000000000a01"},"n":{"$numberInt":"-2147483648"},'
            . '"d":{"$numberDouble":"0.75"},"l":{"$numberLong":"9007199254740993"},"nan":{"$numberDouble":"NaN"},'
            . '"at":{"$date":{"$numberLong":"1767323045678"}},"s":"text","b":true,"z":null,'
            . '"o":{"inner":{"$oid":"6a0000000000000000000a02"}},"a":[{"x":"y"}],"m":{"any":1}}';

        $shape = ExtendedJsonShape::of($line, ['m']);

        $this->assertSame([
            '_id' => ['objectId'],
            'a' => ['array'],
            'a[]' => ['object'],
            'a[].x' => ['string'],
            'at' => ['date'],
            'b' => ['bool'],
            'd' => ['double'],
            'l' => ['long'],
            'm' => ['object'],
            'n' => ['int'],
            'nan' => ['double'],
            'o' => ['object'],
            'o.inner' => ['objectId'],
            's' => ['string'],
            'z' => ['null'],
        ], $shape['fields']);
        $this->assertSame(
            ['_id', 'a', 'at', 'b', 'd', 'l', 'm', 'n', 'nan', 'o', 'o.inner', 's', 'z'],
            $shape['seen'],
            'Paths inside arrays are not "always" candidates; a Mixed field is not descended.'
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notCanonical(): array
    {
        return [
            'bare integer' => ['{"n":1}'],
            'bare double' => ['{"n":1.5}'],
            'relaxed date' => ['{"at":{"$date":"2026-01-02T03:04:05.678Z"}}'],
            'int out of range' => ['{"n":{"$numberInt":"2147483648"}}'],
            'int with a fraction' => ['{"n":{"$numberInt":"1.0"}}'],
            'short ObjectId' => ['{"_id":{"$oid":"6a00"}}'],
            'upper-case ObjectId' => ['{"_id":{"$oid":"6A0000000000000000000A01"}}'],
            'unknown wrapper' => ['{"r":{"$regularExpression":{"pattern":"a","options":""}}}'],
            'wrapper with extra keys' => ['{"_id":{"$oid":"6a0000000000000000000a01","x":1}}'],
            'bare number in an array' => ['{"a":[1]}'],
            'not an object' => ['[1]'],
        ];
    }

    /**
     * @dataProvider notCanonical
     */
    public function testRefusesWhatIsNotCanonical(string $line): void
    {
        $this->expectException(UnexpectedValueException::class);

        ExtendedJsonShape::of($line);
    }
}
