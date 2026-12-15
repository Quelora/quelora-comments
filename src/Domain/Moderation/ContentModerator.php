<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

/**
 * Asks a language model whether a new comment or edit may be published (`moderateService.moderate`,
 * specs/services.md §6). The comment pipeline asks only when the post's `moderation.enable_content_moderation` is
 * on; whether a provider is configured is the implementation's business (Llm\SiteContentModerator, with the
 * providers of specs/services.md §6.4).
 */
interface ContentModerator
{
    /**
     * The verdict on a cleaned text.
     *
     * @param string $text       The cleaned comment text.
     * @param string $postPrompt The post's `moderation.moderation_prompt`, appended to the site prompt (decision D23);
     *                           empty when the post has none.
     * @throws ModerationFailure When the provider gives no verdict and the site fails closed (decision D24); the
     *                           comment is then refused (`Error analyzing moderation`). Failing open, the text is
     *                           approved instead.
     */
    public function moderate(string $text, string $postPrompt): ModerationVerdict;
}
