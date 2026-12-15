<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use JsonException;
use Quelora\Comments\Infrastructure\Settings\JsValue;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * A pack's `manifest.json` (specs/gamification.md §7.1): `{"version": "1.0", "items": [ … ], "pack": { … }}`. The
 * version's major number must be 1, the items a list of at most 5,000 entries (each checked later, on its own, by
 * PackItems), and the optional `pack` block names the pack: `id`, `name`, `version`, `author`, `license` and `url`,
 * each text, the address `https` only; a block that breaks these rules is left out with a warning, never refusing the
 * pack (the cloud ignores the block).
 */
final class PackManifest
{
    /** Longest text of the `pack` block. */
    private const TEXT = 191;

    /**
     * @param list<mixed>               $items    The items as the manifest lists them.
     * @param array<string, string>|null $pack     The `pack` block, checked; null without one.
     * @param list<string>              $warnings Codes of what was left out (`invalid_pack_block`).
     */
    public function __construct(public array $items, public ?array $pack, public array $warnings = [])
    {
    }

    /**
     * Reads and checks a manifest.
     *
     * @throws PackRefused INVALID_MANIFEST, UNSUPPORTED_VERSION, TOO_MANY_ITEMS, MANIFEST_TOO_LARGE.
     */
    public static function parse(string $json, PackLimits $limits): self
    {
        if (strlen($json) > $limits->manifestBytes) {
            throw PackRefused::because(PackRefused::MANIFEST_TOO_LARGE);
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw PackRefused::because(PackRefused::INVALID_MANIFEST);
        }
        if (!is_array($data) || JsValue::isList($data)) {
            throw PackRefused::because(PackRefused::INVALID_MANIFEST);
        }
        $version = $data['version'] ?? null;
        if (is_int($version) || is_float($version)) {
            $version = (string) $version;
        }
        if (!is_string($version) || 1 !== preg_match('/^(\d{1,4})(?:\.\d{1,4}){0,2}$/D', $version, $match)) {
            throw PackRefused::because(PackRefused::INVALID_MANIFEST);
        }
        if (1 !== (int) $match[1]) {
            throw PackRefused::because(PackRefused::UNSUPPORTED_VERSION);
        }
        $items = $data['items'] ?? null;
        if (!is_array($items) || ([] !== $items && !JsValue::isList($items))) {
            throw PackRefused::because(PackRefused::INVALID_MANIFEST);
        }
        if (count($items) > $limits->items) {
            throw PackRefused::because(PackRefused::TOO_MANY_ITEMS);
        }
        $warnings = [];
        $pack = null;
        if (array_key_exists('pack', $data) && null !== $data['pack']) {
            $pack = self::pack($data['pack']);
            if (null === $pack) {
                $warnings[] = 'invalid_pack_block';
            }
        }

        return new self(array_values($items), $pack, $warnings);
    }

    /**
     * The checked `pack` block, or null when it breaks the rules.
     *
     * @return array<string, string>|null
     */
    private static function pack(mixed $block): ?array
    {
        if (!is_array($block) || ([] !== $block && JsValue::isList($block))) {
            return null;
        }
        $pack = [];
        foreach (['id', 'name', 'version', 'author', 'license', 'url'] as $key) {
            $value = $block[$key] ?? null;
            if (null === $value) {
                continue;
            }
            if (
                !is_string($value) || '' === trim($value) || mb_strlen($value, 'UTF-8') > self::TEXT
                || !mb_check_encoding($value, 'UTF-8') || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)
            ) {
                return null;
            }
            $pack[$key] = trim($value);
        }
        if (isset($pack['url'])) {
            $parts = wp_parse_url($pack['url']);
            if (
                !is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || '' === ($parts['host'] ?? '')
                || isset($parts['user']) || isset($parts['pass'])
            ) {
                return null;
            }
        }

        return [] === $pack ? null : $pack;
    }
}
