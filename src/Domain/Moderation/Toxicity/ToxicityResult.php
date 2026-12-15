<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

/**
 * What `toxicityService.analyze` answers (specs/services.md §5.3): whether the text passes every threshold, and the
 * scores. Both are null when the text could not be scored (no configuration, unknown provider, provider failure);
 * a provider failure also says what went wrong, for the log.
 *
 * @immutable
 */
final class ToxicityResult
{
    /**
     * @param bool|null                 $isPolite Whether no score reached its threshold; null when unscored.
     * @param array<string, float>|null $scores   The provider's scores; `[]` when toxicity is disabled.
     * @param string|null               $failure  Why the provider gave no scores; null unless it failed.
     */
    public function __construct(public ?bool $isPolite, public ?array $scores, public ?string $failure = null)
    {
    }

    /**
     * The text could not be scored: no configuration, or a provider the plugin does not know.
     */
    public static function unscored(): self
    {
        return new self(null, null);
    }

    /**
     * The provider was asked and gave no scores (no key, timeout, HTTP error, unreadable answer).
     *
     * @param string $failure What went wrong, without credentials or text.
     */
    public static function providerFailed(string $failure): self
    {
        return new self(null, null, $failure);
    }

    /**
     * Whether the provider was asked and failed.
     */
    public function providerFailure(): bool
    {
        return null !== $this->failure;
    }
}
