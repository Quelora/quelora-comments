<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The `translation` module (Settings → Translation, decision D83): the provider that translates a comment
 * into the reader's language, and its key, stored encrypted. `configJson` is kept as stored and not read.
 */
final class TranslationSettings extends ModuleSection
{
    /**
     * The provider's name as the settings screen stores it (`Google Translate`).
     */
    public function provider(): string
    {
        return $this->string(['provider'], 'Google Translate');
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
}
