<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use Quelora\Comments\Cloud\Export\Documents\ActivityMapper;
use Quelora\Comments\Cloud\Export\Documents\CommentMapper;
use Quelora\Comments\Cloud\Export\Documents\FlatMapper;
use Quelora\Comments\Cloud\Export\Documents\PostMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileCommentMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileFollowingMapper;
use Quelora\Comments\Cloud\Export\Documents\ProfileMapper;
use Quelora\Comments\Cloud\Export\Documents\ReportMapper;
use Quelora\Comments\Infrastructure\Database\TableRegistry as T;
use wpdb;

/**
 * The community collections of a package, in the order of specs/migration-format.md "Package layout": every table
 * the data model exports, and the derived `profilecomments` and `profilefollowings` rebuilt from theirs. The plugin's
 * infrastructure tables (`quelora_jobs`, `quelora_comment_imports`, `quelora_rate_events`, `quelora_usage`) are local
 * and absent.
 */
final class CoreSources
{
    /**
     * @param (Closure(): array<mixed>)|null $postConfig The site's post configuration, which each post's effective
     *                                                  configuration is resolved over (PostMapper).
     * @return list<ExportSource>
     */
    public static function all(wpdb $db, T $tables, ?Closure $postConfig = null): array
    {
        return [
            new TableSource($db, $tables, 'posts', T::POSTS, new PostMapper($postConfig)),
            new TableSource($db, $tables, 'profiles', T::PROFILES, new ProfileMapper()),
            new TableSource(
                $db,
                $tables,
                'comments',
                T::COMMENTS,
                new CommentMapper(),
                [T::COMMENT_TRANSLATES, 'comment_id']
            ),
            new TableSource($db, $tables, 'profilelikes', T::PROFILE_LIKES, FlatMapper::likes()),
            new TableSource($db, $tables, 'profilebookmarks', T::PROFILE_BOOKMARKS, FlatMapper::postRelations()),
            new TableSource($db, $tables, 'profileshares', T::PROFILE_SHARES, FlatMapper::postRelations()),
            new TableSource($db, $tables, 'profileblocks', T::PROFILE_BLOCKS, FlatMapper::blocks()),
            new TableSource(
                $db,
                $tables,
                'profilecomments',
                T::COMMENTS,
                new ProfileCommentMapper(),
                null,
                ['visible', 1]
            ),
            new TableSource($db, $tables, 'reports', T::REPORTS, new ReportMapper(), [T::REPORT_ENTRIES, 'report_id']),
            new TableSource($db, $tables, 'activities', T::ACTIVITIES, new ActivityMapper()),
            new TableSource($db, $tables, 'profilefollowers', T::PROFILE_FOLLOWERS, FlatMapper::followers()),
            new TableSource($db, $tables, 'profilefollowings', T::PROFILE_FOLLOWERS, new ProfileFollowingMapper()),
            new TableSource(
                $db,
                $tables,
                'profilefollowrequests',
                T::PROFILE_FOLLOW_REQUESTS,
                FlatMapper::followRequests()
            ),
        ];
    }
}
