<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Closure;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Settings\Site\TranslationSettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * `translateComment` (specs/services.md §22, specs/public-api.md §5.7, decision D83): a comment in the reader's
 * language, through the site's saved `translation` module, stored per comment and language.
 *
 * - Translation switched off, a provider the plugin does not implement, or no readable key: TranslationUnavailable.
 * - A stored translation for the language is returned without asking the provider.
 * - Otherwise the provider translates the stored text; the answer is cleaned like a comment's text (TextCleaner: no
 *   tags, no control characters), so what is stored and returned is plain text whatever the provider sends, then
 *   stored. The widget shows it as text, like the comment it replaces.
 * - The provider fails: TranslationFailure, nothing is stored, and one log line names the failure, never the key or
 *   the text.
 */
final class CommentTranslator
{
    /** @var Closure(): TranslationSettings */
    private Closure $settings;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param Closure(): TranslationSettings  $settings     The saved `translation` module, read on each request.
     * @param array<string, TextTranslator>   $translators  The providers by name
     *                                                      (TranslationProviders::translators()).
     * @param TranslationRepository           $translations The stored translations.
     * @param TextCleaner                     $cleaner      Makes the provider's answer plain text.
     * @param Closure(string): void           $log          Receives a line about a failure (error_log in
     *                                                      production).
     */
    public function __construct(
        Closure $settings,
        private array $translators,
        private TranslationRepository $translations,
        private TextCleaner $cleaner,
        Closure $log
    ) {
        $this->settings = $settings;
        $this->log = $log;
    }

    /**
     * The comment's text in the target language.
     *
     * @param string $target A two-letter language code (LanguageCode::target()).
     * @throws TranslationUnavailable When translation is not set up.
     * @throws TranslationFailure When the provider gave no usable answer.
     * @throws DatabaseError
     */
    public function translate(CommentRecord $comment, string $target): string
    {
        $settings = ($this->settings)();
        $translator = $this->translators[$settings->provider()] ?? null;
        if (!$settings->enabled() || null === $translator) {
            throw new TranslationUnavailable('Translation is not set up.');
        }
        $key = $this->key($settings);
        $stored = $this->translations->find($comment->id, $target);
        if (null !== $stored) {
            return $stored;
        }
        try {
            $translated = $this->cleaner->clean($translator->translate($comment->text, $target, $key));
        } catch (TranslationFailure $failure) {
            $this->logLine($failure->getMessage());

            throw $failure;
        }
        if ('' === $translated) {
            $this->logLine($settings->provider() . ': the translation is empty.');

            throw new TranslationFailure('The translation is empty.');
        }

        return $this->translations->store($comment->id, $target, $translated);
    }

    /**
     * The decrypted key.
     *
     * @throws TranslationUnavailable
     */
    private function key(TranslationSettings $settings): string
    {
        try {
            $key = $settings->apiKey();
        } catch (UndecryptableSecret) {
            $this->logLine('the stored key cannot be decrypted; enter it again in the settings.');

            throw new TranslationUnavailable('The translation key cannot be decrypted.');
        }
        if (!$key->hasValue()) {
            throw new TranslationUnavailable('No translation key is set.');
        }

        return $key->reveal();
    }

    /**
     * One line of the error log.
     */
    private function logLine(string $reason): void
    {
        ($this->log)('Quelora Comments: translation failed. ' . $reason);
    }
}
