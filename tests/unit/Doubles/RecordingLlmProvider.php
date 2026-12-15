<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Domain\Moderation\Llm\LlmProvider;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;

/**
 * A language model that answers a fixed reply and records its calls.
 */
final class RecordingLlmProvider implements LlmProvider
{
    /** @var list<array{string, array<mixed>, string}> */
    public array $calls = [];

    /**
     * @param string|null $reply The reply of every call; null for an answer without text.
     * @param int[]       $usage Prompt, completion and total tokens of every call.
     */
    public function __construct(
        private ?string $reply,
        private string $name = 'OpenAI',
        private array $usage = [0, 0, 0]
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * {@inheritDoc}
     */
    public function complete(string $apiKey, array $configJson, string $prompt): LlmReply
    {
        $this->calls[] = [$apiKey, $configJson, $prompt];
        $model = is_string($configJson['model'] ?? null) ? $configJson['model'] : 'test-model';

        return new LlmReply(
            $this->reply,
            $model,
            $this->usage[0],
            $this->usage[1],
            $this->usage[2],
            null === $this->reply ? 'the answer has no message' : ''
        );
    }
}
