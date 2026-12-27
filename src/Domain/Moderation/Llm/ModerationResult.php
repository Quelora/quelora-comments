<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * What `moderateService.moderate` answers (specs/services.md §6.3): whether the model rejected the text (null when
 * there is no verdict) and the reason: the model's reason, or a fixed message when there is no verdict. When the
 * provider was asked and gave no verdict, `failure` says why, for the log and the settings test. When nothing could
 * be asked (WordPress's AI Client cannot answer), `unavailable` says why and nothing failed.
 *
 * @immutable
 */
final class ModerationResult
{
    /**
     * @param bool|null   $isRejected  Whether the model rejected the text; null without a verdict.
     * @param string      $reason      The model's reason, or why there is no verdict.
     * @param string|null $failure     What went wrong with the provider, without the text; null unless it failed.
     * @param string|null $unavailable Why the AI Client cannot answer (AiClient::NEEDS_WORDPRESS, DISABLED,
     *                                 NO_PROVIDER or PREVENTED); null when it was asked or the moderation is off.
     */
    public function __construct(
        public ?bool $isRejected,
        public string $reason,
        public ?string $failure = null,
        public ?string $unavailable = null
    ) {
    }

    /**
     * Whether the provider was asked and gave no verdict (an error, or an answer that is not a verdict).
     */
    public function providerFailure(): bool
    {
        return null !== $this->failure;
    }
}
