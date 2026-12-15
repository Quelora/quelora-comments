<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

use Closure;
use Quelora\Comments\Infrastructure\Cache\Transients;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Site\GiphySettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * GIF search and trending through the site's own Giphy key (decision D35, `giphyController.js`, specs/services.md
 * §13): the server side of the widget's GIF picker.
 *
 * - The key comes from the `giphy` module of the settings, stored encrypted; the plugin has no default key and no
 *   environment fallback. Without one (or with one that cannot be decrypted): GiphyUnavailable, the original's 503.
 * - The endpoints are Giphy's own unless the settings name others (`searchUrl`, `trendingUrl`), as in the original.
 *   A custom endpoint must be an https URL, since it receives the key in its query string; the transport also
 *   refuses private and loopback hosts and follows no redirect (RemoteHttp::get()).
 * - Parameters as the original sent them: `api_key`, `q` (search only), `limit=40`, `offset`, `rating=g`, `lang=en`
 *   (search only), set over any the endpoint already has.
 * - Pages are cached in transients for the original's 3600 s (search) and 900 s (trending), under the original's
 *   keys prefixed `quelora_`, with the search text as its MD5 (any length and character fits the 172-character
 *   name); a custom endpoint adds the first 8 hex digits of its SHA-256, as there. `limit`, `rating` and `lang` are
 *   constants, so they need no part of the key. Failures are not cached. Search pages are cached only on a site with
 *   a persistent object cache: elsewhere a transient is a row of the options table, and anonymous visitors, whom no
 *   limiter counts there (decision D70), could add one of tens of kilobytes per search text they invent. The three
 *   trending pages are cached everywhere.
 * - No answer within the timeout (5 s by default, `quelora_comments_giphy_timeout`, 1 to 10 s; the original set
 *   none), an HTTP error or an unreadable body: GiphyFailure, the original's 502, and one log line naming the
 *   failure, never the key, the URL or the search text.
 */
final class GifSearch
{
    /** Giphy's search endpoint (`DEFAULT_SEARCH_URL`). */
    public const SEARCH_URL = 'https://api.giphy.com/v1/gifs/search';

    /** Giphy's trending endpoint (`DEFAULT_TRENDING_URL`). */
    public const TRENDING_URL = 'https://api.giphy.com/v1/gifs/trending';

    /** GIFs per page (`PAGE_SIZE`). */
    public const PAGE_SIZE = 40;

    /** Pages the widget may ask (`MAX_PAGES`). */
    public const MAX_PAGES = 3;

    /** Giphy's content rating (`CONTENT_RATING`). */
    public const RATING = 'g';

    /** The language of search texts, as the original sent it. */
    public const LANGUAGE = 'en';

    /** Seconds a search page stays cached (`SEARCH_CACHE_TTL`). */
    public const SEARCH_TTL = 3600;

    /** Seconds a trending page stays cached (`TRENDING_CACHE_TTL`). */
    public const TRENDING_TTL = 900;

    /** The filter that adjusts the timeout, in seconds. */
    public const TIMEOUT_FILTER = 'quelora_comments_giphy_timeout';

    /** Seconds Giphy has to answer by default. */
    public const DEFAULT_TIMEOUT = 5.0;

    /** Shortest timeout the filter may set. */
    public const MIN_TIMEOUT = 1.0;

    /** Longest timeout the filter may set. */
    public const MAX_TIMEOUT = 10.0;

    /** Prefix of every transient name (`quelora_` and the original's `giphy:`). */
    public const CACHE_PREFIX = 'quelora_giphy:';

    /** @var Closure(): GiphySettings */
    private Closure $settings;

    /** @var Closure(string): void */
    private Closure $log;

    private float $timeout;

    /**
     * @param Closure(): GiphySettings $settings The saved `giphy` module, read when a page is asked.
     * @param RemoteHttp               $http     The transport.
     * @param mixed                    $timeout  Seconds, as the filter returned them: a number is kept within the
     *                                           bounds, anything else is the default.
     * @param Transients               $cache    Where pages are kept.
     * @param Closure(string): void    $log      Receives a line about a request that failed (error_log in
     *                                           production).
     * @param bool                     $cacheSearches Whether search pages are cached too (a persistent object
     *                                                cache), not only the trending ones.
     */
    public function __construct(
        Closure $settings,
        private RemoteHttp $http,
        mixed $timeout,
        private Transients $cache,
        Closure $log,
        private bool $cacheSearches = true
    ) {
        $this->settings = $settings;
        $this->timeout = self::bounded($timeout);
        $this->log = $log;
    }

    /**
     * A page of search results (`searchGifs`).
     *
     * @param string $query  The search text as GifQuery::text() read it, not empty.
     * @param int    $offset One of GifQuery::allowedOffsets().
     * @throws GiphyUnavailable When no key is stored.
     * @throws GiphyFailure When Giphy gave no usable answer.
     */
    public function search(string $query, int $offset): GifPage
    {
        return $this->page('search', $query, $offset);
    }

    /**
     * A page of trending GIFs (`trendingGifs`).
     *
     * @param int $offset One of GifQuery::allowedOffsets().
     * @throws GiphyUnavailable When no key is stored.
     * @throws GiphyFailure When Giphy gave no usable answer.
     */
    public function trending(int $offset): GifPage
    {
        return $this->page('trending', null, $offset);
    }

