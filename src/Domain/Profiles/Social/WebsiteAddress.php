<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles\Social;

use Closure;

/**
 * The one free address of members' social accounts, the website (plan specs/social-accounts.md §2.3): `https`, at
 * most 200 characters, no user name or password, no port other than the default, a host name (not an IP address)
 * with a dot and a top-level domain of letters, no punycode label, no network's or link shortener's host, and no
 * lookalike of a network's name. WordPress's own check of remote addresses (`wp_http_validate_url()`, no private or
 * reserved addresses) is given by the caller, so these rules stay testable without WordPress.
 */
final class WebsiteAddress
{
    /** The longest address. */
    public const MAX_LENGTH = 200;

    /** Hosts that have their own field, or hide where they lead. */
    private const BLOCKED_HOSTS = [
        'instagram.com',
        'x.com',
        'twitter.com',
        't.co',
        'tiktok.com',
        'youtube.com',
        'youtu.be',
        'linkedin.com',
        'lnkd.in',
        'wa.me',
        'whatsapp.com',
        'bit.ly',
        'tinyurl.com',
    ];

    /** Network names a host may not imitate. */
    private const BRANDS = ['instagram', 'tiktok', 'youtube', 'linkedin', 'whatsapp', 'twitter'];

    /**
     * The refusal of a trimmed address (`too_long` or `invalid`), or null when it is accepted.
     *
     * @param (Closure(string): bool)|null $remote WordPress's check of a remote address; null skips it (the
     *                                              stored values read back, and the prefill).
     */
    public static function refusal(string $value, ?Closure $remote = null): ?string
    {
        if (mb_strlen($value, 'UTF-8') > self::MAX_LENGTH) {
            return SocialNetworks::TOO_LONG;
        }
        // ASCII only, no space or control character, no quote or angle bracket.
        if (1 !== preg_match('#^https://[\x21-\x7E]+$#iD', $value) || 1 === preg_match('/["\'<>\\\\`]/', $value)) {
            return SocialNetworks::INVALID;
        }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || 'https' !== strtolower($parts['scheme'] ?? '')) {
            return SocialNetworks::INVALID;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return SocialNetworks::INVALID;
        }
        if (isset($parts['port']) && 443 !== $parts['port']) {
            return SocialNetworks::INVALID;
        }
        $host = strtolower($parts['host'] ?? '');
        if (null !== self::hostRefusal($host)) {
            return SocialNetworks::INVALID;
        }
        if (null !== $remote && !$remote($value)) {
            return SocialNetworks::INVALID;
        }

        return null;
    }

    /**
     * A host reduced to its look: lowercase, `rn` as `m`, `vv` as `w`, `0` as `o`, `1`, `l` and `|` as `i`, `5` as
     * `s`.
     */
    public static function skeleton(string $text): string
    {
        $look = str_replace(['rn', 'vv'], ['m', 'w'], strtolower($text));

        return strtr($look, ['0' => 'o', '1' => 'i', 'l' => 'i', '|' => 'i', '5' => 's']);
    }

    /**
     * The refusal of a host, or null.
     */
    private static function hostRefusal(string $host): ?string
    {
        if (
            '' === $host
            || str_contains($host, ':')
            || str_starts_with($host, '[')
            || 1 === preg_match('/^[0-9.]+$/D', $host)
        ) {
            return SocialNetworks::INVALID;
        }
        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return SocialNetworks::INVALID;
        }
        foreach ($labels as $label) {
            if ('' === $label || str_starts_with($label, 'xn--') || 1 !== preg_match('/^[a-z0-9-]+$/D', $label)) {
                return SocialNetworks::INVALID;
            }
        }
        if (1 !== preg_match('/^[a-z]{2,63}$/D', (string) end($labels))) {
            return SocialNetworks::INVALID;
        }
        foreach (self::BLOCKED_HOSTS as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                return SocialNetworks::INVALID;
            }
        }
        $look = self::skeleton($host);
        foreach (self::BRANDS as $brand) {
            if (str_contains($look, self::skeleton($brand))) {
                return SocialNetworks::INVALID;
            }
        }

        return null;
    }
}
