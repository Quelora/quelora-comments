<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\AiClient;

use Closure;
use Throwable;
use WordPress\AiClient\AiClient;

/**
 * An AI provider for WordPress's AI Client that lives in the tests: it is registered in the AI Client's registry as
 * a provider plugin registers its own, answers what a test tells it to and records what the AI Client asked of its
 * model. Nothing leaves the process and no real service is ever named.
 *
 * The registry has no way to forget a provider and lasts as long as the PHP process, so the provider stays
 * registered for the tests that run later: reset() leaves it not configured, which the AI Client treats as absent.
 *
 * This class holds what the tests set and read and nothing of the AI Client's SDK, so a WordPress without the AI
 * Client (before 7.0) loads it too: there nothing is registered, and the tests that need a model skip themselves
 * (available()). The provider the registry holds is RegisteredFakeAiProvider.
 */
final class FakeAiProvider
{
    /** Why a test that asks a model is skipped on a WordPress without the AI Client. */
    public const ABSENT = 'This WordPress has no AI Client: it is in core from WordPress 7.0.';

    /** The provider's id in the registry. */
    public const ID = 'quelora-tests-ai';

    /** The provider's name, as the token usage records it. */
    public const NAME = 'Tests AI';

    /** The first model: the one the AI Client chooses when the request prefers none it has. */
    public const MODEL = 'tests-small';

    /** A second model, to prefer. */
    public const OTHER_MODEL = 'tests-large';

    /** The answer of a model that approves. */
    public const APPROVED = '{"verdict":"Comment Approved","reason":""}';

    /** Whether the site owner set the provider up (Settings → Connectors). */
    public static bool $configured = false;

    /** Whether its models generate text. */
    public static bool $textGeneration = true;

    /** Whether its models answer JSON with a schema. */
    public static bool $jsonOutput = true;

    /**
     * What a model answers: a text, null for an answer without text, what it throws, or a function of the prompt
     * that returns the text.
     *
     * @var string|Throwable|(Closure(string): string)|null
     */
    public static string|Throwable|Closure|null $answer = self::APPROVED;

    /** @var array{int, int, int} Prompt, completion and total tokens of an answer. */
    public static array $usage = [12, 3, 15];

    /**
     * What the AI Client asked of a model, oldest first.
     *
     * @var list<array{model: string, prompt: string, instruction: ?string, maxTokens: ?int, mimeType: ?string,
     *                 schema: ?array<string, mixed>, timeout: ?float}>
     */
    public static array $requests = [];

    /**
     * Whether this WordPress has the AI Client, so that a model can be asked.
     */
    public static function available(): bool
    {
        return function_exists('wp_ai_client_prompt');
    }

    /**
     * Registers the provider (once per process) and leaves it not configured.
     */
    public static function install(): void
    {
        self::register();
        self::reset();
    }

    /**
     * Registers the provider in the AI Client's registry, once per process. Without the AI Client there is no
     * registry: nothing is registered.
     */
    private static function register(): void
    {
        if (!self::available()) {
            return;
        }
        $registry = AiClient::defaultRegistry();
        if (!$registry->hasProvider(RegisteredFakeAiProvider::class)) {
            $registry->registerProvider(RegisteredFakeAiProvider::class);
        }
    }

    /**
     * Back to a site without a provider set up.
     */
    public static function reset(): void
    {
        self::$configured = false;
        self::$textGeneration = true;
        self::$jsonOutput = true;
        self::$answer = self::APPROVED;
        self::$usage = [12, 3, 15];
        self::$requests = [];
    }

    /**
     * The site owner set the provider up, and its models answer this from now on. What was asked so far stays
     * recorded.
     *
     * @param string|Throwable|(Closure(string): string)|null $answer A text, null for an answer without text, what
     *                                                                the model throws, or a function of the prompt.
     * @param array{int, int, int}                            $usage  Prompt, completion and total tokens.
     */
    public static function answers(
        string|Throwable|Closure|null $answer = self::APPROVED,
        array $usage = [12, 3, 15]
    ): void {
        self::register();
        self::$configured = true;
        self::$answer = $answer;
        self::$usage = $usage;
    }
}