    /**
     * The cached page, or Giphy's answer, cached.
     *
     * @param 'search'|'trending' $kind
     * @throws GiphyUnavailable
     * @throws GiphyFailure
     */
    private function page(string $kind, ?string $query, int $offset): GifPage
    {
        $settings = ($this->settings)();
        $key = $this->key($settings, $kind);
        $default = 'search' === $kind ? self::SEARCH_URL : self::TRENDING_URL;
        $custom = 'search' === $kind ? $settings->searchUrl() : $settings->trendingUrl();
        $url = '' === $custom ? $default : $custom;
        $cached = 'trending' === $kind || $this->cacheSearches;
        $name = self::cacheName($kind, $url === $default ? null : $url, $query, $offset);
        $page = $cached ? GifPage::fromCache($this->cache->get($name)) : null;
        if (null !== $page) {
            return $page;
        }
        if (!UpstreamUrl::isHttps($url)) {
            throw $this->failure($kind, sprintf('the custom %s URL is not an https URL.', $kind));
        }
        $data = $this->fetch($kind, UpstreamUrl::with($url, self::params($key, $query, $offset)), $key);
        $page = GifPage::fromData($data, $offset, $key);
        if ($cached) {
            $this->cache->set($name, $page->toArray(), 'search' === $kind ? self::SEARCH_TTL : self::TRENDING_TTL);
        }

        return $page;
    }

    /**
     * The transient name of a page.
     *
     * @param 'search'|'trending' $kind
     * @param string|null         $customUrl The endpoint when it is not Giphy's own.
     */
    public static function cacheName(string $kind, ?string $customUrl, ?string $query, int $offset): string
    {
        $name = self::CACHE_PREFIX . $kind . ':';
        if (null !== $customUrl) {
            $name .= substr(hash('sha256', $customUrl), 0, 8) . ':';
        }
        if (null !== $query) {
            $name .= md5($query) . ':';
        }

        return $name . 'offset:' . $offset;
    }

    /**
     * Giphy's `data` list.
     *
     * @param 'search'|'trending' $kind
     * @return list<mixed>
     * @throws GiphyFailure
     */
    private function fetch(string $kind, string $url, string $key): array
    {
        try {
            $response = $this->http->get($url, ['Accept' => 'application/json'], $this->timeout);
        } catch (RemoteFailure $failure) {
            throw $this->failure($kind, str_replace($key, '***', $failure->getMessage()));
        }
        if (!$response->successful()) {
            throw $this->failure($kind, sprintf('HTTP %d.', $response->status));
        }
        $answer = $response->json();
        if (null === $answer) {
            throw $this->failure($kind, 'the answer is not JSON.');
        }
        // `data.data || []`: a missing or empty list is no result; anything else but a list cannot be mapped.
        $data = JsValue::truthy($answer['data'] ?? null) ? $answer['data'] : [];
        if (!is_array($data) || ([] !== $data && array_keys($data) !== range(0, count($data) - 1))) {
            throw $this->failure($kind, 'the answer has no data list.');
        }

        return $data;
    }

    /**
     * The decrypted key.
     *
     * @param 'search'|'trending' $kind
     * @throws GiphyUnavailable
     */
    private function key(GiphySettings $settings, string $kind): string
    {
        try {
            $key = $settings->apiKey();
        } catch (UndecryptableSecret) {
            $this->logLine($kind, 'the stored Giphy key cannot be decrypted; enter it again in the settings.');

            throw new GiphyUnavailable('The Giphy key cannot be decrypted.');
        }
        if (!$key->hasValue()) {
            $this->logLine($kind, 'no Giphy key is set.');

            throw new GiphyUnavailable('No Giphy key is set.');
        }

        return $key->reveal();
    }

    /**
     * The query parameters of a request.
     *
     * @return array<string, string>
     */
    private static function params(string $key, ?string $query, int $offset): array
    {
        $params = ['api_key' => $key];
        if (null !== $query) {
            $params['q'] = $query;
        }
        $params += ['limit' => (string) self::PAGE_SIZE, 'offset' => (string) $offset, 'rating' => self::RATING];
        if (null !== $query) {
            $params['lang'] = self::LANGUAGE;
        }

        return $params;
    }

    /**
     * Logs a failed request and returns the failure to throw.
     *
     * @param 'search'|'trending' $kind
     */
    private function failure(string $kind, string $reason): GiphyFailure
    {
        $this->logLine($kind, 'Giphy: ' . $reason);

        return new GiphyFailure($reason);
    }

    /**
     * One line of the error log.
     *
     * @param 'search'|'trending' $kind
     */
    private function logLine(string $kind, string $reason): void
    {
        ($this->log)(sprintf('Quelora Comments: GIF %s failed. %s', $kind, $reason));
    }

    /**
     * A filtered number within the bounds; the default when it is not a number.
     */
    private static function bounded(mixed $value): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return self::DEFAULT_TIMEOUT;
        }
        $number = (float) $value;

        return is_nan($number) ? self::DEFAULT_TIMEOUT : max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $number));
    }
}
