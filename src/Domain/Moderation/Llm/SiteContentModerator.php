<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Closure;
use Quelora\Comments\Domain\Moderation\ContentModerator;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\ModerationVerdict;
use Quelora\Comments\Infrastructure\Settings\JsValue;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is logged, never output.

/**
 * The comment pipeline's language model check with the site's saved `moderation` settings (specs/services.md §6,
 * decisions D23 and D24).
 *
 * - Moderation off: the text passes unchecked (the gate of §6.1).
 * - Nothing can answer (WordPress older than 7.0, AI turned off, no provider with text generation set up in
 *   Settings → Connectors, or the site prevents the prompt): the text passes unchecked and nothing is logged, as with
 *   moderation off. `failClosed` does not apply: no provider failed.
 * - The model rejects: the text is refused with the model's reason (specs/public-api.md §5.0 row 8).
 * - No verdict (the provider failed, timed out or answered something that is not a verdict): logged, then the text
 *   passes (fail open, the default of D24) or, when the site turned `failClosed` on, ModerationFailure refuses it
 *   with `Error analyzing moderation`. The log line names the provider's failure only: no text, no author.
 */
final class SiteContentModerator implements ContentModerator
{
    /** @var Closure(): array<mixed> */
    private Closure $config;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param ModerationAnalysis       $analysis The moderation service.
     * @param Closure(): array<mixed>  $config   Reads the saved `moderation` module; called on each check, so a
     *                                           request that never moderates never reads it.
     * @param Closure(string): void    $log      Receives a line about a missing verdict (error_log in production).
     */
    public function __construct(private ModerationAnalysis $analysis, Closure $config, Closure $log)
    {
        $this->config = $config;
        $this->log = $log;
    }

    /**
     * {@inheritDoc}
     */
    public function moderate(string $text, string $postPrompt): ModerationVerdict
    {
        $config = ($this->config)();
        if (!JsValue::truthy($config['enabled'] ?? null)) {
            return new ModerationVerdict(true);
        }
        $result = $this->analysis->moderate($text, $config, $postPrompt);
        if (null !== $result->isRejected) {
            return new ModerationVerdict(!$result->isRejected, $result->reason);
        }
        if (null !== $result->unavailable) {
            // Nothing was asked: not a failure, so neither a log line nor `failClosed`.
            return new ModerationVerdict(true);
        }

        $closed = true === ($config['failClosed'] ?? null);
        ($this->log)(sprintf(
            'Quelora Comments: LLM moderation gave no verdict, comment %s. %s',
            $closed ? 'refused' : 'accepted',
            $result->failure ?? $result->reason
        ));
        if ($closed) {
            throw new ModerationFailure('The moderation provider gave no verdict.');
        }

        return new ModerationVerdict(true);
    }
}
