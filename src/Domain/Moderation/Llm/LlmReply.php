<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * A language model's answer to one moderation request: the text of the reply, the provider and the model that
 * answered and the tokens the provider reports. A provider that answered without a usable text (a blocked prompt, a
 * refusal, an empty choice) still reports its tokens, which were spent; the text is then null and `problem` says why.
 *
 * @immutable
 */
final class LlmReply
{
    /**
     * @param string|null $text             The reply's text; null when the answer has none.
     * @param string      $model            The model that answered, as the token usage records it.
     * @param int         $promptTokens     Tokens of the prompt; 0 when not reported.
     * @param int         $completionTokens Tokens of the reply (thinking included); 0 when not reported.
     * @param int         $totalTokens      All tokens of the request; 0 when not reported.
     * @param string      $problem          Why there is no text, without credentials or comment text; `""` when
     *                                      there is one.
     * @param string      $provider         The provider that answered, as the token usage records it; `""` when the
     *                                      reply does not name it.
     */
    public function __construct(
        public ?string $text,
        public string $model,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
        public string $problem = '',
        public string $provider = ''
    ) {
    }
}
