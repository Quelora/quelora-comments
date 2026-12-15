<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Closure;
use Quelora\Comments\Domain\Comments\LanguageDetector;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\Site\LanguageSettings;

/**
 * Language detection with the site's saved `language` module (specs/services.md §7, decision D83).
 *
 * - Detection switched off, no provider chosen, a provider the plugin does not implement, or no key: null, so the
 *   comment keeps the site's language (decision D13).
 * - The provider fails (timeout, HTTP error, unreadable answer) or its key cannot be decrypted: `un`, the original's
 *   fail-open label, and one log line naming the failure, never the key or the text.
 */
final class SiteLanguageDetector implements LanguageDetector
{
    /** @var Closure(): LanguageSettings */
    private Closure $settings;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param Closure(): LanguageSettings                    $settings  The saved `language` module, read on each
     *                                                                  detection.
     * @param array<string, LanguageDetectionProvider>       $providers The providers by name
     *                                                                  (TranslationProviders::detectors()).
     * @param Closure(string): void                          $log       Receives a line about a failure (error_log in
     *                                                                  production).
     */
    public function __construct(Closure $settings, private array $providers, Closure $log)
    {
        $this->settings = $settings;
        $this->log = $log;
    }

    /**
     * {@inheritDoc}
     */
    public function detect(string $text): ?string
    {
        $settings = ($this->settings)();
        $provider = $this->providers[$settings->provider()] ?? null;
        if (!$settings->enabled() || null === $provider) {
            return null;
        }
        try {
            $key = $settings->apiKey();
        } catch (UndecryptableSecret) {
            $this->logLine('the stored key cannot be decrypted; enter it again in the settings.');

            return LanguageCode::UNKNOWN;
        }
        if (!$key->hasValue()) {
            return null;
        }
        try {
            return LanguageCode::detected($provider->detect($text, $key->reveal()));
        } catch (TranslationFailure $failure) {
            $this->logLine($failure->getMessage());

            return LanguageCode::UNKNOWN;
        }
    }

    /**
     * One line of the error log.
     */
    private function logLine(string $reason): void
    {
        ($this->log)('Quelora Comments: language detection failed, comment labeled "un". ' . $reason);
    }
}
