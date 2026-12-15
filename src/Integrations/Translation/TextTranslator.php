<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

/**
 * A translation provider.
 */
interface TextTranslator
{
    /**
     * The text in the target language, as plain text.
     *
     * @param string $text   A comment's stored text.
     * @param string $target A two-letter language code.
     * @param string $key    The provider's API key.
     * @throws TranslationFailure When the provider gave no usable answer.
     */
    public function translate(string $text, string $target, string $key): string;
}
