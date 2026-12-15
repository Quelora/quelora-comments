<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Post;

use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * What a post stores of its configuration: only its own overrides of the site's effective post configuration
 * (decision D71). The effective configuration of the post is resolved when it is read (EffectivePostConfig), so a
 * field the post does not override follows the site's defaults, including later changes to them.
 */
final class PostOverrides
{
    /**
     * The overrides a post stores after a save (`PUT /client/upsert-post`, specs/admin-api.md P3, §4.4).
     *
     * The incoming tree is merged over the post's current effective configuration and sanitized (PostConfig, which
     * repairs instead of rejecting). The original merged over the Post.config defaults, which made every field the
     * request left out a copy of a default; with D71 that copy would become an override, so a field the request
     * leaves out keeps its value instead, inherited or overridden. Then only the paths whose value differs from the
     * site's effective value are kept: a field set back to the site's value follows the site again.
     *
     * @param array<mixed> $site     The site layer, SitePostConfigStore::current().
     * @param array<mixed> $stored   The post's stored overrides.
     * @param array<mixed> $incoming The request's `config` object.
     *
     * @return array<mixed> The overrides to store; `[]` when the post follows the site in everything.
     */
    public static function afterSave(array $site, array $stored, array $incoming): array
    {
        $current = EffectivePostConfig::resolve($site, $stored);
        $next = PostConfig::validate(ConfigTree::merge($current, $incoming));

        return self::between($next, EffectivePostConfig::resolve($site, []));
    }

    /**
     * The paths of $config whose value differs from $base: objects are compared key by key, lists and scalars as a
     * whole.
     *
     * @param array<mixed> $config A complete, sanitized tree.
     * @param array<mixed> $base   The tree it is compared with.
     *
     * @return array<mixed>
     */
    public static function between(array $config, array $base): array
    {
        $diff = [];
        foreach ($config as $key => $value) {
            $other = $base[$key] ?? null;
            if (self::isObject($value) && self::isObject($other)) {
                $nested = self::between($value, $other);
                if ([] !== $nested) {
                    $diff[$key] = $nested;
                }
                continue;
            }
            if (!array_key_exists($key, $base) || !self::same($value, $other)) {
                $diff[$key] = $value;
            }
        }

        return $diff;
    }

    /**
     * JSON equality: numbers by value (`200` and `200.0` are one JSON number), everything else strictly.
     */
    private static function same(mixed $value, mixed $other): bool
    {
        if (JsValue::isNumber($value) && JsValue::isNumber($other)) {
            return (float) $value === (float) $other;
        }

        return $value === $other;
    }

    /**
     * Whether a decoded value is a non-empty JSON object (an empty array cannot be told apart, and compares whole).
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && [] !== $value && !JsValue::isList($value);
    }
}
