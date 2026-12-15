<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Cloud\Import\ImportJson as J;

/**
 * Document → row (specs/data-model.md §15.2), the inverse of the export's mappers (`Cloud/Export/Documents`): one
 * method per collection, each giving the row of the table and, for comments and reports, the rows of the child table
 * (`translates[]`, `reports[]`). Unknown fields are ignored; missing optional fields take the column's default; a
 * required field missing, a value of the wrong type, a string longer than its column or an enum value outside the
 * local list throws SkippedDocument. `cid` and `__v` are dropped; local-only columns are not set (the writer keeps
 * the stored values).
 *
 * @phpstan-type Row array<string, string|int|float|null>
 */
final class DocumentRows
{
    /** The authors' column (`varchar(191)`). */
    private const AUTHOR = 191;

    private const PROFILE_NAME = '/^[a-zA-Z0-9]{3,15}$/D';

    /**
     * @param string $now The import's time (`datetime(3)`), for a missing `created_at`.
     */
    public function __construct(private string $now)
    {
    }

    /**
     * `posts` → `quelora_posts`. `config` is left as the document holds it (plain values): PostConfigImport turns it
     * into the post's own overrides.
     *
     * @param array<string, mixed> $document
     * @return array{row: Row, config: mixed}
     * @throws SkippedDocument
     */
    public function post(array $document): array
    {
        $deletion = is_array($document['deletion'] ?? null) ? $document['deletion'] : [];
        $metadata = J::plain($document['metadata'] ?? null);
        $references = J::plain($document['moreCommentsRef'] ?? null);

        return [
            'row' => [
                '_id' => J::oid($document['_id'] ?? null, '_id'),
                'entity' => J::oid($document['entity'] ?? null, 'entity'),
                'reference' => J::textOrNull($document['reference'] ?? null, 'reference'),
                'title' => J::textOrNull($document['title'] ?? null, 'title'),
                'link' => J::textOrNull($document['link'] ?? null, 'link'),
                'type' => J::textOrNull($document['type'] ?? null, 'type', 100),
                'description' => J::textOrNull($document['description'] ?? null, 'description'),
                'image' => J::textOrNull($document['image'] ?? null, 'image'),
                'sharesCount' => J::counter($document['sharesCount'] ?? null, 'sharesCount'),
                'commentCount' => J::counter($document['commentCount'] ?? null, 'commentCount'),
                'likesCount' => J::counter($document['likesCount'] ?? null, 'likesCount'),
                'viewsCount' => J::counter($document['viewsCount'] ?? null, 'viewsCount'),
                'moreCommentsRef' => is_array($references) && [] !== $references ? self::json($references) : null,
                'metadata' => is_array($metadata) && [] !== $metadata ? self::json($metadata) : null,
                'deletion_status' => J::enum(
                    $deletion['status'] ?? null,
                    'deletion.status',
                    ['active', 'trash', 'purged'],
                    'active'
                ),
                'deletion_movedToTrashAt' => J::dateOrNull(
                    $deletion['movedToTrashAt'] ?? null,
                    'deletion.movedToTrashAt'
                ),
                'deletion_scheduledPurgeAt' => J::dateOrNull(
                    $deletion['scheduledPurgeAt'] ?? null,
                    'deletion.scheduledPurgeAt'
                ),
                'deletion_movedBy' => J::oidOrNull($deletion['movedBy'] ?? null, 'deletion.movedBy'),
                'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
                'updated_at' => J::dateOr($document['updated_at'] ?? null, 'updated_at', $this->now),
            ],
            'config' => J::plain($document['config'] ?? null),
        ];
    }

