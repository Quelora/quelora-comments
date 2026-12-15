<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use Closure;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * Calls Quelora Cloud for one connection, over WordPress's HTTP API (RemoteHttp), with the rules of
 * specs/cloud-mode.md §3.1:
 *
 * - every dashboard API request carries a fresh signed token (CloudSigner) and `X-Client-Id: <cid>`;
 * - 10 s for reads, 20 s for writes; a GET is retried once when no answer arrived, other methods never (no duplicate
 *   writes);
 * - errors are classified (CloudFailure); bodies come back as plain JSON, the dictionary compression expanded
 *   (ResponseExpander); the transport wrapper of sub-objects is the caller's (TransportCipher);
 * - each call updates `quelora_comments_cloud_status` (CloudStatus) and nothing else: no log line, no body, no header;
 *   a `tenant_suspended` refusal also records the tenant as suspended there (decision D150), and a
 *   `tenant_read_only` one as read-only (decision D154).
 *
 * Constructing a client calls nothing; only its methods do, and only routes an administrator triggers build one
 * before the site is connected (specs/cloud-mode.md §1.2 rule 1).
 */
final class CloudClient
{
    public const READ_TIMEOUT = 10.0;

    public const WRITE_TIMEOUT = 20.0;

    /** Sign with the site key; with the widget secret only where the development stopgap is allowed (D94). */
    public const AUTH_SITE_KEY = 'site-key';

    /** Sign with the site key when the connection has one, otherwise with the widget secret (integration routes). */
    public const AUTH_INTEGRATION = 'integration';

    /** cURL error numbers of TLS failures (certificate, handshake, protocol). */
    private const TLS_ERRORS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /** @var Closure(): float */
    private Closure $timer;

    /** Successful answers this client received (dashboard and public API). */
    private int $answered = 0;

    /**
     * @param RemoteHttp       $http                WordPress's HTTP API.
     * @param CloudConnection  $connection          Where to call and with which credentials.
     * @param CloudSigner      $signer              Signs each request.
     * @param CloudStatus      $status              Records each call.
     * @param Closure(): float $timer               Returns the current time in seconds (microtime(true)).
     * @param bool             $publicOnly          Whether private hosts are refused (false on development
     *                                              environments only).
     * @param bool             $allowIntegrationJwt Whether AUTH_SITE_KEY may fall back on the widget secret
     *                                              (CloudDevOverrides::allowIntegrationJwt()).
     */
    public function __construct(
        private RemoteHttp $http,
        private CloudConnection $connection,
        private CloudSigner $signer,
        private CloudStatus $status,
        Closure $timer,
        private bool $publicOnly,
        private bool $allowIntegrationJwt
    ) {
        $this->timer = $timer;
    }

    /**
     * The connection this client calls.
     */
    public function connection(): CloudConnection
    {
        return $this->connection;
    }

    /**
     * How many successful answers this client received so far. A caller that knows its calls go to routes the cloud
     * refuses a suspended tenant (the sync routes, the site's admin routes, the public thread) compares the count
     * before and after them to learn that the tenant is no longer suspended (recordServed()).
     */
    public function answered(): int
    {
        return $this->answered;
    }

    /**
     * Records the tenant's status (CloudStatus::TENANT_ACTIVE, TENANT_SUSPENDED or TENANT_READ_ONLY).
     */
    public function recordTenant(string $status): void
    {
        $this->status->recordTenant($status, (int) ($this->timer)());
    }

    /**
     * Records that the cloud served a route it refuses a suspended tenant and serves a read-only one: a suspended
     * tenant is active again, a read-only one stays read-only (CloudStatus::recordServed()).
     */
    public function recordServed(): void
    {
        $this->status->recordServed((int) ($this->timer)());
    }

    /**
     * Whether calls that need a site key can be signed (AUTH_SITE_KEY).
     */
    public function canSignAsSite(): bool
    {
        return null !== $this->connection->siteKey
            || ($this->allowIntegrationJwt && $this->connection->widgetSecret->hasValue());
    }

