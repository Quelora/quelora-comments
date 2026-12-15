<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The `language` module (Settings → Translation → Language detection, decision D83): the provider that detects the
 * language of a new comment, and its key, stored encrypted where the original kept it in plain text (Defect D12).
 */
final class LanguageSettings extends ModuleSection
{
    /**
     * The provider's name as the settings screen stores it (`Detect Language API`, `Google Translate`); `""` when none
     * was chosen.
     */
    public function provider(): string
    {
        return $this->string(['provider']);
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
