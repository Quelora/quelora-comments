<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use RuntimeException;

/**
 * The AI Client cannot answer: WordPress is older than 7.0, AI is turned off, no provider is set up or the site
 * prevents the prompt. Nothing was sent. It is not a failure of a provider: the comment pipeline lets the text pass
 * and `failClosed` does not apply.
 */
final class AiUnavailable extends RuntimeException
{
    /**
     * @param string $state Why: one of AiClient's states other than READY.
     */
    public function __construct(private string $state)
    {
        parent::__construct('The AI Client cannot answer: ' . $state . '.');
    }

    /**
     * Why the AI Client cannot answer: AiClient::NEEDS_WORDPRESS, DISABLED, NO_PROVIDER or PREVENTED.
     */
    public function state(): string
    {
        return $this->state;
    }
}