    /**
     * `profiles` → `quelora_profiles`. Out-of-scope fields (`password`, `vaultPepper`, `pushSubscriptions`,
     * `location`, `geohash`, `geoHistory`) and the sub-documents' `_id` are ignored. `settings.notifications.push`
     * is stored off: the cloud's subscriptions answer only the cloud's VAPID keys and are not imported, so each member
     * turns push on again in the widget (decision D141).
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function profile(array $document): array
    {
        $name = J::text($document['name'] ?? null, 'name');
        if (1 !== preg_match(self::PROFILE_NAME, $name)) {
            throw new SkippedDocument('name', 'not 3 to 15 letters and digits');
        }
        $trust = is_array($document['trust'] ?? null) ? $document['trust'] : [];
        $settings = is_array($document['settings'] ?? null) ? $document['settings'] : [];
        $notifications = is_array($settings['notifications'] ?? null) ? $settings['notifications'] : [];
        $privacy = is_array($settings['privacy'] ?? null) ? $settings['privacy'] : [];
        $interface = is_array($settings['interface'] ?? null) ? $settings['interface'] : [];
        $session = is_array($settings['session'] ?? null) ? $settings['session'] : [];
        $email = J::textOrNull($document['email'] ?? null, 'email', 254);

        $row = [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'author' => J::text($document['author'] ?? null, 'author', self::AUTHOR),
            'name' => $name,
            'given_name' => J::textOrNull($document['given_name'] ?? null, 'given_name', 255),
            'family_name' => J::textOrNull($document['family_name'] ?? null, 'family_name', 255),
            'email' => null === $email ? null : strtolower(trim($email)),
            'picture' => J::textOrNull($document['picture'] ?? null, 'picture'),
            'background' => J::textOrNull($document['background'] ?? null, 'background'),
            'locale' => J::textOrNull($document['locale'] ?? null, 'locale', 35),
        ];
        foreach (
            [
                'bookmarksCount',
                'commentsCount',
                'followersCount',
                'followingCount',
                'blockedCount',
                'likesCount',
                'sharesCount',
            ] as $counter
        ) {
            $row[$counter] = J::counter($document[$counter] ?? null, $counter);
        }
        foreach (['isBanned', 'isDeleted', 'isVerified'] as $flag) {
            $row[$flag] = (int) J::bool($document[$flag] ?? null, $flag, false);
        }
        // Dates the document lacks default to its creation, not to the import's time, so a second import of the
        // same package writes the same row.
        $created = J::dateOr($document['created_at'] ?? null, 'created_at', $this->now);
        $row['lastActivityDate'] = J::dateOr($document['lastActivityDate'] ?? null, 'lastActivityDate', $created);
        $row['trust_score'] = J::double($trust['score'] ?? null, 'trust.score');
        $level = null === ($trust['level'] ?? null) ? 1 : J::number($trust['level'], 'trust.level');
        $row['trust_level'] = (int) max(0, min(5, floor((float) $level)));
        $row['trust_last_calc'] = J::dateOr($trust['last_calc'] ?? null, 'trust.last_calc', $created);
        foreach (['web', 'email', 'push', 'newFollowers', 'postLikes', 'comments', 'newPost'] as $key) {
            $row['settings_notifications_' . $key] = (int) J::bool(
                $notifications[$key] ?? null,
                'settings.notifications.' . $key,
                true
            );
        }
        $row['settings_notifications_push'] = 0;
        $row['settings_privacy_followerApproval'] = (int) J::bool(
            $privacy['followerApproval'] ?? null,
            'settings.privacy.followerApproval',
            true
        );
        $row['settings_privacy_showActivity'] = J::enum(
            $privacy['showActivity'] ?? null,
            'settings.privacy.showActivity',
            ['everyone', 'followers', 'onlyme'],
            'everyone'
        );
        $language = $interface['defaultLanguage'] ?? null;
        $row['settings_interface_defaultLanguage'] = null === $language
            ? 'es'
            : J::text($language, 'settings.interface.defaultLanguage', 35);
        $row['settings_interface_defaultTheme'] = J::enum(
            $interface['defaultTheme'] ?? null,
            'settings.interface.defaultTheme',
            ['light', 'dark', 'system'],
            'system'
        );
        $row['settings_session_rememberSession'] = (int) J::bool(
            $session['rememberSession'] ?? null,
            'settings.session.rememberSession',
            true
        );
        $row['lastActivityViewed'] = J::dateOr(
            $document['lastActivityViewed'] ?? null,
            'lastActivityViewed',
            $created
        );
        $row['created_at'] = $created;
        $row['updated_at'] = J::dateOr($document['updated_at'] ?? null, 'updated_at', $created);

        return $row;
    }

    /**
     * `comments` → `quelora_comments`, and `translates[]` → `quelora_comment_translates` (one per language, the
     * first kept). An invisible comment is hidden by its author as far as the site knows (D77): the writer keeps a
     * stored `hidden_by` and sets `author` otherwise.
     *
     * @param array<string, mixed> $document
     * @return array{row: Row, children: list<Row>}
     * @throws SkippedDocument
     */
    public function comment(array $document): array
    {
        $id = J::oid($document['_id'] ?? null, '_id');
        $snapshot = is_array($document['trust_snapshot'] ?? null) ? $document['trust_snapshot'] : [];
        $visible = J::bool($document['visible'] ?? null, 'visible', true);
        $level = null === ($snapshot['level'] ?? null) ? 1 : J::number($snapshot['level'], 'trust_snapshot.level');
        $language = $document['language'] ?? null;
        $row = [
            '_id' => $id,
            'post' => J::oid($document['post'] ?? null, 'post'),
            'entity' => J::oid($document['entity'] ?? null, 'entity'),
            'parent' => J::oidOrNull($document['parent'] ?? null, 'parent'),
            'root' => J::oidOrNull($document['root'] ?? null, 'root'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'author' => J::text($document['author'] ?? null, 'author', self::AUTHOR),
            'text' => J::text($document['text'] ?? null, 'text'),
            'reference' => J::textOrNull($document['reference'] ?? null, 'reference'),
            'language' => null === $language ? 'es' : J::text($language, 'language', 35),
            'repliesCount' => J::counter($document['repliesCount'] ?? null, 'repliesCount'),
            'likesCount' => J::counter($document['likesCount'] ?? null, 'likesCount'),
            'visible' => (int) $visible,
            'hidden_by' => $visible ? null : 'author',
            'trust_snapshot_level' => (int) max(0, min(255, floor((float) $level))),
            'trust_snapshot_initial_score' => J::double(
                $snapshot['initial_score'] ?? null,
                'trust_snapshot.initial_score'
            ),
            'hasAudio' => (int) J::bool($document['hasAudio'] ?? null, 'hasAudio', false),
            'ranking_score' => J::double($document['ranking_score'] ?? null, 'ranking_score'),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
            'updated_at' => J::dateOr($document['updated_at'] ?? null, 'updated_at', $this->now),
        ];
        $children = [];
        $languages = [];
        $translates = is_array($document['translates'] ?? null) ? $document['translates'] : [];
        foreach (array_values($translates) as $translation) {
            if (!is_array($translation)) {
                continue;
            }
            $translated = J::text($translation['language'] ?? null, 'translates.language', 35);
            if (isset($languages[strtolower($translated)])) {
                continue;
            }
            $languages[strtolower($translated)] = true;
            $children[] = [
                // A translation without its own id gets one derived from its comment and language, so a second
                // import writes the same row.
                '_id' => null === ($translation['_id'] ?? null)
                    ? substr(hash('sha256', $id . '|' . $translated), 0, 24)
                    : J::oid($translation['_id'], 'translates._id'),
                'comment_id' => $id,
                'position' => count($children),
                'language' => $translated,
                'text' => J::text($translation['text'] ?? null, 'translates.text'),
                'created_at' => J::dateOr($translation['created_at'] ?? null, 'translates.created_at', $this->now),
            ];
        }

        return ['row' => $row, 'children' => $children];
    }

    /**
     * `profilelikes` → `quelora_profile_likes`.
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function like(array $document): array
    {
        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'fk_id' => J::oid($document['fk_id'] ?? null, 'fk_id'),
            'fk_type' => J::enum($document['fk_type'] ?? null, 'fk_type', ['post', 'comment']),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
        ];
    }

    /**
     * `profilebookmarks` → `quelora_profile_bookmarks` and `profileshares` → `quelora_profile_shares`.
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function postRelation(array $document): array
    {
        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'post_id' => J::oid($document['post_id'] ?? null, 'post_id'),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
        ];
    }

    /**
     * `profileblocks` → `quelora_profile_blocks`.
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function block(array $document): array
    {
        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'blocker_id' => J::oid($document['blocker_id'] ?? null, 'blocker_id'),
            'blocked_id' => J::oid($document['blocked_id'] ?? null, 'blocked_id'),
            'blocked_author' => J::text($document['blocked_author'] ?? null, 'blocked_author', self::AUTHOR),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
            'reason' => J::enum(
                $document['reason'] ?? null,
                'reason',
                ['spam', 'harassment', 'inappropriate', 'other'],
                'other'
            ),
        ];
    }

    /**
     * `profilefollowers` → `quelora_profile_followers` (D89).
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function follower(array $document): array
    {
        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'follower_id' => J::oid($document['follower_id'] ?? null, 'follower_id'),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
        ];
    }

    /**
     * `profilefollowrequests` → `quelora_profile_follow_requests` (D89).
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function followRequest(array $document): array
    {
        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'target_id' => J::oid($document['target_id'] ?? null, 'target_id'),
            'status' => J::enum(
                $document['status'] ?? null,
                'status',
                ['pending', 'approved', 'rejected'],
                'pending'
            ),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
            'responded_at' => J::dateOrNull($document['responded_at'] ?? null, 'responded_at'),
        ];
    }

    /**
     * `reports` → `quelora_reports`, and `reports[]` → `quelora_report_entries` (a reporter's first entry kept,
     * `position` the index among those kept).
     *
     * @param array<string, mixed> $document
     * @return array{row: Row, children: list<Row>}
     * @throws SkippedDocument
     */
    public function report(array $document): array
    {
        $id = J::oid($document['_id'] ?? null, '_id');
        $row = [
            '_id' => $id,
            'target_id' => J::oid($document['target_id'] ?? null, 'target_id'),
            'target_type' => J::enum($document['target_type'] ?? null, 'target_type', ['comment', 'profile']),
            'reported_profile' => J::oid($document['reported_profile'] ?? null, 'reported_profile'),
            'context_id' => J::oidOrNull($document['context_id'] ?? null, 'context_id'),
            'status' => J::enum($document['status'] ?? null, 'status', ['pending', 'resolved'], 'pending'),
            'resolution_reason' => J::textOrNull($document['resolution_reason'] ?? null, 'resolution_reason', 300),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
            'updated_at' => J::dateOr($document['updated_at'] ?? null, 'updated_at', $this->now),
        ];
        $children = [];
        $reporters = [];
        $entries = is_array($document['reports'] ?? null) ? $document['reports'] : [];
        foreach (array_values($entries) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $reporter = J::oid($entry['profile_id'] ?? null, 'reports.profile_id');
            if (isset($reporters[$reporter])) {
                continue;
            }
            $reporters[$reporter] = true;
            $children[] = [
                '_id' => J::oid($entry['_id'] ?? null, 'reports._id'),
                'report_id' => $id,
                'position' => count($children),
                'profile_id' => $reporter,
                'report_type' => J::enum(
                    $entry['report_type'] ?? null,
                    'reports.report_type',
                    ['spam', 'abuse', 'offensive', 'political', 'other']
                ),
                'reason' => J::textOrNull($entry['reason'] ?? null, 'reports.reason', 500),
                'source' => J::textOrNull($entry['source'] ?? null, 'reports.source', 255),
                'created_at' => J::dateOr($entry['created_at'] ?? null, 'reports.created_at', $this->now),
            ];
        }

        return ['row' => $row, 'children' => $children];
    }

    /**
     * `activities` → `quelora_activities`.
     *
     * @param array<string, mixed> $document
     * @return Row
     * @throws SkippedDocument
     */
    public function activity(array $document): array
    {
        $target = is_array($document['target'] ?? null) ? $document['target'] : [];
        $references = is_array($document['references'] ?? null) ? $document['references'] : [];
        $targetType = $target['type'] ?? null;

        return [
            '_id' => J::oid($document['_id'] ?? null, '_id'),
            'author' => J::text($document['author'] ?? null, 'author', self::AUTHOR),
            'target_profile_id' => J::oid($document['target_profile_id'] ?? null, 'target_profile_id'),
            'profile_id' => J::oid($document['profile_id'] ?? null, 'profile_id'),
            'author_username' => J::text($document['author_username'] ?? null, 'author_username', 191),
            'picture' => J::textOrNull($document['picture'] ?? null, 'picture'),
            'action_type' => J::enum(
                $document['action_type'] ?? null,
                'action_type',
                ['like', 'comment', 'reply', 'share', 'mention', 'follower', 'follower-request', 'follow-approval']
            ),
            'target_type' => null === $targetType
                ? null
                : J::enum($targetType, 'target.type', ['post', 'comment', 'reply', 'profile', 'like']),
            'target_id' => J::oidOrNull($target['id'] ?? null, 'target.id'),
            'target_preview' => J::textOrNull($target['preview'] ?? null, 'target.preview', 100),
            'target_author' => J::textOrNull($target['author'] ?? null, 'target.author', self::AUTHOR),
            'created_at' => J::dateOr($document['created_at'] ?? null, 'created_at', $this->now),
            'references_profileId' => J::oidOrNull($references['profileId'] ?? null, 'references.profileId'),
            'references_replyId' => J::oidOrNull($references['replyId'] ?? null, 'references.replyId'),
            'references_commentId' => J::oidOrNull($references['commentId'] ?? null, 'references.commentId'),
            'references_entity' => J::oidOrNull($references['entity'] ?? null, 'references.entity'),
        ];
    }

    /**
     * A JSON column's text.
     */
    private static function json(mixed $value): string
    {
        return (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
