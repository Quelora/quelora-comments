<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use wpdb;

/**
 * A small community written straight into the plugin's tables (synthetic data only, decision D18), with every
 * nullable column both set and NULL somewhere, every local-only column set, and the rows the derived collections
 * are rebuilt from: a hidden comment (not in `profilecomments`) and a follow (mirrored in `profilefollowings`).
 */
final class ExportSeed
{
    public const POST_FULL = '6a0000000000000000000a01';
    public const POST_BARE = '6a0000000000000000000a02';
    public const PROFILE_FULL = '6a0000000000000000000b01';
    public const PROFILE_BARE = '6a0000000000000000000b02';
    public const COMMENT_VISIBLE = '6a0000000000000000000c01';
    public const COMMENT_HIDDEN = '6a0000000000000000000c02';
    public const FOLLOW = '6a0000000000000000000f01';

    /** A `datetime(3)` value and its milliseconds since the epoch. */
    public const WHEN = '2026-01-02 03:04:05.678';
    public const WHEN_MS = '1767323045678';

    /** The rows per collection of the package. */
    public const COUNTS = [
        'posts' => 2,
        'profiles' => 2,
        'comments' => 2,
        'profilelikes' => 1,
        'profilebookmarks' => 1,
        'profileshares' => 1,
        'profileblocks' => 1,
        'profilecomments' => 1,
        'reports' => 2,
        'activities' => 2,
        'profilefollowers' => 1,
        'profilefollowings' => 1,
        'profilefollowrequests' => 2,
    ];

    /** Values of local-only columns: none may reach the package. */
    public const LOCAL_VALUES = ['local-only-marker', '"9001"', '"9002"', '"9003"', 'moderator'];

