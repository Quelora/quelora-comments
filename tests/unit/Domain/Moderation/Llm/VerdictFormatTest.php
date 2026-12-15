<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;

/**
 * The strict reading of a model's reply (decision D24).
 */
final class VerdictFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function verdicts(): iterable
    {
        yield 'JSON approval' => ['{"verdict":"Comment Approved","reason":""}', true, 'Comment Approved'];
        yield 'JSON rejection' => ['{"verdict":"Comment Rejected","reason":"Spam."}', false, 'Spam.'];
        yield 'JSON rejection without reason' => ['{"verdict":"Comment Rejected"}', false, 'Comment Rejected'];
        yield 'spaces around' => ["  \n{\"verdict\": \"Comment Approved\"}\n", true, 'Comment Approved'];
        yield 'bare approval' => ['Comment Approved', true, 'Comment Approved'];
        yield 'bare approval with period' => ['Comment Approved.', true, 'Comment Approved'];
        yield 'bare rejection' => [' Comment Rejected ', false, 'Comment Rejected'];
        yield 'reason on one line' => [
            '{"verdict":"Comment Rejected","reason":"Bad\\n\\u202e words\\u0007"}',
            false,
            'Bad words',
        ];
    }

    /**
     * @dataProvider verdicts
     */
    public function testAVerdictIsRead(string $reply, bool $approved, string $reason): void
    {
        $verdict = VerdictFormat::parse($reply);

        $this->assertNotNull($verdict);
        $this->assertSame($approved, $verdict->approved);
        $this->assertSame($reason, $verdict->reason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'empty' => [''];
        yield 'prose with the phrase' => ['I would say Comment Rejected because it is rude.'];
        yield 'phrase with more after it' => ['Comment Rejected: insults.'];
        yield 'two periods' => ['Comment Approved..'];
        yield 'lowercase' => ['comment rejected'];
        yield 'both phrases' => ['Comment Approved Comment Rejected'];
        yield 'other verdict word' => ['{"verdict":"rejected"}'];
        yield 'verdict not a string' => ['{"verdict":true}'];
        yield 'reason not a string' => ['{"verdict":"Comment Rejected","reason":["a"]}'];
        yield 'list' => ['["Comment Rejected"]'];
        yield 'code fence' => ["```json\n{\"verdict\":\"Comment Approved\"}\n```"];
        yield 'truncated' => ['{"verdict":"Comment Rej'];
        yield 'empty object' => ['{}'];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function testAnythingElseIsNoVerdict(string $reply): void
    {
        $this->assertNull(VerdictFormat::parse($reply));
    }

    public function testALongReasonIsCut(): void
    {
        $verdict = VerdictFormat::parse(
            (string) json_encode(['verdict' => 'Comment Rejected', 'reason' => str_repeat('é', 600)])
        );

        $this->assertNotNull($verdict);
        $this->assertSame(str_repeat('é', 499) . '…', $verdict->reason);
        $exact = VerdictFormat::parse(
            (string) json_encode(['verdict' => 'Comment Rejected', 'reason' => str_repeat('a', 500)])
        );
        $this->assertSame(500, strlen((string) $exact?->reason));
    }
}
