<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * The `moderation` module: LLM moderation of new comments (specs/data-model.md §11.2, specs/services.md §6), and the
 * plugin's switch of moderation from the thread while it is on (specs/frontend-moderation.md §3).
 */
final class ModerationSettings extends ModuleSection
{
    /**
     * Provider name as stored: `OpenAI`, `Gemini`, `Grok`, `Deep` or `DeepSeek`.
     */
    public function provider(): string
    {
        return $this->string(['provider'], 'OpenAI');
    }

    /**
     * The provider's API key.
     *
     * @throws UndecryptableSecret When the stored key cannot be decrypted.
     */
    public function apiKey(): Secret
    {
        return $this->secret('apiKey');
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
     * Whether comments are checked by the language model: the module is on and a key is stored, the gate the
     * comment pipeline applies before calling the provider (specs/services.md §6.1). A stored key that no longer
     * decrypts counts as stored: the administrator meant to moderate with it (specs/frontend-moderation.md §3.1).
     */
    public function active(): bool
    {
        if (!JsValue::truthy($this->value(['enabled']))) {
            return false;
        }
        try {
            return $this->apiKey()->hasValue();
        } catch (UndecryptableSecret) {
            return true;
        }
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
     */
    public function threadModerationOn(): bool
    {
        return !$this->active() || $this->threadModeration();
    }

    /**
     * Provider options (`configJson`), `[]` when unset.
     *
     * @return array<mixed>
     */
    public function configJson(): array
    {
        return $this->object(['configJson']);
    }
}
