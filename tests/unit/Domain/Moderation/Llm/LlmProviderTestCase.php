<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\LlmProvider;
use Quelora\Comments\Domain\Moderation\Llm\LlmTransport;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\ModerationResult;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Shared setup of the provider tests: a transport on recorded answers whose waits are recorded instead of slept, and
 * the moderation service around one provider with an in-memory token counter, so each provider is also checked
 * end to end (verdict, reason, tokens per day) without the network.
 */
abstract class LlmProviderTestCase extends TestCase
{
    /** 2026-12-07T12:00:00.000Z. */
    protected const NOW = 1_796_644_800_000;

    protected const KEY = 'test-llm-key/+=';

    /** @var list<float> Seconds the transport waited. */
    protected array $sleeps = [];

    protected InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    /**
     * The transport on a recorded transport; time does not pass unless a test says so.
     *
     * @param list<float> $times The successive readings of the clock, the last one repeated.
     */
    protected function transport(RecordedRemoteHttp $http, array $times = [100.0]): LlmTransport
    {
        return new LlmTransport(
            $http,
            function (float $seconds): void {
                $this->sleeps[] = $seconds;
            },
            static function () use (&$times): float {
                return count($times) > 1 ? (float) array_shift($times) : (float) $times[0];
            }
        );
    }

    /**
     * Moderates a text with one provider registered under its lowercase name, counting tokens in memory.
     *
     * @param array<mixed> $config Over an enabled configuration of the provider with the test key.
     */
    protected function moderate(LlmProvider $provider, string $text, array $config = []): ModerationResult
    {
        $name = $provider->name();
        $analysis = new ModerationAnalysis(
            [strtolower($name) => $provider],
            new TokenUsage($this->options, new FixedClock(self::NOW))
        );

        return $analysis->moderate(
            $text,
            $config + ['enabled' => true, 'provider' => $name, 'apiKey' => self::KEY, 'prompt' => 'Judge "{text}".']
        );
    }

    /**
     * The token counter's stored days.
     *
     * @return array<mixed>
     */
    protected function recordedTokens(): array
    {
        $stored = $this->options->get(OptionNames::TOKEN_USAGE, []);

        return is_array($stored) ? $stored : [];
    }
}
