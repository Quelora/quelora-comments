<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Quelora\Comments\Infrastructure\Usage\ExternalSpend;

/**
 * A language detection provider whose calls are reported with the characters they send (ExternalSpend, stage 10).
 */
final class MeteredDetector implements LanguageDetectionProvider
{
    public function __construct(private LanguageDetectionProvider $detector)
    {
    }

    public function detect(string $text, string $key): string
    {
        ExternalSpend::record(ExternalSpend::LANGUAGE, mb_strlen($text, 'UTF-8'));

        return $this->detector->detect($text, $key);
    }
}
