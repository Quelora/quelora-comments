<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Quelora\Comments\Infrastructure\Usage\ExternalSpend;

/**
 * A translation provider whose calls are reported with the characters they send (ExternalSpend, stage 10):
 * translation providers bill by character.
 */
final class MeteredTranslator implements TextTranslator
{
    public function __construct(private TextTranslator $translator)
    {
    }

    public function translate(string $text, string $target, string $key): string
    {
        ExternalSpend::record(ExternalSpend::TRANSLATION, mb_strlen($text, 'UTF-8'));

        return $this->translator->translate($text, $target, $key);
    }
}
