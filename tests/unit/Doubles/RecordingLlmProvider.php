<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmProvider;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;

/**
 * A language model that answers a fixed reply and records its calls, or that cannot answer.
 */
final class RecordingLlmProvider implements LlmProvider
{
    /** @var list<array{array<mixed>, string}> The model parameters and the prompt of each request. */
    public array $calls = [];

    /** @var list<array{array<mixed>, string}> The model parameters and the prompt of each state question. */
    public array $asked = [];

    /**
     * @param string|null $reply    The reply of every call; null for an answer without text.
     * @param string      $name     The provider's own name.
     * @param int[]       $usage    Prompt, completion and total tokens of every call.
     * @param string      $state    AiClient::READY, or why nothing can answer.
     * @param string      $provider The provider the reply names; `""` when it names none.
     */
    public function __construct(
        private ?string $reply,
        private string $name = 'WordPress AI Client',
        private array $usage = [0, 0, 0],
        private string $state = AiClient::READY,
        private string $provider = ''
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
    public function state(array $configJson, string $prompt): string
    {
        $this->asked[] = [$configJson, $prompt];

        return $this->state;
    }

    /**
     * {@inheritDoc}
     */
    public function complete(array $configJson, string $prompt): LlmReply
    {
        if (AiClient::READY !== $this->state) {
            throw new AiUnavailable($this->state);
        }
        $this->calls[] = [$configJson, $prompt];
        $model = is_string($configJson['model'] ?? null) ? $configJson['model'] : 'test-model';

        return new LlmReply(
            $this->reply,
            $model,
            $this->usage[0],
            $this->usage[1],
            $this->usage[2],
            null === $this->reply ? 'the answer has no text' : '',
            $this->provider
        );
    }
}
