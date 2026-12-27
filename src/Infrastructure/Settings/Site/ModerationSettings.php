<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * The `moderation` module: LLM moderation of new comments (specs/data-model.md §11.2, specs/services.md §6), and the
 * plugin's switch of moderation from the thread while it is on (specs/frontend-moderation.md §3).
 *
 * The model is asked through WordPress's AI Client: the module holds no API key (WordPress.org review of
 * 2026-12-27).
 */
final class ModerationSettings extends ModuleSection
{
    /**
     * Provider name as stored (`OpenAI`, `Gemini`, `Grok`, `DeepSeek`), kept for Quelora Cloud's client document.
     * It chooses nothing here: the site's provider is the one set up in Settings → Connectors.
     */
    public function provider(): string
    {
        return $this->string(['provider'], 'OpenAI');
    }

    /**
     * The prompt; `{text}` stands for the comment.
     */
    public function prompt(): string
    {
        return $this->string(['prompt']);
    }

    /**
     * Whether a comment is refused when the provider gives no verdict (decision D24); accepted by default.
     */
    public function failClosed(): bool
    {
        return $this->boolean(['failClosed']);
    }

    /**
     * Whether comments are checked by the language model: the module is on and this WordPress has an AI Client to
     * ask. It is read on public pages, so it does not ask whether a provider is set up (the comment pipeline does,
     * SiteContentModerator): an administrator who turned the module on meant to moderate with it
     * (specs/frontend-moderation.md §3.1).
     *
     * @param bool $aiClient Whether WordPress has the AI Client and AI is not turned off
     *                       (WordPressAiClient::present()).
     */
    public function active(bool $aiClient): bool
    {
        return $aiClient && JsValue::truthy($this->value(['enabled']));
    }

    /**
     * The administrator's "Moderators can also moderate from the comment thread" while AI moderation is on
     * (`threadModeration`, specs/frontend-moderation.md §3.2); off by default. Only a stored `true` turns it on.
     */
    public function threadModeration(): bool
    {
        return $this->boolean(['threadModeration']);
    }

    /**
     * Whether moderators may moderate from the thread: always while AI moderation is off, else when the
     * administrator kept it (the maintainer's rule, specs/frontend-moderation.md §3.1).
     *
     * @param bool $aiClient Whether WordPress has the AI Client and AI is not turned off
     *                       (WordPressAiClient::present()).
     */
    public function threadModerationOn(bool $aiClient): bool
    {
        return !$this->active($aiClient) || $this->threadModeration();
    }

    /**
     * Model parameters (`configJson`), `[]` when unset.
     *
     * @return array<mixed>
     */
    public function configJson(): array
    {
        return $this->object(['configJson']);
    }
}
