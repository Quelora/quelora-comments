<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The token usage counter behind the moderation analytics (specs/admin-api.md T4, specs/services.md §24).
 */
final class TokenUsageTest extends TestCase
{
    /** 2026-12-04T10:00:00.000Z. */
    private const DAY_ONE = 1_796_378_400_000;

    private const DAY = 86_400_000;

    private InMemoryOptionStore $options;

    private FixedClock $clock;

    private TokenUsage $usage;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->clock = new FixedClock(self::DAY_ONE);
        $this->usage = new TokenUsage($this->options, $this->clock);
    }

    public function testAnEmptyRangeAnswersZerosWithoutAnId(): void
    {
        self::assertSame(
            [
                'totals' => ['totalTokens' => 0, 'promptTokens' => 0, 'completionTokens' => 0],
                'timeSeries' => [],
                'byProvider' => [],
                'byTask' => [],
            ],
            $this->usage->usage('2026-12-01', '2026-12-31', null, null)
        );
    }

    public function testCountsPerDayProviderAndTask(): void
    {
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 100, 20, 120);
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 50, 10, 60);
        $this->clock->advance(self::DAY);
        $this->usage->record('Gemini', 'gemini-test', 'moderation', 30, 5, 35);
        $this->usage->record('OpenAI', 'gpt-test', 'nolan_analysis', 400, 100, 500);

        self::assertSame(
            [
                'totals' => ['_id' => null, 'totalTokens' => 715, 'promptTokens' => 580, 'completionTokens' => 135],
                'timeSeries' => [
                    ['date' => '2026-12-04', 'totalTokens' => 180, 'promptTokens' => 150, 'completionTokens' => 30],
                    ['date' => '2026-12-05', 'totalTokens' => 535, 'promptTokens' => 430, 'completionTokens' => 105],
                ],
                'byProvider' => [['_id' => 'OpenAI', 'totalTokens' => 680], ['_id' => 'Gemini', 'totalTokens' => 35]],
                'byTask' => [
                    ['_id' => 'nolan_analysis', 'totalTokens' => 500],
                    ['_id' => 'moderation', 'totalTokens' => 215],
                ],
            ],
            $this->usage->usage('2026-12-01', '2026-12-31', null, null)
        );
        self::assertFalse($this->options->autoload[OptionNames::TOKEN_USAGE], 'Not loaded on every request.');
    }

    public function testFiltersByDaysProviderAndTask(): void
    {
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 100, 20, 120);
        $this->clock->advance(self::DAY);
        $this->usage->record('Gemini', 'gemini-test', 'moderation', 30, 5, 35);
        $this->usage->record('OpenAI', 'gpt-test', 'nolan_analysis', 400, 100, 500);

        $secondDay = $this->usage->usage('2026-12-05', '2026-12-05', null, null);
        self::assertSame(535, $secondDay['totals']['totalTokens']);
        self::assertCount(1, $secondDay['timeSeries']);

        $openAi = $this->usage->usage('2026-12-01', '2026-12-31', 'OpenAI', null);
        self::assertSame(620, $openAi['totals']['totalTokens']);
        self::assertSame([['_id' => 'OpenAI', 'totalTokens' => 620]], $openAi['byProvider']);

        $moderation = $this->usage->usage('2026-12-01', '2026-12-31', null, 'moderation');
        self::assertSame(155, $moderation['totals']['totalTokens']);
        self::assertSame([['_id' => 'moderation', 'totalTokens' => 155]], $moderation['byTask']);

        $none = $this->usage->usage('2026-12-01', '2026-12-31', 'Grok', null);
        self::assertArrayNotHasKey('_id', $none['totals']);
    }

    public function testRequestsWithoutTokensAreNotCounted(): void
    {
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 0, 0, 0);

        self::assertFalse($this->options->has(OptionNames::TOKEN_USAGE));
    }

    public function testKeepsOnlyTheRetainedDays(): void
    {
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 10, 1, 11);
        $this->clock->advance(TokenUsage::RETENTION_DAYS * self::DAY);
        $this->usage->record('OpenAI', 'gpt-test', 'moderation', 20, 2, 22);

        $stored = $this->options->get(OptionNames::TOKEN_USAGE);
        self::assertIsArray($stored);
        self::assertSame([gmdate('Y-m-d', intdiv($this->clock->now, 1000))], array_keys($stored));
    }

    public function testMalformedStorageReadsAsNothing(): void
    {
        $this->options->set(
            OptionNames::TOKEN_USAGE,
            ['2026-12-04' => ['broken' => [1, 2, 3, 4], "OpenAI\tm\tmoderation" => 'x'], 'not-a-day' => []],
            false
        );

        self::assertSame(0, $this->usage->usage('2026-12-01', '2026-12-31', null, null)['totals']['totalTokens']);
    }
}
