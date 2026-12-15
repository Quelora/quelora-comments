<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Closure;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\ToxicityScorer;
use Quelora\Comments\Domain\Moderation\ToxicityVerdict;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is logged, never output.

/**
 * The comment pipeline's toxicity check with the site's saved `toxicity` settings (specs/services.md §5,
 * decision D25): `processCommentLogic`'s gate and `analyzeCommentToxicity`.
 *
 * - Toxicity off, or no key and no URL for the selected provider: the text passes unscored (§5.1).
 * - A score at or above its threshold: the text is refused (the caller answers the original's message).
 * - The provider fails (no key, timeout, HTTP error, unreadable answer): the text passes unscored and the failure is
 *   logged, the original's fail-open behavior (§5.4, §5.5, §5.7). The log line names the provider's failure only:
 *   no text, no author, no key.
 * - A provider the plugin does not know: ModerationFailure, so the comment is refused with
 *   `Error analyzing toxicity` (fail closed, §5.3).
 */
final class SiteToxicityScorer implements ToxicityScorer
{
    /** @var Closure(): array<mixed> */
    private Closure $config;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param ToxicityAnalysis         $analysis The toxicity service with its providers.
     * @param Closure(): array<mixed>  $config   Reads the saved `toxicity` module, secrets in plaintext; called on
     *                                           each check, so a request that never checks never decrypts.
     * @param Closure(string): void    $log      Receives a line about a provider failure (error_log in production).
     */
    public function __construct(private ToxicityAnalysis $analysis, Closure $config, Closure $log)
    {
        $this->config = $config;
        $this->log = $log;
    }

    /**
     * {@inheritDoc}
     */
    public function score(string $text, string $language): ToxicityVerdict
    {
        $config = ($this->config)();
        if (!ToxicityAnalysis::runs($config)) {
            return ToxicityVerdict::unscored();
        }
        $result = $this->analysis->analyze($text, $language, $config);
        if ($result->providerFailure()) {
            ($this->log)('Quelora Comments: toxicity scoring failed, comment accepted unscored. ' . $result->failure);

            return ToxicityVerdict::unscored();
        }
        if (null === $result->isPolite || null === $result->scores) {
            throw new ModerationFailure('The toxicity provider is not supported.');
        }

        return new ToxicityVerdict($result->isPolite, $result->scores);
    }
}
