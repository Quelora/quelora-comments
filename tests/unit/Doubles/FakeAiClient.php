<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * An AI Client that answers a fixed reply, fails or cannot answer, and records the requests it is given: WordPress's
 * AI Client as the unit tests see it, on any WordPress version.
 */
final class FakeAiClient implements AiClient
{
    /** @var list<AiRequest> The requests sent to the model. */
    public array $requests = [];

    /** @var list<AiRequest> The requests whose state was asked. */
    public array $asked = [];

    /**
     * @param LlmReply|ModerationFailure|null $answer What a request gets: a reply, or the failure thrown.
     * @param string                          $state  AiClient::READY, or why nothing can answer.
     */
    public function __construct(
        private LlmReply|ModerationFailure|null $answer = null,
        private string $state = self::READY
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function state(AiRequest $request): string
    {
        $this->asked[] = $request;

        return $this->state;
    }

    /**
     * {@inheritDoc}
     */
    public function generate(AiRequest $request): LlmReply
    {
        if (self::READY !== $this->state) {
            throw new AiUnavailable($this->state);
        }
        $this->requests[] = $request;
        if ($this->answer instanceof ModerationFailure) {
            throw $this->answer;
        }

        return $this->answer ?? new LlmReply('Comment Approved', 'test-model');
    }
}