    /**
     * Calls the dashboard API.
     *
     * @param string               $method  GET, POST, PUT, PATCH or DELETE.
     * @param string               $path    The path, starting with `/`.
     * @param array<mixed>|null    $body    A JSON body; null for none.
     * @param array<string, mixed> $query   Query parameters.
     * @param string               $auth    AUTH_SITE_KEY or AUTH_INTEGRATION.
     * @param float|null           $timeout Seconds; READ_TIMEOUT for GET and WRITE_TIMEOUT otherwise when null.
     * @throws CloudFailure When the call did not succeed.
     */
    public function dashboard(
        string $method,
        string $path,
        ?array $body = null,
        array $query = [],
        string $auth = self::AUTH_SITE_KEY,
        ?float $timeout = null
    ): CloudAnswer {
        $encoded = null;
        if (null !== $body) {
            $encoded = json_encode([] === $body ? (object) [] : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (false === $encoded) {
                throw new CloudFailure(CloudFailure::REFUSED, 'unencodable_body');
            }
        }
        $headers = null === $encoded ? [] : ['Content-Type' => 'application/json'];
        $timeout ??= 'GET' === $method ? self::READ_TIMEOUT : self::WRITE_TIMEOUT;
        $route = $method . ' ' . $path;
        $started = ($this->timer)();
        $response = $this->transmit($method, $path, $query, $headers, $encoded, $auth, $timeout, $route, $started);
        try {
            $answer = self::answer($response);
        } catch (CloudFailure $failure) {
            throw $this->failed($route, $started, $failure);
        }
        $this->succeeded($route, $answer->status, $started);

        return $answer;
    }

    /**
     * Sends raw bytes to the dashboard API (`application/octet-stream`, a slice of a package) with the site key, and
     * returns its JSON answer. Never retried here: the caller resends a slice at the offset the cloud reports.
     *
     * @param string               $method  PUT or POST.
     * @param string               $path    The path, starting with `/`.
     * @param array<string, mixed> $query   Query parameters.
     * @param string               $bytes   The body.
     * @param float                $timeout Seconds.
     * @throws CloudFailure When the call did not succeed.
     */
    public function upload(string $method, string $path, array $query, string $bytes, float $timeout): CloudAnswer
    {
        $route = $method . ' ' . $path;
        $started = ($this->timer)();
        $headers = ['Content-Type' => 'application/octet-stream'];
        $response = $this->transmit(
            $method,
            $path,
            $query,
            $headers,
            $bytes,
            self::AUTH_SITE_KEY,
            $timeout,
            $route,
            $started
        );
        try {
            $answer = self::answer($response);
        } catch (CloudFailure $failure) {
            throw $this->failed($route, $started, $failure);
        }
        $this->succeeded($route, $answer->status, $started);

        return $answer;
    }

    /**
     * Reads bytes `$from` to `$to` (inclusive) of a file the dashboard API serves, with a `Range` request and the site
     * key, and returns the answer as received (206 or 200, the body undecoded). An error answer is classified as for
     * dashboard().
     *
     * @param string      $path    The path, starting with `/`.
     * @param int         $from    The first byte.
     * @param int         $to      The last byte.
     * @param float       $timeout Seconds.
     * @param string|null $ifRange The file's `ETag`: a file that changed is answered whole (200).
     * @throws CloudFailure When the call did not succeed.
     */
    public function download(string $path, int $from, int $to, float $timeout, ?string $ifRange = null): RemoteResponse
    {
        $route = 'GET ' . $path;
        $started = ($this->timer)();
        $headers = ['Range' => 'bytes=' . $from . '-' . $to] + (null === $ifRange ? [] : ['If-Range' => $ifRange]);
        $response = $this->transmit('GET', $path, [], $headers, null, self::AUTH_SITE_KEY, $timeout, $route, $started);
        if (!$response->successful()) {
            try {
                self::answer($response);
            } catch (CloudFailure $failure) {
                throw $this->failed($route, $started, $failure);
            }
        }
        $this->succeeded($route, $response->status, $started);

        return $response;
    }

    /**
     * Sends an anonymous GET to the public API, as a visitor's browser would, and returns the answer whatever its
     * status, headers included (the connection test reads the CORS headers). `X-Client-Id` is added.
     *
     * @param string                $path    The path, starting with `/`.
     * @param array<string, string> $headers More request headers (`Origin`).
     * @param array<string, string> $query   Query parameters (not recorded in the status).
     * @param float|null            $timeout Seconds; READ_TIMEOUT when null.
     * @throws CloudFailure When no answer arrived (UNAVAILABLE) or the public API URL is unknown.
     */
    public function publicGet(string $path, array $headers, array $query = [], ?float $timeout = null): RemoteResponse
    {
        if ('' === $this->connection->publicApiUrl) {
            throw new CloudFailure(CloudFailure::REFUSED, 'public_api_unknown');
        }
        $route = 'GET public ' . $path;
        $started = ($this->timer)();
        try {
            $response = $this->http->request(
                'GET',
                $this->connection->publicApiUrl . $path
                    . ([] === $query ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)),
                ['Accept' => 'application/json', 'X-Client-Id' => $this->connection->cid] + $headers,
                null,
                $timeout ?? self::READ_TIMEOUT,
                $this->publicOnly
            );
        } catch (RemoteFailure $failure) {
            $this->record($route, 0, $started, self::transportCode($failure->getMessage()));
            throw new CloudFailure(CloudFailure::UNAVAILABLE, self::transportCode($failure->getMessage()));
        }
        $error = $response->successful() ? null : 'http_' . $response->status;
        $this->record($route, $response->status, $started, $error);
        if ($response->successful()) {
            ++$this->answered;
        }

        return $response;
    }

