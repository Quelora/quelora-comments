<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Availability;

use Closure;
use Quelora\Comments\Infrastructure\Cache\Transients;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * Whether Quelora Cloud takes new sites (decision D165): a business switch the Quelora team sets in a static file,
 * `https://comments.quelora.org/cloud.json`, apart from the cloud's own servers, so the offer does not depend on their
 * health and opening the cloud needs no plugin release.
 *
 * ```json
 * {"schema": 1, "cloud": {"available": false, "signup_url": "https://comments.quelora.org/en/sign-up"}}
 * ```
 *
 * - Read only when an administrator asks: the "Check availability" button of Quelora → Comments → Cloud (refresh()),
 *   and Connect once the cloud's terms are accepted (require()). Opening the tab reads the kept answer and nothing else
 *   (known()); never on activation, on the public site or from a scheduled job (WordPress.org guideline 7).
 * - The request carries no site data: a GET without a query, with the plugin's own User-Agent, `Quelora-Comments`
 *   without a version, instead of WordPress's, which names the site's address.
 * - The answer is kept 12 hours, a failure 1 hour. When it expires the tab says it has not asked: nothing is
 *   read again until an administrator asks.
 * - Anything but a valid answer of schema 1 (a timeout, a network error, a status other than 200, a body that is not
 *   that JSON) means "not available": the cloud is not offered, and everything else keeps working on the site.
 * - Only `cloud.available` and `cloud.signup_url` are read; other members are left for later schema-1 additions. The
 *   Terms of Service and Privacy Policy are never taken from the file: their addresses and versions are the release's
 *   (CloudLegal), since an acceptance records them.
 *
 * A site that is already connected or in cloud mode never asks and is never cut off (CloudConnectionController,
 * Connector): the switch stops new sites only.
 */
final class CloudAvailability
{
    /** The switch. */
    public const URL = 'https://comments.quelora.org/cloud.json';

    /** The one schema this release reads. */
    public const SCHEMA = 1;

    /** Where the last answer is kept. */
    public const TRANSIENT = 'quelora_comments_cloud_availability';

    /** Seconds an answer is kept. */
    public const TTL = 43200;

    /** Seconds a failure is kept before the next try. */
    public const FAILURE_TTL = 3600;

    /** Seconds the request may take. */
    public const TIMEOUT = 3.0;

    /** The largest body read: the file is a few hundred bytes. */
    private const MAX_BODY_BYTES = 65536;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param RemoteHttp      $http      WordPress's HTTP API.
     * @param Transients      $cache     Keeps the answer.
     * @param Closure(): int  $now       The current time.
     * @param string          $userAgent The request's User-Agent, `Quelora-Comments`.
     */
    public function __construct(
        private RemoteHttp $http,
        private Transients $cache,
        Closure $now,
        private string $userAgent
    ) {
        $this->now = $now;
    }

    /**
     * Whether new sites may connect, from the kept answer or, when none is kept, from the file: for Connect, an
     * administrator's own act.
     *
     * @return array{available: bool, signUpUrl: string|null, checkedAt: int, failed: bool}
     */
    public function check(): array
    {
        return $this->known() ?? $this->refresh();
    }

    /**
     * The kept answer, without asking: what the Cloud tab's status shows. Null when nothing is kept, so the tab
     * offers to ask.
     *
     * @return array{available: bool, signUpUrl: string|null, checkedAt: int, failed: bool}|null
     */
    public function known(): ?array
    {
        return self::kept($this->cache->get(self::TRANSIENT));
    }

    /**
     * Asks the file and keeps the answer: the Cloud tab's "Check availability" button.
     *
     * @return array{available: bool, signUpUrl: string|null, checkedAt: int, failed: bool}
     */
    public function refresh(): array
    {
        $answer = $this->fetch();
        $this->cache->set(self::TRANSIENT, $answer, $answer['failed'] ? self::FAILURE_TTL : self::TTL);

        return $answer;
    }

    /**
     * Whether the kept answer says the cloud is open, without asking: for what is shown outside the Cloud tab (the
     * Dashboard tab's line about Quelora Cloud), which never reads the file. False when nothing is kept.
     */
    public static function knownOpen(Transients $cache): bool
    {
        $kept = self::kept($cache->get(self::TRANSIENT));

        return null !== $kept && $kept['available'];
    }

    /**
     * Fails when new sites may not connect.
     *
     * @throws CloudClosed When the cloud takes no new site, or its answer could not be read.
     */
    public function require(): void
    {
        if (!$this->check()['available']) {
            throw new CloudClosed();
        }
    }

    /**
     * The file's meaning, or null when it is not a valid answer of the schema this release reads.
     *
     * @return array{available: bool, signUpUrl: string|null}|null
     */
    public static function parse(string $body): ?array
    {
        if ('' === $body || strlen($body) > self::MAX_BODY_BYTES) {
            return null;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || self::SCHEMA !== ($decoded['schema'] ?? null)) {
            return null;
        }
        $cloud = $decoded['cloud'] ?? null;
        if (!is_array($cloud) || !is_bool($cloud['available'] ?? null)) {
            return null;
        }
        $signUp = $cloud['signup_url'] ?? null;

        return [
            'available' => $cloud['available'],
            'signUpUrl' => is_string($signUp) && self::isQueloraLink($signUp) ? $signUp : null,
        ];
    }

    /**
     * Whether a link may be shown: a plain `https` address of quelora.org or one of its subdomains, without
     * credentials, port, query or fragment, so it can neither lead elsewhere nor carry tracking parameters.
     */
    public static function isQueloraLink(string $url): bool
    {
        if (1 !== preg_match('#^https://[^/?\#]+(?:/[^?\#]*)?$#', $url)) {
            return false;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return 'quelora.org' === $host || str_ends_with($host, '.quelora.org');
    }

    /**
     * Asks the file.
     *
     * @return array{available: bool, signUpUrl: string|null, checkedAt: int, failed: bool}
     */
    private function fetch(): array
    {
        $now = ($this->now)();
        try {
            $response = $this->http->get(
                self::URL,
                ['Accept' => 'application/json', 'User-Agent' => $this->userAgent],
                self::TIMEOUT
            );
        } catch (RemoteFailure) {
            return ['available' => false, 'signUpUrl' => null, 'checkedAt' => $now, 'failed' => true];
        }
        $parsed = 200 === $response->status ? self::parse($response->body) : null;
        if (null === $parsed) {
            return ['available' => false, 'signUpUrl' => null, 'checkedAt' => $now, 'failed' => true];
        }

        return $parsed + ['checkedAt' => $now, 'failed' => false];
    }

    /**
     * A kept answer, or null when there is none or it is not one this release wrote.
     *
     * @return array{available: bool, signUpUrl: string|null, checkedAt: int, failed: bool}|null
     */
    private static function kept(mixed $value): ?array
    {
        if (
            !is_array($value)
            || !is_bool($value['available'] ?? null)
            || !is_int($value['checkedAt'] ?? null)
            || !is_bool($value['failed'] ?? null)
        ) {
            return null;
        }
        $signUp = $value['signUpUrl'] ?? null;

        return [
            'available' => $value['available'],
            'signUpUrl' => is_string($signUp) && self::isQueloraLink($signUp) ? $signUp : null,
            'checkedAt' => $value['checkedAt'],
            'failed' => $value['failed'],
        ];
    }
}
