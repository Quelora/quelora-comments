<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

/**
 * The family of a route of the plugin's REST namespace (`/quelora/v1`), so the usage table counts a handful of
 * families instead of paths, which carry entities, comment ids and member ids (specs/usage-capacity.md §3.1).
 */
final class RouteFamily
{
    /** `/config`, `/health`: what the widget reads first. */
    public const CONFIG = 'config';

    /** Threads, nested comments and replies of a post (`/posts/…`). */
    public const THREADS = 'threads';

    /** `/posts/stats`: the counters of the posts a page shows. */
    public const STATS = 'stats';

    /** Writing, editing, deleting and reporting comments (`/comments/…`). */
    public const COMMENTS = 'comments';

    /** Likes, shares, bookmarks and the lists of likers. */
    public const REACTIONS = 'reactions';

    /** The notifications feed the widget polls (`/profile/following/activities`). */
    public const NOTIFICATIONS = 'notifications';

    /** Profiles, follows, blocks and member settings (`/profile/…`). */
    public const PROFILES = 'profiles';

    /** Routes that call an outside service: GIF search, translation, audio. */
    public const SERVICES = 'services';

    /** The gamification extension's routes. */
    public const GAMIFICATION = 'gamification';

    /** The admin app's routes (`/admin/…`). */
    public const ADMIN = 'admin';

    /** Any other route of the namespace. */
    public const OTHER = 'other';

    /** Every family, in the order the Usage tab lists them. */
    public const ALL = [
        self::CONFIG,
        self::THREADS,
        self::STATS,
        self::COMMENTS,
        self::REACTIONS,
        self::NOTIFICATIONS,
        self::PROFILES,
        self::SERVICES,
        self::GAMIFICATION,
        self::ADMIN,
        self::OTHER,
    ];

    /** The namespace's prefix in a request's route. */
    public const PREFIX = '/quelora/v1';

    /**
     * The family of a request's route, or null when the route is not in the plugin's namespace. WordPress matches
     * routes without regard to case (`/QUELORA/v1/Config` reaches `/quelora/v1/config`), so the route is compared in
     * lowercase.
     *
     * @param string $route The request's route, as WP_REST_Request::get_route() gives it (`/quelora/v1/config`).
     */
    public static function of(string $route): ?string
    {
        $route = strtolower($route);
        if (self::PREFIX !== $route && !str_starts_with($route, self::PREFIX . '/')) {
            return null;
        }
        $path = substr($route, strlen(self::PREFIX));

        return match (true) {
            str_starts_with($path, '/admin/') || '/admin' === $path => self::ADMIN,
            str_starts_with($path, '/gamification') => self::GAMIFICATION,
            '/config' === $path || '/health' === $path => self::CONFIG,
            '/posts/stats' === $path => self::STATS,
            str_starts_with($path, '/giphy/') || str_starts_with($path, '/comments/audio/')
                || str_ends_with($path, '/translate') => self::SERVICES,
            str_ends_with($path, '/like') || str_ends_with($path, '/share') || str_ends_with($path, '/bookmark')
                || str_starts_with($path, '/comments/likes/') || str_starts_with($path, '/posts/likes/')
                => self::REACTIONS,
            '/profile/following/activities' === $path => self::NOTIFICATIONS,
            str_starts_with($path, '/posts/') => self::THREADS,
            str_starts_with($path, '/comments/') => self::COMMENTS,
            str_starts_with($path, '/profile/') => self::PROFILES,
            default => self::OTHER,
        };
    }

    /**
     * Whether a request of this method writes.
     */
    public static function writes(string $method): bool
    {
        return !in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
    }
}
