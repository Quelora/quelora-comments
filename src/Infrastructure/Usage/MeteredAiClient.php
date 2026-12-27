<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * The AI Client with each request it sends reported as one call to a service (ExternalSpend), whether it was
 * answered or not: a request that times out costs the visitor's request its time all the same. A request the AI
 * Client could not send (nothing can answer) is not a call.
 */
final class MeteredAiClient implements AiClient
{
    /**
     * @param AiClient $client  The AI Client that asks.
     * @param string   $service The service the requests count for (ExternalSpend::SERVICES).
     */
    public function __construct(private AiClient $client, private string $service)
    {
    }

    public function state(AiRequest $request): string
    {
        return $this->client->state($request);
    }

    public function generate(AiRequest $request): LlmReply
    {
        try {
            $reply = $this->client->generate($request);
        } catch (AiUnavailable $unavailable) {
            throw $unavailable;
        } catch (ModerationFailure $failure) {
            ExternalSpend::record($this->service);
            throw $failure;
        }
        ExternalSpend::record($this->service);

        return $reply;
    }
}
