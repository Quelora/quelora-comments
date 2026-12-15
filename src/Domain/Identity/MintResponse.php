<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * The answer of the token mint endpoint: an HTTP status and the JSON body of `wp_send_json()`.
 *
 * @immutable
 */
final class MintResponse
{
    /**
     * @param int                  $status HTTP status.
     * @param array<string, mixed> $body   `{"success": true, "data": {...}}` or `{"success": false}`.
     */
    private function __construct(public int $status, public array $body)
    {
    }

    /**
     * A token for the current user (specs/widget-integration.md §7.2, decision D143).
     *
     * `expiresIn` is the lifetime in seconds: the loader computes the expiry from its own clock, so a browser whose
     * clock differs from the server's neither renews too late nor stores a token the widget takes as expired.
     * `expiresAt` (epoch milliseconds, server clock) stays for readers of the original shape. `hint` is the login's
     * discriminator (LoginDiscriminator), '' when unknown: the loader reuses the token only while the hint cookie
     * carries the same value.
     *
     * @param IssuedToken $token     The token.
     * @param string      $logoutUrl WordPress's logout URL.
     * @param string      $hint      The login's discriminator, or ''.
     */
    public static function issued(IssuedToken $token, string $logoutUrl, string $hint = ''): self
    {
        return new self(200, [
            'success' => true,
            'data' => [
                'token' => $token->token,
                'expiresAt' => $token->expiresAt,
                'expiresIn' => $token->expiresIn,
                'sub' => $token->author,
                'logoutUrl' => $logoutUrl,
                'hint' => $hint,
            ],
        ]);
    }

    /**
     * A refusal. The body says nothing about the reason; the status does.
     */
    public static function refused(int $status): self
    {
        return new self($status, ['success' => false]);
    }

    /**
     * Debug output hides the token.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'success' => $this->body['success'] ?? false];
    }
}
