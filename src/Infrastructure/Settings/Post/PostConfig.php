<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Post;

use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsDate;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * The per-post configuration tree (`Post.config`): its defaults and the sanitizer every write applies
 * (specs/data-model.md §10, `defaultConfig` and `validateConfig` of `quelora-common/models/Post.js`).
 *
 * The sanitizer never rejects: unknown keys are dropped and invalid values replaced by their defaults.
 */
final class PostConfig
{
    /**
     * `Post.getDefaultConfig()`, in declaration order (the sanitizer's output follows it).
     *
     * One difference from the original: `tags` is `[]` instead of the demo value `["deporte","futbol"]` (D16).
     */
    public const DEFAULTS = [
        'visibility' => 'public',
        'comment_status' => 'open',
        'interaction' => [
            'allow_comments' => true,
            'allow_likes' => true,
            'allow_shares' => true,
            'allow_replies' => true,
            'allow_bookmarks' => true,
            'allow_quotes' => true,
        ],
        'moderation' => [
            'enable_toxicity_filter' => true,
            'enable_content_moderation' => true,
            'moderation_prompt' => '',
            'banned_words' => [],
        ],
        'limits' => [
            'post_text' => 1000,
            'comment_text' => 200,
            'reply_text' => 200,
        ],
        'tags' => [],
        'category' => 'General',
        'publish_schedule' => [
            'immediate' => true,
            'scheduled_time' => '2100-12-31T23:59:59Z',
        ],
        'notifications' => [
            'notify_followers' => false,
            'notify_mentions' => false,
        ],
        'editing' => [
            'allow_delete' => true,
            'allow_edits' => true,
            'edit_time_limit' => 5,
        ],
        'language' => [
            'post_language' => 'en',
            'auto_translate' => false,
        ],
        'expiration' => [
            'enable' => true,
            'expire_at' => '2100-12-31T23:59:59Z',
        ],
        'audio' => [
            'enable_mic_transcription' => false,
            'save_comment_audio' => false,
            'max_recording_seconds' => 60,
            'bitrate' => 16000,
        ],
        'liveMode' => [
            'isLiveActive' => false,
            'startTime' => null,
            'maxClients' => 300,
        ],
        'comments' => [
            'allowGif' => false,
        ],
    ];

    /**
     * `PostConfig::validate($config)`, exactly as specs/data-model.md §10.3 specifies it.
     *
     * Objects are expected decoded as associative arrays. `{}` and `[]` are then both an empty array; the difference
     * would only matter for `tags` and `banned_words`, whose default is `[]` either way.
     *
     * @param mixed $config Decoded JSON, typically an array.
     *
     * @return array<string, mixed> A complete tree, keys in declaration order.
     */
    public static function validate(mixed $config): array
    {
        // JS `if (!config)`; any other non-object has none of the keys, which gives the defaults as well.
        if (!is_array($config)) {
            return self::DEFAULTS;
        }

        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = array_key_exists($key, $config) ? self::value($key, $config[$key], $default) : $default;
        }

        return $out;
    }

    /**
     * The sanitized value of one top-level key that is present in the input.
     */
    private static function value(string $key, mixed $value, mixed $default): mixed
    {
        switch ($key) {
            case 'visibility':
                return in_array($value, ['public', 'private', 'followers'], true) ? $value : $default;
            case 'comment_status':
                return in_array($value, ['open', 'closed'], true) ? $value : $default;
            case 'category':
                return self::stringUpTo($value, 50) ? $value : $default;
            case 'tags':
                return JsValue::isArray($value)
                    ? array_slice(self::stringsUpTo($value, 30), 0, 10)
                    : $default;
        }

        // Every other key holds an object. JS `typeof v === 'object' && v !== null` is also true for arrays, which
        // then yield every sub-default because they have none of the keys.
        if (!is_array($value) || !is_array($default)) {
            return $default;
        }

        $out = [];
        foreach ($default as $sub => $subDefault) {
            if (!array_key_exists($sub, $value)) {
                // liveMode reads the keys without hasOwnProperty, which makes no difference for JSON input.
                $out[$sub] = $subDefault;
                continue;
            }
            $out[$sub] = self::subValue($key, (string) $sub, $value[$sub], $subDefault);
        }

        return $out;
    }

    /**
     * The sanitized value of a sub-key that is present in the input.
     */
    private static function subValue(string $key, string $sub, mixed $value, mixed $default): mixed
    {
        if ('moderation' === $key && 'banned_words' === $sub) {
            // The one sub-key that is filtered rather than accepted or replaced.
            return JsValue::isArray($value) ? self::stringsUpTo($value, 50) : $default;
        }

        return self::accepts($key . '.' . $sub, $value) ? $value : $default;
    }

    /**
     * Whether a sub-key's value passes the original rule for it.
     */
    private static function accepts(string $path, mixed $value): bool
    {
        switch ($path) {
            case 'moderation.moderation_prompt':
                return self::stringUpTo($value, 200);
            case 'limits.post_text':
            case 'limits.comment_text':
            case 'limits.reply_text':
            case 'audio.bitrate':
                return JsValue::isNumber($value) && $value > 0;
            case 'editing.edit_time_limit':
            case 'audio.max_recording_seconds':
                return JsValue::isNumber($value) && $value >= 0;
            case 'publish_schedule.scheduled_time':
            case 'expiration.expire_at':
            case 'liveMode.startTime':
                return is_string($value) && JsDate::parses($value);
            case 'language.post_language':
                return self::stringUpTo($value, 10);
            case 'liveMode.maxClients':
                return JsValue::isNumber($value);
        }

        // Every remaining sub-key has a boolean default and a strict boolean rule.
        return is_bool($value);
    }

    private static function stringUpTo(mixed $value, int $max): bool
    {
        return is_string($value) && JsString::length($value) <= $max;
    }

    /**
     * The strings of a list no longer than $max UTF-16 units, in order.
     *
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private static function stringsUpTo(array $values, int $max): array
    {
        $kept = [];
        foreach ($values as $item) {
            if (self::stringUpTo($item, $max)) {
                $kept[] = $item;
            }
        }

        return $kept;
    }
}
