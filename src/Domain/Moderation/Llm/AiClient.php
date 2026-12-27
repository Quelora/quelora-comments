<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * WordPress's AI Client (WordPress 7.0 and later), as the moderation asks it: the one way a comment's text reaches a
 * language model. The site owner chooses the provider and enters its credentials in Settings → Connectors; the plugin
 * holds no AI key and calls no AI service of its own (WordPress.org review of 2026-12-27).
 *
 * WordPressAiClient is the implementation on WordPress; tests use a double.
 */
interface AiClient
{
    /** The AI Client can answer the request. */
    public const READY = 'ready';

    /** This WordPress has no AI Client: it is older than 7.0. */
    public const NEEDS_WORDPRESS = 'needs_wordpress';

    /** AI is turned off on the site (`wp_supports_ai()`). */
    public const DISABLED = 'disabled';

    /** No provider set up in Settings → Connectors has a model that can answer the request. */
    public const NO_PROVIDER = 'no_provider';

    /** A provider could answer, and the site prevents the prompt (the `wp_ai_client_prevent_prompt` filter). */
    public const PREVENTED = 'prevented';

    /**
     * Whether the AI Client can answer a request: READY, or why it cannot. It may ask the providers for their
     * models, so it is for the comment pipeline and the administration screens, never for a public page view.
     */
    public function state(AiRequest $request): string;

    /**
     * The model's reply to a request.
     *
     * @throws AiUnavailable     When the AI Client cannot answer (any state but READY): nothing was sent.
     * @throws ModerationFailure When the provider was asked and gave no reply: a timeout, an HTTP error, an
     *                           unexpected answer. The message never holds the prompt.
     */
    public function generate(AiRequest $request): LlmReply;
}
