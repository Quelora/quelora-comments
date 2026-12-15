<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles\Social;

/**
 * The networks of members' social accounts (decision D145, plan specs/social-accounts.md §2): what a member may type
 * for each, and the link the plugin builds from it. A member never writes a URL, except the website (WebsiteAddress):
 * they type a handle (WhatsApp: a number), and the link is a fixed prefix and that handle.
 *
 * A value is checked in ASCII only, so a URL (`:` and `/`), markup, quotes, spaces and every non-ASCII lookalike
 * letter fail on the character set alone. Networks whose handles may hold a dot also refuse a handle that ends like an
 * address (`name.com`), so a handle cannot read like a link where it is shown.
 */
final class SocialNetworks
{
    /** The networks, in the order they are shown everywhere. */
    public const NETWORKS = ['instagram', 'x', 'tiktok', 'youtube', 'linkedin', 'website', 'whatsapp'];

    public const WEBSITE = 'website';

    public const WHATSAPP = 'whatsapp';

    /** The network is not checked by the administrator. */
    public const NOT_ALLOWED = 'not_allowed';

    /** The value is longer than the network accepts. */
    public const TOO_LONG = 'too_long';

    /** The value is not a handle, a number or an address of the network. */
    public const INVALID = 'invalid';

    /** The longest value accepted in any field, before normalization. */
    public const MAX_RAW = 200;

    /**
     * Per handle network: the characters a value may hold, the pattern of an accepted value, its longest length,
     * whether a domain-like value is refused, and the link's prefix.
     *
     * @var array<string, array{chars: string, pattern: string, max: int, domainLike: bool, base: string}>
     */
    private const HANDLES = [
        'instagram' => [
            'chars' => '/^[A-Za-z0-9._]+$/D',
            'pattern' => '/^(?!\.)(?!.*\.\.)(?!.*\.$)[A-Za-z0-9._]{1,30}$/D',
            'max' => 30,
            'domainLike' => true,
            'base' => 'https://instagram.com/',
        ],
        'x' => [
            'chars' => '/^[A-Za-z0-9_]+$/D',
            'pattern' => '/^[A-Za-z0-9_]{1,15}$/D',
            'max' => 15,
            'domainLike' => false,
            'base' => 'https://x.com/',
        ],
        'tiktok' => [
            'chars' => '/^[A-Za-z0-9._]+$/D',
            'pattern' => '/^(?!.*\.$)[A-Za-z0-9._]{2,24}$/D',
            'max' => 24,
            'domainLike' => true,
            'base' => 'https://www.tiktok.com/@',
        ],
        'youtube' => [
            'chars' => '/^[A-Za-z0-9._-]+$/D',
            'pattern' => '/^[A-Za-z0-9._-]{3,30}$/D',
            'max' => 30,
            'domainLike' => true,
            'base' => 'https://www.youtube.com/@',
        ],
        'linkedin' => [
            'chars' => '/^[A-Za-z0-9-]+$/D',
            'pattern' => '/^[A-Za-z0-9-]{3,100}$/D',
            'max' => 100,
            'domainLike' => false,
            'base' => 'https://www.linkedin.com/in/',
        ],
        'whatsapp' => [
            'chars' => '/^[0-9]+$/D',
            'pattern' => '/^[1-9][0-9]{7,14}$/D',
            'max' => 15,
            'domainLike' => false,
            'base' => 'https://wa.me/',
        ],
    ];

    /** A handle ending like an address. */
    private const DOMAIN_LIKE =
        '/\.(com|net|org|io|co|me|ly|app|dev|info|biz|xyz|link|site|online|shop|top|ru|cn|tk)$/iD';

    /**
     * Whether a key names a network.
     */
    public static function isNetwork(mixed $network): bool
    {
        return is_string($network) && in_array($network, self::NETWORKS, true);
    }

    /**
     * A typed value normalized: trimmed; one leading `@` removed for a handle; spaces, `-`, `.`, `(`, `)` and one
     * leading `+` removed for a number. Nothing else changes (no case folding, no Unicode normalization).
     */
    public static function normalize(string $network, string $raw): string
    {
        $value = trim($raw);
        if (self::WEBSITE === $network) {
            return $value;
        }
        if (self::WHATSAPP === $network) {
            $value = (string) preg_replace('/[\s\-.()]/', '', $value);

            return str_starts_with($value, '+') ? substr($value, 1) : $value;
        }

        return str_starts_with($value, '@') ? substr($value, 1) : $value;
    }

    /**
     * The refusal of a normalized handle or number, or null when it is accepted; an empty value is accepted (it
     * removes the account). Checked in this order: a character outside the network's set, the length, the pattern,
     * the domain-like rule. The website is WebsiteAddress's.
     */
    public static function handleRefusal(string $network, string $value): ?string
    {
        if (!isset(self::HANDLES[$network])) {
            return self::INVALID;
        }
        if ('' === $value) {
            return null;
        }
        $spec = self::HANDLES[$network];
        if (1 !== preg_match($spec['chars'], $value)) {
            return self::INVALID;
        }
        if (strlen($value) > $spec['max']) {
            return self::TOO_LONG;
        }
        if (1 !== preg_match($spec['pattern'], $value)) {
            return self::INVALID;
        }
        if ($spec['domainLike'] && 1 === preg_match(self::DOMAIN_LIKE, $value)) {
            return self::INVALID;
        }

        return null;
    }

    /**
     * The link of an accepted handle or number: the network's fixed prefix and the value. The website's link is its
     * address.
     */
    public static function url(string $network, string $value): string
    {
        if (self::WEBSITE === $network || !isset(self::HANDLES[$network])) {
            return $value;
        }

        return self::HANDLES[$network]['base'] . rawurlencode($value);
    }

    /**
     * The value as shown next to the network's name: the handle, `+` and the number for WhatsApp, the address
     * without `https://` and a trailing `/` for the website.
     */
    public static function display(string $network, string $value): string
    {
        if (self::WHATSAPP === $network) {
            return '+' . $value;
        }
        if (self::WEBSITE === $network) {
            return rtrim((string) preg_replace('#^https://#i', '', $value), '/');
        }

        return $value;
    }
}
