<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

/**
 * The capability each area of the admin API and app requires (decision D47, specs/admin-api.md §0.2). The original's
 * role sets map onto two WordPress capabilities: administrators have both, editors only `moderate_comments`.
 */
final class AdminCapability
{
    /** Posts, comments, reports and users (the original's `CONTENT_ROLES`). */
    public const CONTENT = 'moderate_comments';

    /** Statistics and analytics (the original's `ANALYTICS_ROLES`). */
    public const ANALYTICS = 'moderate_comments';

    /**
     * The comment settings of one post (decision D47): `edit_post` on that post, which each route checks for the
     * post its request names (AdminRoute's object check). The route itself requires `edit_posts`, which is also all
     * that is needed for an entity that has no WordPress post (creating a Quelora post).
     */
    public const POST_SETTINGS = 'edit_posts';

    /** Site settings, the setup wizard and the provider tests (the original's `SETTINGS_ROLES`). */
    public const SETTINGS = 'manage_options';

    /** Background jobs and their logs. */
    public const JOBS = 'manage_options';

    /** The cloud connection: connect, test, disconnect and the later Cloud tab routes (stage 5). */
    public const CLOUD = 'manage_options';

    /** What the plugin costs the server: the Usage tab (stage 10). */
    public const USAGE = 'manage_options';
}
