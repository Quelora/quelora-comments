<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

/**
 * Sends one encrypted push message to one subscription's push service (RFC 8030 §5): a POST of the RFC 8291 body
 * with the VAPID `Authorization` of RFC 8292, `Content-Encoding: aes128gcm`, `TTL` (how long the service keeps a
 * message for an offline browser) and `Urgency`.
 *
 * The request goes through WordPress's HTTP API as a POST (`wp_remote_request` with the method, which is what
 * `wp_remote_post` calls) with `reject_unsafe_urls` (WordPress resolves the host and refuses loopback, private and
 * link-local addresses and unusual ports), no redirect, and a short timeout. The endpoint is checked again
 * (PushEndpoint) before anything is sent.
 */
final class PushTransport
{
    /** Seconds to wait for a push service. */
    public const TIMEOUT = 10.0;

    /** Seconds a push service keeps a message for a browser that is offline: a day. */
    public const TTL = 86_400;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param RemoteHttp            $http      The HTTP client.
     * @param PayloadCipher         $cipher    Encrypts each message for its subscription.
     * @param PushEndpoint          $endpoints Endpoints the site may call.
     * @param (Closure(): int)|null $now       Unix time; time().
     */
    public function __construct(
        private RemoteHttp $http,
        private PayloadCipher $cipher,
        private PushEndpoint $endpoints,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * Sends `$message` (the JSON the service worker reads) to the subscription.
     *
     * @param string     $endpoint The subscription's endpoint.
     * @param string     $p256dh   Its public key, base64url.
     * @param string     $auth     Its authentication secret, base64url.
     * @param VapidToken $vapid    The site's signer.
     * @throws CryptoUnavailable When OpenSSL fails.
     * @throws InvalidArgumentException When the message is too long.
     */
    public function send(
        string $endpoint,
        string $p256dh,
        string $auth,
        string $message,
        VapidToken $vapid
    ): PushOutcome {
        $keys = SubscriptionKeys::from($p256dh, $auth);
        if (null === $keys || !$this->endpoints->accepts($endpoint)) {
            return new PushOutcome(PushOutcome::GONE);
        }
        $body = $this->cipher->encrypt($message, $keys->p256dh, $keys->auth);
        $headers = [
            'Authorization' => $vapid->header($endpoint, ($this->now)()),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => (string) self::TTL,
            'Urgency' => 'normal',
        ];
        try {
            $response = $this->http->request('POST', $endpoint, $headers, $body, self::TIMEOUT, true);
        } catch (RemoteFailure) {
            return new PushOutcome(PushOutcome::RETRY);
        }
        $status = $response->status;
        if ($status >= 200 && $status < 300) {
            return new PushOutcome(PushOutcome::SENT, $status);
        }
        if (404 === $status || 410 === $status) {
            return new PushOutcome(PushOutcome::GONE, $status);
        }
        if (429 === $status || $status >= 500) {
            return new PushOutcome(PushOutcome::RETRY, $status, $this->retryAfterMs($response->header('Retry-After')));
        }

        return new PushOutcome(PushOutcome::FAILED, $status);
    }

    /**
     * Milliseconds a `Retry-After` value asks to wait (seconds or an HTTP date), at most a day; null when absent.
     */
    private function retryAfterMs(?string $value): ?int
    {
        if (null === $value || '' === trim($value)) {
            return null;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            $seconds = (int) $value;
        } else {
            $at = strtotime($value);
            if (false === $at) {
                return null;
            }
            $seconds = max(0, $at - ($this->now)());
        }

        return min(RetryLater::MAX_MS, $seconds * 1000);
    }
}