    /**
     * Sends one request to the dashboard API, signed, with `Accept` and `X-Client-Id`; a GET is sent again once when
     * no answer arrived. Returns the answer whatever its status.
     *
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers More request headers.
     * @throws CloudFailure UNAVAILABLE when no answer arrived; AUTH without a credential (both recorded).
     */
    private function transmit(
        string $method,
        string $path,
        array $query,
        array $headers,
        ?string $body,
        string $auth,
        float $timeout,
        string $route,
        float $started
    ): RemoteResponse {
        $url = $this->connection->dashboardApiUrl . $path
            . ([] === $query ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        for ($attempt = 1;; ++$attempt) {
            try {
                $token = $this->token($auth);
            } catch (CloudFailure $failure) {
                throw $this->failed($route, $started, $failure);
            }
            $sent = [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'X-Client-Id' => $this->connection->cid,
            ] + $headers;
            try {
                return $this->http->request($method, $url, $sent, $body, $timeout, $this->publicOnly);
            } catch (RemoteFailure $failure) {
                if ('GET' !== $method || $attempt >= 2) {
                    $code = self::transportCode($failure->getMessage());
                    $this->record($route, 0, $started, $code);
                    throw new CloudFailure(CloudFailure::UNAVAILABLE, $code);
                }
            }
        }
    }

    /**
     * Records a classified failure (and the tenant's state it reveals) and returns it, for the caller to throw.
     */
    private function failed(string $route, float $started, CloudFailure $failure): CloudFailure
    {
        $this->record($route, $failure->status, $started, $failure->errorCode);
        if (CloudFailure::SUSPENDED === $failure->kind) {
            $this->recordTenant(CloudStatus::TENANT_SUSPENDED);
        }
        if (CloudFailure::READ_ONLY === $failure->kind) {
            $this->recordTenant(CloudStatus::TENANT_READ_ONLY);
        }

        return $failure;
    }

    /**
     * Records a successful answer.
     */
    private function succeeded(string $route, int $status, float $started): void
    {
        $this->record($route, $status, $started, null);
        ++$this->answered;
    }

    /**
     * A signed token for the request.
     *
     * @throws CloudFailure AUTH when the connection holds no credential the route accepts.
     */
    private function token(string $auth): string
    {
        $key = $this->connection->siteKey;
        if (null !== $key) {
            return $this->signer->siteKey($key, $this->connection->cid);
        }
        $integration = self::AUTH_INTEGRATION === $auth || $this->allowIntegrationJwt;
        if ($integration && $this->connection->widgetSecret->hasValue()) {
            return $this->signer->integration($this->connection->widgetSecret, $this->connection->cid);
        }

        throw new CloudFailure(CloudFailure::AUTH, 'site_key_missing');
    }

    /**
     * The successful answer, or the classified failure.
     *
     * @throws CloudFailure
     */
    private static function answer(RemoteResponse $response): CloudAnswer
    {
        $status = $response->status;
        $body = '' === trim($response->body) ? [] : ResponseExpander::decode($response->body);
        if ($response->successful()) {
            if (null === $body) {
                throw new CloudFailure(CloudFailure::UNAVAILABLE, 'invalid_response', $status);
            }

            return new CloudAnswer($status, $body);
        }
        $body ??= [];
        $message = is_string($body['error'] ?? null) ? $body['error']
            : (is_string($body['message'] ?? null) ? $body['message'] : '');
        $cloudCode = is_string($body['code'] ?? null) ? $body['code'] : null;
        $code = 'http_' . $status;
        if (403 === $status && CloudFailure::TENANT_SUSPENDED_CODE === $cloudCode) {
            throw new CloudFailure(CloudFailure::SUSPENDED, $code, $status, $message, $cloudCode);
        }
        if (403 === $status && CloudFailure::TENANT_READ_ONLY_CODE === $cloudCode) {
            throw new CloudFailure(CloudFailure::READ_ONLY, $code, $status, $message, $cloudCode);
        }
        if (401 === $status || (403 === $status && null !== $cloudCode && str_starts_with($cloudCode, 'site_key_'))) {
            throw new CloudFailure(CloudFailure::AUTH, $code, $status, $message, $cloudCode);
        }
        if (429 === $status || $status >= 500 || $status < 400) {
            $retry = $response->header('Retry-After');
            $retryAfter = null !== $retry && ctype_digit(trim($retry)) ? (int) trim($retry) : null;
            throw new CloudFailure(CloudFailure::UNAVAILABLE, $code, $status, '', $cloudCode, $retryAfter);
        }

        $failure = new CloudFailure(CloudFailure::REFUSED, $code, $status, $message, $cloudCode);
        if (is_int($body['received'] ?? null)) {
            $failure->details['received'] = $body['received'];
        }
        if (is_array($body['import'] ?? null)) {
            $failure->details['import'] = $body['import'];
        }

        throw $failure;
    }

    /**
     * Records a call in the status option.
     */
    private function record(string $route, int $status, float $started, ?string $error): void
    {
        $now = ($this->timer)();
        $this->status->recordCall($route, $status, (int) round(($now - $started) * 1000), $error, (int) $now);
    }

    /**
     * The status code of a transport failure, from WordPress's (cURL's) message.
     */
    private static function transportCode(string $message): string
    {
        if (str_contains($message, 'A valid URL was not provided')) {
            return 'url_refused';
        }
        if (1 !== preg_match('/cURL error (\d+)/', $message, $match)) {
            return stripos($message, 'timed out') !== false ? 'timeout' : 'network';
        }
        $number = (int) $match[1];
        if (28 === $number) {
            return 'timeout';
        }
        if (6 === $number) {
            return 'dns';
        }

        return in_array($number, self::TLS_ERRORS, true) ? 'tls' : 'network';
    }
}
