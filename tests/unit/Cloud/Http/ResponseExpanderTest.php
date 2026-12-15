<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Http\ResponseExpander;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The cloud's dictionary compression is expanded (specs/cloud-mode.md §3.1 item 5).
 */
final class ResponseExpanderTest extends TestCase
{
    /**
     * Produced by the reference `responseCompressor` middleware (`quelora-common` `d934325`) from
     * `{success: true, clients: [{cid, config, stats: {"0": 5, total: 2}}, {cid, tags: ["a", {name: "b"}]}],
     * cid: "top"}`; the key `"0"` of the original body is itself in the dictionary.
     */
    private const REFERENCE = '{"data":{"0":true,"1":[{"2":"QU-TESTCID1-ABCDE","3":"iv:ct","4":{"5":5,"6":2}},'
        . '{"2":"QU-OTHERCID-XXXXX","7":["a",{"8":"b"}]}],"2":"top"},"dictionary":{"0":"success","1":"clients",'
        . '"2":"cid","3":"config","4":"stats","5":"0","6":"total","7":"tags","8":"name"}}';

    public function testAReferenceCompressedBodyIsExpanded(): void
    {
        self::assertSame(
            [
                'success' => true,
                'clients' => [
                    ['cid' => 'QU-TESTCID1-ABCDE', 'config' => 'iv:ct', 'stats' => ['0' => 5, 'total' => 2]],
                    ['cid' => 'QU-OTHERCID-XXXXX', 'tags' => ['a', ['name' => 'b']]],
                ],
                'cid' => 'top',
            ],
            ResponseExpander::decode(self::REFERENCE)
        );
    }

    public function testTheMockCloudCompressesAsTheReferenceDoes(): void
    {
        $plain = ['success' => true, 'list' => [['a' => 1, 'b' => ['a' => 2]], ['c' => []]], 'empty' => []];

        self::assertSame($plain, ResponseExpander::decode((string) json_encode(MockCloud::compress($plain))));
    }

    public function testAnEmptyObjectBelowTheTopStaysAnObject(): void
    {
        $body = ResponseExpander::decode('{"data":{"0":{},"1":[]},"dictionary":{"0":"profile","1":"tags"}}');

        self::assertSame('{"profile":{},"tags":[]}', json_encode($body));
        self::assertSame([], ResponseExpander::decode('{}'));
    }

    public function testAPlainBodyIsDecodedUnchanged(): void
    {
        self::assertSame(
            ['success' => false, 'data' => [1, 2], 'message' => 'x'],
            ResponseExpander::decode('{"success":false,"data":[1,2],"message":"x"}')
        );
        self::assertSame(['data' => ['0' => 'a']], ResponseExpander::decode('{"data":{"0":"a"}}'));
        self::assertSame([], ResponseExpander::decode('{}'));
    }

    public function testTextThatIsNotAJsonObjectIsRefused(): void
    {
        self::assertNull(ResponseExpander::decode('<!DOCTYPE html><pre>Cannot POST</pre>'));
        self::assertNull(ResponseExpander::decode('"text"'));
        self::assertNull(ResponseExpander::decode(''));
    }
}
