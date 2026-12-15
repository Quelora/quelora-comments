<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

/**
 * A language detection provider.
 */
interface LanguageDetectionProvider
{
    /**
     * The language code the provider gives for the text, as it gives it (`en`, `zh-Tw`, `und`);
     * LanguageCode::detected() makes it the two letters a comment stores.
     *
     * @param string $text A comment's cleaned text.
     * @param string $key  The provider's API key.
     * @throws TranslationFailure When the provider gave no usable answer.
     */
    public function detect(string $text, string $key): string;
}
