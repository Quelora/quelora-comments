<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use InvalidArgumentException;

/**
 * The only source of the plugin's table names.
 *
 * SQL never takes a table name from input: it asks this registry (docs/conventions.md, security rules). Base names
 * match specs/schema.sql; the WordPress prefix is the site's, so each site of a network has its own tables.
 */
final class TableRegistry
{
    public const POSTS = 'quelora_posts';
    public const PROFILES = 'quelora_profiles';
    public const COMMENTS = 'quelora_comments';
    public const PROFILE_LIKES = 'quelora_profile_likes';
    public const PROFILE_BOOKMARKS = 'quelora_profile_bookmarks';
    public const PROFILE_SHARES = 'quelora_profile_shares';
    public const PROFILE_BLOCKS = 'quelora_profile_blocks';
    public const REPORTS = 'quelora_reports';
    public const REPORT_ENTRIES = 'quelora_report_entries';
    public const ACTIVITIES = 'quelora_activities';
    public const JOBS = 'quelora_jobs';
    public const COMMENT_TRANSLATES = 'quelora_comment_translates';
    public const COMMENT_IMPORTS = 'quelora_comment_imports';
    public const RATE_EVENTS = 'quelora_rate_events';
    public const PROFILE_FOLLOWERS = 'quelora_profile_followers';
    public const PROFILE_FOLLOW_REQUESTS = 'quelora_profile_follow_requests';
    public const USAGE = 'quelora_usage';
    public const PUSH_SUBSCRIPTIONS = 'quelora_push_subscriptions';

    public const COMMENT_AUDIOS = 'quelora_comment_audios';

    /**
     * Base names, without the WordPress prefix, in creation order.
     *
     * @var list<string>
     */
    private const BASE_NAMES = [
        self::POSTS,
        self::PROFILES,
        self::COMMENTS,
        self::PROFILE_LIKES,
        self::PROFILE_BOOKMARKS,
        self::PROFILE_SHARES,
        self::PROFILE_BLOCKS,
        self::REPORTS,
        self::REPORT_ENTRIES,
        self::ACTIVITIES,
        self::JOBS,
        self::COMMENT_TRANSLATES,
        self::COMMENT_IMPORTS,
        self::RATE_EVENTS,
        self::PROFILE_FOLLOWERS,
        self::PROFILE_FOLLOW_REQUESTS,
        self::USAGE,
        self::PUSH_SUBSCRIPTIONS,
        self::COMMENT_AUDIOS,
    ];

    /**
     * @param string $prefix The site's table prefix ($wpdb->prefix).
     */
    public function __construct(private string $prefix)
    {
    }

    /**
     * Full name of one table, from its base name (one of this class's constants).
     *
     * @throws InvalidArgumentException When the base name is not a plugin table.
     */
    public function name(string $base): string
    {
        if (!in_array($base, self::BASE_NAMES, true)) {
            $message = sprintf('Unknown table "%s".', $base);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new InvalidArgumentException($message);
        }

        return $this->prefix . $base;
    }

    /**
     * Full names of every plugin table for the current site.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return array_map(fn (string $base): string => $this->prefix . $base, self::BASE_NAMES);
    }

    /**
     * Base names of every plugin table.
     *
     * @return list<string>
     */
    public static function baseNames(): array
    {
        return self::BASE_NAMES;
    }
}
