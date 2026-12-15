<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Content;

use Closure;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\Site\TranslationSettings;
use Quelora\Comments\Infrastructure\Text\JsString;
use Quelora\Comments\Integrations\Translation\TextTranslator;
use Quelora\Comments\Integrations\Translation\TranslationFailure;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Quelora\Comments\Integrations\Translation\TranslationUnavailable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * Suggestions for the translations of an administrator's texts (specs/gamification.md §6.14, decision D138), from
 * the translation provider the site has set up for comments (Settings → Translation: switched on, a provider the
 * plugin implements, a key it can read; TranslationProviders::translationReady()). Only when the administrator asks:
 * the answer fills the form, which the administrator reviews and saves; nothing is translated when members read.
 *
 * The provider's answer is made plain text as a comment translation is (TextCleaner) and cut to the field's length.
 * A failure names the provider's error in one log line, never the key or the text.
 */
final class AutoTranslator
{
    /** @var Closure(): TranslationSettings */
    private Closure $settings;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param Closure(): TranslationSettings $settings    The saved `translation` module, read when used.
     * @param array<string, TextTranslator>  $translators The providers by name (TranslationProviders::translators()).
     * @param TextCleaner                    $cleaner     Makes the provider's answer plain text.
     * @param Closure(string): void          $log         Receives a line about a failure.
     */
    public function __construct(
        Closure $settings,
        private array $translators,
        private TextCleaner $cleaner,
        Closure $log
    ) {
        $this->settings = $settings;
        $this->log = $log;
    }

    /**
     * Whether texts can be translated: the comments' translation is set up.
     */
    public function available(): bool
    {
        $settings = ($this->settings)();

        return TranslationProviders::translationReady($settings) && isset($this->translators[$settings->provider()]);
    }

    /**
     * A text in a language, plain, at most `$max` UTF-16 units.
     *
     * @param string $target A language of the widget.
     * @throws TranslationUnavailable When translation is not set up.
     * @throws TranslationFailure     When the provider gave no usable answer.
     */
    public function translate(string $text, string $target, int $max): string
    {
        $settings = ($this->settings)();
        $translator = $this->translators[$settings->provider()] ?? null;
        if (null === $translator || !TranslationProviders::translationReady($settings)) {
            throw new TranslationUnavailable('Translation is not set up.');
        }
        try {
            $key = $settings->apiKey()->reveal();
        } catch (UndecryptableSecret) {
            throw new TranslationUnavailable('The translation key cannot be decrypted.');
        }
        try {
            $translated = $this->cleaner->clean($translator->translate($text, $target, $key));
        } catch (TranslationFailure $failure) {
            ($this->log)('Quelora Comments: gamification translation failed. ' . $failure->getMessage());

            throw $failure;
        }
        $translated = self::cut(trim($translated), $max);
        if ('' === $translated) {
            ($this->log)('Quelora Comments: gamification translation failed. The translation is empty.');

            throw new TranslationFailure('The translation is empty.');
        }

        return $translated;
    }

    /**
     * A text cut to at most `$max` UTF-16 units, whole characters only.
     */
    private static function cut(string $text, int $max): string
    {
        if (JsString::length($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max, 'UTF-8');
        while ('' !== $cut && JsString::length($cut) > $max) {
            $cut = mb_substr($cut, 0, -1, 'UTF-8');
        }

        return rtrim($cut);
    }
}
