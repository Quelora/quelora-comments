<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Tests\Contract\Harness\JsonDiff;

/**
 * Covers the structural JSON comparison used by contract tests.
 */
final class JsonDiffTest extends TestCase
{
    public function testEqualValuesHaveNoDifferences(): void
    {
        self::assertSame([], JsonDiff::compare(
            $this->json('{"a":1,"b":[{"c":null}],"d":{}}'),
            $this->json('{"d":{},"b":[{"c":null}],"a":1}')
        ));
    }

    public function testARenamedFieldIsNamedOnBothSides(): void
    {
        self::assertSame(
            [
                '$.comment.author: missing (expected "<oid:2>")',
                '$.comment.authorId: unexpected (got "<oid:2>")',
            ],
            JsonDiff::compare(
                $this->json('{"comment":{"_id":"<oid:1>","author":"<oid:2>"}}'),
                $this->json('{"comment":{"_id":"<oid:1>","authorId":"<oid:2>"}}')
            )
        );
    }

    public function testReportsTypeValueAndLengthChangesWithTheirPath(): void
    {
        self::assertSame(
            [
                '$.count: expected number 1, got string "1"',
                '$.items: expected 2 items, got 1',
                '$.items[0].text: expected "a", got "b"',
                '$.meta: expected object {}, got array []',
            ],
            JsonDiff::compare(
                $this->json('{"count":1,"items":[{"text":"a"},{"text":"c"}],"meta":{}}'),
                $this->json('{"count":"1","items":[{"text":"b"}],"meta":[]}')
            )
        );
    }

    public function testIntegerAndFloatFormsOfANumberAreEqual(): void
    {
        self::assertSame([], JsonDiff::compare($this->json('{"score":1}'), $this->json('{"score":1.0}')));
    }

    public function testQuotesKeysThatAreNotIdentifiers(): void
    {
        self::assertSame(
            ['$.data["0"]: missing (expected "x")'],
            JsonDiff::compare($this->json('{"data":{"0":"x"}}'), $this->json('{"data":{}}'))
        );
    }

    private function json(string $text): mixed
    {
        return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    }
}
