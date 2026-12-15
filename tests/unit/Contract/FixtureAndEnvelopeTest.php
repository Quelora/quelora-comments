<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Contract;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Tests\Contract\Harness\Envelope;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use stdClass;

/**
 * Covers fixture parsing, template filling and envelope expansion.
 */
final class FixtureAndEnvelopeTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ('' !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testReadsTheRecordedFormat(): void
    {
        $fixture = Fixture::fromFile($this->write([
            'case' => 'public/comments/create',
            'request' => [
                'api' => 'public',
                'method' => 'post',
                'path' => '/comments/{{ENTITY}}/comment',
                'query' => null,
                'auth' => 'user',
                'body' => ['text' => 'Contract fixture comment'],
            ],
            'response' => [
                'status' => 201,
                'headers' => ['content-type' => 'application/json; charset=utf-8'],
                'envelope' => 'plain',
                'body' => ['message' => 'Comment added successfully.'],
            ],
        ]));

        self::assertSame('public/comments/create', $fixture->case);
        self::assertSame('POST', $fixture->method);
        self::assertSame('user', $fixture->auth);
        self::assertNull($fixture->query);
        self::assertSame(201, $fixture->status);
        self::assertInstanceOf(stdClass::class, $fixture->responseBody);
        self::assertSame('Comment added successfully.', $fixture->responseBody->message);
    }

    public function testRejectsAFileWithoutResponse(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Fixture::fromFile($this->write(['case' => 'x', 'request' => ['method' => 'GET', 'path' => '/x']]));
    }

    public function testFillsVariablesEverywhereAndRefusesUnknownOnes(): void
    {
        $template = json_decode('{"path":"/posts/{{ENTITY}}","list":["{{RUN}}-a"],"n":1}', false);

        self::assertSame(
            '{"path":"/posts/abc","list":["7-a"],"n":1}',
            json_encode(Fixture::fill($template, ['ENTITY' => 'abc', 'RUN' => '7']), JSON_UNESCAPED_SLASHES)
        );

        $this->expectException(InvalidArgumentException::class);
        Fixture::fill('{{MISSING}}', []);
    }

    public function testExpandsTheCompressedEnvelope(): void
    {
        $compressed = json_decode(
            '{"data":{"0":[{"1":"x","2":{"1":"y"}}],"3":true},'
            . '"dictionary":{"0":"comments","1":"text","2":"reply","3":"ok"}}',
            false
        );

        [$envelope, $body] = Envelope::expand($compressed);

        self::assertSame(Envelope::COMPRESSED, $envelope);
        self::assertSame('{"comments":[{"text":"x","reply":{"text":"y"}}],"ok":true}', json_encode($body));
    }

    public function testLeavesPlainBodiesAlone(): void
    {
        $plain = json_decode('{"data":[1,2],"total":2}', false);

        self::assertSame([Envelope::PLAIN, $plain], Envelope::expand($plain));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data): string
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'quelora-fixture-');
        file_put_contents($this->file, (string) json_encode($data));

        return $this->file;
    }
}
