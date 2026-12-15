<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Publishes the site verification token (decision D156, the portal's ADR 0058) in the two places the Quelora portal
 * reads, in every mode and with or without a connection:
 *
 * - the file `/.well-known/quelora-site-verification.txt` (RFC 8615) under the home URL's path, answered on
 *   `parse_request`, before any template, with no rewrite rule (none to flush): 200, `text/plain; charset=utf-8`,
 *   `Cache-Control: no-store`, `X-Robots-Tag: noindex`, and the token on a line of its own. WordPress's no-cache
 *   headers and `DONOTCACHEPAGE` keep page caches that honour them from storing it. Without a live token the request
 *   goes on and WordPress answers its usual 404;
 * - `<meta name="quelora-site-verification" content="TOKEN">` in the head of the front page only. That page may be
 *   kept by a page cache: the Cloud tab says to purge it after pasting a token.
 *
 * The token is public by design; it is checked against the token rule when stored and escaped again when printed.
 */
final class SiteVerificationProof
{
    /** The file's path under the home URL's path. */
    public const FILE = '/.well-known/quelora-site-verification.txt';

    /** The meta tag's name. */
    public const META_NAME = 'quelora-site-verification';

    /** @var Closure(): string */
    private Closure $homePath;

    /** @var Closure(array{status: int, headers: array<string, string>, body: string}): void */
    private Closure $send;

    /**
     * @param SiteVerification  $verification The tokens.
     * @param Closure(): string $homePath     The path of the home URL (`/` or `/blog/`), wp_parse_url()'s.
     * @param (Closure(array{status: int, headers: array<string, string>, body: string}): void)|null $send Sends the
     *                                        file and ends the request; by default send().
     */
    public function __construct(private SiteVerification $verification, Closure $homePath, ?Closure $send = null)
    {
        $this->homePath = $homePath;
        $this->send = $send ?? static function (array $answer): void {
            self::send($answer);
        };
    }

    /**
     * The path the file is served at: the home URL's path followed by FILE.
     */
    public function filePath(): string
    {
        return rtrim(($this->homePath)(), '/') . self::FILE;
    }

    /**
     * `parse_request`: answers the file's request and ends it; any other request goes on untouched.
     */
    public function onParseRequest(): void
    {
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])
            ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI']))
            : '';
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))
            : 'GET';
        $answer = $this->answer($method, $uri);
        if (null !== $answer) {
            ($this->send)($answer);
        }
    }

    /**
     * The answer to a request, or null when the request is not the file's or no token is live.
     *
     * @param string $method     The request's method; only GET and HEAD are answered.
     * @param string $requestUri The request's URI: path and query.
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public function answer(string $method, string $requestUri): ?array
    {
        $method = strtoupper($method);
        if ('GET' !== $method && 'HEAD' !== $method) {
            return null;
        }
        $path = explode('?', explode('#', $requestUri, 2)[0], 2)[0];
        if ($path !== $this->filePath()) {
            return null;
        }
        $active = $this->verification->active();
        if (null === $active) {
            return null;
        }

        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Robots-Tag' => 'noindex',
                'X-Content-Type-Options' => 'nosniff',
            ],
            'body' => 'HEAD' === $method ? '' : $active['token'] . "\n",
        ];
    }

    /**
     * `wp_head`: the meta tag, on the front page only.
     *
     * The option is autoloaded whenever it exists (SiteVerification), so when it is not among the autoloaded options
     * there is no token, and the front page does not look it up (a missing option costs a query of its own).
     */
    public function onHead(): void
    {
        if (!is_front_page() || !array_key_exists(OptionNames::SITE_VERIFICATION, wp_load_alloptions())) {
            return;
        }
        $active = $this->verification->active();
        if (null === $active) {
            return;
        }
        echo '<meta name="' . esc_attr(self::META_NAME) . '" content="' . esc_attr($active['token']) . '">' . "\n";
    }

    /**
     * Sends the file, never cached, and ends the request.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     */
    private static function send(array $answer): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            // Page cache plugins skip a response that defines it.
            define('DONOTCACHEPAGE', true);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header($answer['status']);
        nocache_headers();
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain; the token matches [A-Za-z0-9_-].
        echo $answer['body'];
        exit;
    }
}