    public static function insert(wpdb $db): void
    {
        $when = self::WHEN;
        $p = $db->prefix . 'quelora_';
        self::rows($db, $p . 'posts', [
            [
                '_id' => self::POST_FULL,
                'entity' => '6a0000000000000000000e01',
                'reference' => 'synthetic-reference',
                'title' => 'Synthetic title',
                'link' => 'https://example.test/one',
                'type' => 'post',
                'description' => 'Synthetic description',
                'image' => 'https://example.test/one.png',
                'config' => '{"visibility":"public","comments":{"enabled":true}}',
                'sharesCount' => 1,
                'commentCount' => 2,
                'likesCount' => 0,
                'viewsCount' => 7,
                'moreCommentsRef' => '["synthetic-ref"]',
                'metadata' => '{"note":"synthetic","n":1.5}',
                'deletion_status' => 'trash',
                'deletion_movedToTrashAt' => $when,
                'deletion_scheduledPurgeAt' => $when,
                'deletion_movedBy' => self::PROFILE_FULL,
                'deletion_movedBy_wp_user_id' => 9001,
                'created_at' => $when,
                'updated_at' => $when,
                'wp_post_id' => 9002,
            ],
            [
                '_id' => self::POST_BARE,
                'entity' => '6a0000000000000000000e02',
                'config' => '{}',
                'deletion_status' => 'active',
                'created_at' => $when,
                'updated_at' => $when,
            ],
        ]);
        $profile = [
            'lastActivityDate' => $when,
            'trust_last_calc' => $when,
            'lastActivityViewed' => $when,
            'created_at' => $when,
            'updated_at' => $when,
        ];
        self::rows($db, $p . 'profiles', [
            $profile + [
                '_id' => self::PROFILE_FULL,
                'author' => 'synthetic-author-one',
                'name' => 'synthuser1',
                'given_name' => 'Synthetic',
                'family_name' => 'One',
                'email' => 'one@example.test',
                'picture' => 'https://example.test/p1.png',
                'background' => 'https://example.test/b1.png',
                'locale' => 'en',
                'commentsCount' => 1,
                'followersCount' => 0,
                'followingCount' => 1,
                'isVerified' => 1,
                'trust_score' => 0.75,
                'trust_level' => 2,
                'settings_privacy_showActivity' => 'followers',
                'wp_user_id' => 9003,
            ],
            $profile + [
                '_id' => self::PROFILE_BARE,
                'author' => 'synthetic-author-two',
                'name' => 'synthuser2',
                'isBanned' => 1,
                'settings_notifications_email' => 0,
            ],
        ]);
        $comment = [
            'post' => self::POST_FULL,
            'entity' => '6a0000000000000000000e01',
            'created_at' => $when,
            'updated_at' => $when,
        ];
        self::rows($db, $p . 'comments', [
            $comment + [
                '_id' => self::COMMENT_VISIBLE,
                'profile_id' => self::PROFILE_FULL,
                'author' => 'synthetic-author-one',
                'text' => 'Synthetic comment',
                'reference' => 'synthetic-comment-ref',
                'language' => 'en',
                'repliesCount' => 1,
                'ranking_score' => 1.5,
                'trust_snapshot_level' => 2,
                'trust_snapshot_initial_score' => 0.75,
            ],
            $comment + [
                '_id' => self::COMMENT_HIDDEN,
                'parent' => self::COMMENT_VISIBLE,
                'root' => self::COMMENT_VISIBLE,
                'profile_id' => self::PROFILE_BARE,
                'author' => 'synthetic-author-two',
                'text' => 'Synthetic hidden reply',
                'visible' => 0,
                'hidden_by' => 'moderator',
                'toxicity_score' => 0.4,
                'toxicity_scores' => '{"local-only-marker":0.4}',
            ],
        ]);
        self::rows($db, $p . 'comment_translates', [
            [
                '_id' => '6a0000000000000000000d01',
                'comment_id' => self::COMMENT_VISIBLE,
                'position' => 0,
                'language' => 'es',
                'text' => 'Comentario sintético',
                'created_at' => $when,
            ],
            [
                '_id' => '6a0000000000000000000d02',
                'comment_id' => self::COMMENT_VISIBLE,
                'position' => 1,
                'language' => 'fr',
                'text' => 'Commentaire synthétique',
                'created_at' => $when,
            ],
        ]);
        self::rows($db, $p . 'profile_likes', [[
            '_id' => '6a0000000000000000001001',
            'profile_id' => self::PROFILE_BARE,
            'fk_id' => self::COMMENT_VISIBLE,
            'fk_type' => 'comment',
            'created_at' => $when,
        ]]);
        self::rows($db, $p . 'profile_bookmarks', [[
            '_id' => '6a0000000000000000001101',
            'profile_id' => self::PROFILE_FULL,
            'post_id' => self::POST_FULL,
            'created_at' => $when,
        ]]);
        self::rows($db, $p . 'profile_shares', [[
            '_id' => '6a0000000000000000001201',
            'profile_id' => self::PROFILE_BARE,
            'post_id' => self::POST_FULL,
            'created_at' => $when,
        ]]);
        self::rows($db, $p . 'profile_blocks', [[
            '_id' => '6a0000000000000000001301',
            'blocker_id' => self::PROFILE_FULL,
            'blocked_id' => self::PROFILE_BARE,
            'blocked_author' => 'synthetic-author-two',
            'created_at' => $when,
            'reason' => 'spam',
        ]]);
        $report = ['created_at' => $when, 'updated_at' => $when];
        self::rows($db, $p . 'reports', [
            $report + [
                '_id' => '6a0000000000000000001401',
                'target_id' => self::COMMENT_HIDDEN,
                'target_type' => 'comment',
                'reported_profile' => self::PROFILE_BARE,
                'context_id' => self::POST_FULL,
            ],
            $report + [
                '_id' => '6a0000000000000000001402',
                'target_id' => self::PROFILE_FULL,
                'target_type' => 'profile',
                'reported_profile' => self::PROFILE_FULL,
                'status' => 'resolved',
                'resolution_reason' => 'Synthetic resolution',
            ],
        ]);
        self::rows($db, $p . 'report_entries', [
            [
                '_id' => '6a0000000000000000001501',
                'report_id' => '6a0000000000000000001401',
                'position' => 0,
                'profile_id' => self::PROFILE_FULL,
                'report_type' => 'spam',
                'reason' => 'Synthetic reason',
                'source' => 'community',
                'created_at' => $when,
            ],
            [
                '_id' => '6a0000000000000000001502',
                'report_id' => '6a0000000000000000001402',
                'position' => 0,
                'profile_id' => self::PROFILE_BARE,
                'report_type' => 'other',
                'created_at' => $when,
            ],
        ]);
        self::rows($db, $p . 'activities', [
            [
                '_id' => '6a0000000000000000001601',
                'author' => 'synthetic-author-two',
                'target_profile_id' => self::PROFILE_FULL,
                'profile_id' => self::PROFILE_BARE,
                'author_username' => 'synthuser2',
                'picture' => 'https://example.test/p2.png',
                'action_type' => 'reply',
                'target_type' => 'comment',
                'target_id' => self::COMMENT_VISIBLE,
                'target_preview' => 'Synthetic comment',
                'target_author' => 'synthetic-author-one',
                'created_at' => $when,
                'references_profileId' => self::PROFILE_BARE,
                'references_replyId' => self::COMMENT_HIDDEN,
                'references_commentId' => self::COMMENT_VISIBLE,
                'references_entity' => '6a0000000000000000000e01',
            ],
            [
                '_id' => '6a0000000000000000001602',
                'author' => 'synthetic-author-one',
                'target_profile_id' => self::PROFILE_BARE,
                'profile_id' => self::PROFILE_FULL,
                'author_username' => 'synthuser1',
                'action_type' => 'follower',
                'created_at' => $when,
            ],
        ]);
        self::rows($db, $p . 'profile_followers', [[
            '_id' => self::FOLLOW,
            'profile_id' => self::PROFILE_BARE,
            'follower_id' => self::PROFILE_FULL,
            'created_at' => $when,
        ]]);
        self::rows($db, $p . 'profile_follow_requests', [
            [
                '_id' => '6a0000000000000000001701',
                'profile_id' => self::PROFILE_BARE,
                'target_id' => self::PROFILE_FULL,
                'created_at' => $when,
            ],
            [
                '_id' => '6a0000000000000000001702',
                'profile_id' => self::PROFILE_FULL,
                'target_id' => self::PROFILE_BARE,
                'status' => 'approved',
                'created_at' => $when,
                'responded_at' => $when,
            ],
        ]);
    }

    /**
     * @param list<array<string, scalar>> $rows
     */
    private static function rows(wpdb $db, string $table, array $rows): void
    {
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's fixture rows in the plugin's own tables.
            // Every value as text: wpdb's global field types would format a column named `parent` as a number.
            if (false === $db->insert($table, $row, array_fill(0, count($row), '%s'))) {
                $error = new \RuntimeException("Seed row not written to {$table}: {$db->last_error}");
                throw $error;
            }
        }
    }
}
