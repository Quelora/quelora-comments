<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

/**
 * Cloudflare Turnstile (`_verifyTurnstileToken`, specs/services.md §12.2): `success` is the whole verdict.
 *
 * The answer's `hostname` must be one of the site's (SiteVerify, finding S-18; the original did not compare it), except
 * with Cloudflare's test secrets, whose answers name `example.com`. The `action` is not checked.
 */
final class TurnstileVerifier extends SiteVerify
{
    /** The siteverify endpoint. */
    // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A server-side API call, not an asset.
    public const URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * Cloudflare's test secrets: always passes, always fails, and "token already spent".
     *
     * (Cloudflare's Turnstile testing documentation.)
     */
    public const TEST_SECRETS = [
        '1x0000000000000000000000000000000AA',
        '2x0000000000000000000000000000000AA',
        '3x0000000000000000000000000000000AA',
    ];

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'Turnstile';
    }

    /**
     * {@inheritDoc}
     */
    protected function url(): string
    {
        return self::URL;
    }

    /**
     * {@inheritDoc}
     */
    protected function testSecrets(): array
    {
        return self::TEST_SECRETS;
    }

    /**
     * {@inheritDoc}
     */
    protected function judge(array $answer): CaptchaVerdict
    {
        return CaptchaVerdict::pass();
    }
}
