<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Akismet;

use ArrayAccess;
use Closure;
use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Moderation\SpamFilter;
use Throwable;

/**
 * Akismet's `comment-check` for new comments and replies, through the Akismet plugin's own public API
 * (`Akismet::get_api_key()`, `Akismet::http_post()`), so the request goes to Akismet with the site's key, its user
 * agent and its transport exactly as for the site's native comments. The plugin is not required and not bundled.
 *
 * - Akismet not active, or active without an API key: nothing is asked, the text passes.
 * - Akismet answers `true`: spam. `false`: not spam.
 * - Any other answer (Akismet's empty answer after a network error, `invalid` for a rejected key, an error thrown by
 *   the plugin): logged, then the text passes (fail open, as the toxicity and moderation checks do by default). The
 *   log line names the failure only: no text, no author, no key.
 *
 * The request carries what Akismet sends for a native comment, and no more: the site's address, language and
 * charset, the client's address, user agent and referrer, the post's address, the comment type, the author's name
 * and the text. `is_test` is added when Akismet runs in test mode (`AKISMET_TEST_MODE`), as Akismet itself does.
 */
final class AkismetSpamFilter implements SpamFilter
{
    /**
     * Akismet's answer for spam, and for a text that is not spam.
     */
    private const SPAM = 'true';

    private const HAM = 'false';

    /** @var Closure(int): string */
    private Closure $authorName;

    /** @var Closure(): array{blog: string, blog_lang: string, blog_charset: string} */
    private Closure $site;

    /** @var Closure(): bool */
    private Closure $testMode;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param string                $akismet    The Akismet plugin's class, `Akismet`; absent when the plugin is not
     *                                          active.
     * @param Closure(int): string  $authorName The name of a WordPress user as their profile shows it.
     * @param Closure(): array{blog: string, blog_lang: string, blog_charset: string} $site The site's address,
     *                                          locale and charset, as Akismet sends them.
     * @param Closure(): bool       $testMode   Whether Akismet runs in test mode.
     * @param Closure(string): void $log        Receives a line about a missing verdict (error_log in production).
     */
    public function __construct(
        private string $akismet,
        Closure $authorName,
        Closure $site,
        Closure $testMode,
        Closure $log
    ) {
        $this->authorName = $authorName;
        $this->site = $site;
        $this->testMode = $testMode;
        $this->log = $log;
    }

    /**
     * {@inheritDoc}
     */
    public function isSpam(string $text, bool $isReply, ?string $permalink, CommentSender $sender): bool
    {
        $post = $this->configuredPost();
        if (null === $post) {
            return false;
        }
        $query = http_build_query($this->parameters($text, $isReply, $permalink, $sender), '', '&');
        try {
            $response = $post($query, 'comment-check');
        } catch (Throwable $error) {
            $this->noVerdict(sprintf('The Akismet plugin failed (%s).', get_class($error)));

            return false;
        }
        $body = is_array($response) ? ($response[1] ?? null) : null;
        if (self::SPAM === $body) {
            return true;
        }
        if (self::HAM !== $body) {
            $this->noVerdict(
                '' === $body
                    ? 'No answer from Akismet.'
                    : 'Unexpected answer from Akismet' . self::help($response) . '.'
            );
        }

        return false;
    }

    /**
     * `Akismet::http_post()` when the Akismet plugin is active with an API key; null otherwise.
     */
    private function configuredPost(): ?callable
    {
        if (!class_exists($this->akismet)) {
            return null;
        }
        $apiKey = [$this->akismet, 'get_api_key'];
        $post = [$this->akismet, 'http_post'];
        if (!is_callable($apiKey) || !is_callable($post)) {
            return null;
        }
        $key = $apiKey();

        return is_string($key) && '' !== trim($key) ? $post : null;
    }

    /**
     * The `comment-check` parameters, in Akismet's names.
     *
     * @return array<string, string>
     */
    private function parameters(string $text, bool $isReply, ?string $permalink, CommentSender $sender): array
    {
        $site = ($this->site)();
        $parameters = [
            'blog' => $site['blog'],
            'user_ip' => $sender->ip,
            'user_agent' => $sender->userAgent,
            'referrer' => $sender->referrer,
        ];
        if (null !== $permalink && '' !== $permalink) {
            $parameters['permalink'] = $permalink;
        }
        $parameters += [
            'comment_type' => $isReply ? 'reply' : 'comment',
            'comment_author' => ($this->authorName)($sender->userId),
            'comment_content' => $text,
            'blog_lang' => $site['blog_lang'],
            'blog_charset' => $site['blog_charset'],
        ];
        if (($this->testMode)()) {
            $parameters['is_test'] = 'true';
        }

        return $parameters;
    }

    /**
     * Logs a check without a verdict; the text passes.
     */
    private function noVerdict(string $failure): void
    {
        ($this->log)('Quelora Comments: Akismet gave no verdict, comment accepted. ' . $failure);
    }

    /**
     * Akismet's explanation of an error (`X-akismet-debug-help`), as `: <text>`, or an empty string.
     */
    private static function help(mixed $response): string
    {
        $headers = is_array($response) ? ($response[0] ?? null) : null;
        if (!is_array($headers) && !$headers instanceof ArrayAccess) {
            return '';
        }
        $help = $headers['x-akismet-debug-help'] ?? null;
        if (!is_string($help)) {
            return '';
        }
        $help = rtrim(trim(substr((string) preg_replace('/[^\x20-\x7E]+/', ' ', $help), 0, 200)), '.');

        return '' === $help ? '' : ': ' . $help;
    }
}
