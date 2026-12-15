<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;

/**
 * The settings a stored secret is sent to (finding S-12, decision D132): a key whose endpoint an administrator can
 * type travels only to the endpoint it was entered with. The mask (decision D46) stands for the stored key only while
 * those settings are unchanged; with a new endpoint the key must be typed again, so a stored key never goes to an
 * address its owner did not give it to.
 *
 * - `toxicity.providerDetails.<provider>.apiKey`: that provider's `url`;
 * - the legacy flat `toxicity.apiKey`: the flat `url` (without one, the selected provider's fixed default address);
 * - `giphy.apiKey`: `searchUrl` and `trendingUrl`.
 *
 * The other secrets go to fixed addresses.
 */
final class SecretEndpoints
{
    /** The refusal of a masked key whose endpoint changed. */
    public const RETYPE = 'Enter the API key again to use it with a new URL.';

    /**
     * Refuses a tree (a settings save, a provider test's form) that keeps a stored key, through the mask, while
     * changing where that key is sent.
     *
     * @param array<mixed> $tree   The submitted modules, secrets possibly masked.
     * @param array<mixed> $stored The stored modules the mask stands for.
     *
     * @throws InvalidSettings With RETYPE.
     */
    public static function check(array $tree, array $stored): void
    {
        foreach (SecretFields::in($tree) as $path) {
            if (Secret::isMask(ConfigTree::get($tree, $path)) && self::moved($tree, $stored, $path)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; a JSON error field.
                throw InvalidSettings::because(self::RETYPE);
            }
        }
    }

    /**
     * Whether a setting the secret at $path is sent to differs between the two trees.
     *
     * @param array<mixed> $tree
     * @param array<mixed> $stored
     * @param list<string> $path
     */
    public static function moved(array $tree, array $stored, array $path): bool
    {
        foreach (self::endpoints($path) as $endpoint) {
            if (self::text(ConfigTree::get($tree, $endpoint)) !== self::text(ConfigTree::get($stored, $endpoint))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The settings the secret at $path is sent to.
     *
     * @param list<string> $path
     * @return list<list<string>>
     */
    private static function endpoints(array $path): array
    {
        if (['toxicity', 'apiKey'] === $path) {
            return [['toxicity', 'url']];
        }
        if (['giphy', 'apiKey'] === $path) {
            return [['giphy', 'searchUrl'], ['giphy', 'trendingUrl']];
        }
        if (4 === count($path) && 'toxicity' === $path[0] && 'providerDetails' === $path[1]) {
            return [['toxicity', 'providerDetails', $path[2], 'url']];
        }

        return [];
    }

    /**
     * A setting as compared: a string trimmed, nothing (or null) as `""`, anything else as JSON.
     */
    private static function text(mixed $value): string
    {
        if (null === $value) {
            return '';
        }
        if (is_string($value)) {
            return trim($value);
        }

        return (string) json_encode($value);
    }
}
