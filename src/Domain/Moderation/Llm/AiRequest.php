<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * One request to the AI Client: a prompt whose answer is a JSON object.
 *
 * @immutable
 */
final class AiRequest
{
    /**
     * @param string               $prompt      The user message.
     * @param string               $instruction The system instruction.
     * @param array<string, mixed> $schema      The JSON schema of the answer.
     * @param int                  $maxTokens   The most tokens the model may answer with.
     * @param float                $timeout     Seconds to wait for the provider.
     * @param list<string>         $models      Model names to prefer, in order; the AI Client chooses among the
     *                                          site's models when none of them is available.
     */
    public function __construct(
        public string $prompt,
        public string $instruction,
        public array $schema,
        public int $maxTokens,
        public float $timeout,
        public array $models = []
    ) {
    }
}
