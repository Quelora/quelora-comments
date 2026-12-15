<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use InvalidArgumentException;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRequestRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Privacy\PersonalDataQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRecord;

/**
 * The items of the personal data export, in the format of `wp_privacy_personal_data_exporters`: one group per kind
 * of data, one item per row, each value a plain string (WordPress escapes the HTML report).
 *
 * Items hold the member's own data. Other members appear only by their public handle (a blocked member, a followed
 * member or follower, the author of a notification); the text of other members' comments is never copied. Posts are
 * named by title and address. Dates are UTC. Empty values are left out. A push subscription (decision D141) is
 * exported with its push service address, never with its keys. A recording of an audio comment (plan
 * specs/audio-comments.md §10) is exported whole, as a `data:` URL the member can play.
 */
final class ExportItems
{
    /**
     * @param PersonalDataQuery $rows     The member's rows.
     * @param PostRepository    $posts    Titles and addresses of posts.
     * @param CommentRepository $comments Posts of liked comments.
     * @param ProfileRepository $profiles Handles of blocked members.
     * @param ReportRepository  $reports  What a report entry reports.
     * @param PushSubscriptionRepository|null $push The member's push subscriptions; null exports none.
     * @param SocialAccountStore|null $social The member's social accounts (decision D145); null exports none.
     * @param AudioRepository|null $audios The recordings of the member's audio comments; null exports none.
     */
    public function __construct(
        private PersonalDataQuery $rows,
        private PostRepository $posts,
        private CommentRepository $comments,
        private ProfileRepository $profiles,
        private ReportRepository $reports,
        private ?PushSubscriptionRepository $push = null,
        private ?SocialAccountStore $social = null,
        private ?AudioRepository $audios = null
    ) {
    }

    /**
     * The profile: identity, images, settings and status.
     *
     * @return array<string, mixed>
     */
    public function profile(ProfileRecord $profile): array
    {
        $settings = $profile->settings;

        return $this->item('profile', $profile->id, [
            __('Handle', 'quelora-comments') => $profile->name,
            __('First name', 'quelora-comments') => $profile->givenName,
            __('Last name', 'quelora-comments') => $profile->familyName,
            __('Email', 'quelora-comments') => $profile->email,
            __('Picture', 'quelora-comments') => $profile->picture,
            __('Background image', 'quelora-comments') => $profile->background,
            __('Locale', 'quelora-comments') => $profile->locale,
            __('Interface language', 'quelora-comments') => $settings->interfaceDefaultLanguage,
            __('Theme', 'quelora-comments') => $settings->interfaceDefaultTheme,
            __('Notifications in the comment area', 'quelora-comments') => self::yes($settings->notificationsWeb),
            __('Email notifications', 'quelora-comments') => self::yes($settings->notificationsEmail),
            __('Push notifications', 'quelora-comments') => self::yes($settings->notificationsPush),
            __('Notifications of replies', 'quelora-comments') => self::yes($settings->notificationsComments),
            __('Notifications of likes', 'quelora-comments') => self::yes($settings->notificationsPostLikes),
            __('Activity visible to', 'quelora-comments') => $settings->privacyShowActivity,
            __('Banned', 'quelora-comments') => self::yes($profile->isBanned),
            __('Profile created', 'quelora-comments') => self::date($profile->createdAt),
            __('Last activity', 'quelora-comments') => self::date($profile->lastActivityDate),
        ]);
    }

    /**
     * One page of a list group: the number of rows read and their items.
     *
     * @param string $group `comments`, `likes`, `bookmarks`, `shares`, `blocks`, `follows`, `follow-requests`,
     *                      `reports`, `notifications`, `push-subscriptions` or `audio`.
     * @return array{int, list<array<string, mixed>>}
     * @throws InvalidArgumentException For another group.
     * @throws DatabaseError
     */
    public function page(string $group, ProfileRecord $profile, int $offset, int $limit): array
    {
        $items = match ($group) {
            'comments' => $this->comments($profile, $offset, $limit),
            'likes' => $this->likes($profile, $offset, $limit),
            'bookmarks' => $this->postList('bookmarks', $this->rows->bookmarks($profile->id, $offset, $limit)),
            'shares' => $this->postList('shares', $this->rows->shares($profile->id, $offset, $limit)),
            'blocks' => $this->blocks($profile, $offset, $limit),
            'follows' => $this->follows($profile, $offset, $limit),
            'follow-requests' => $this->followRequests($profile, $offset, $limit),
            'reports' => $this->reports($profile, $offset, $limit),
            'notifications' => $this->notifications($profile, $offset, $limit),
            'push-subscriptions' => $this->pushSubscriptions($profile, $offset, $limit),
            'social-links' => $offset > 0 ? [] : $this->socialLinks($profile),
            'audio' => $this->audio($profile, $offset, $limit),
            default => throw new InvalidArgumentException('Unknown export group.'),
        };

        return [count($items), $items];
    }

    /**
     * Comments and replies, whatever their visibility: a removed comment still stores its text.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function comments(ProfileRecord $profile, int $offset, int $limit): array
    {
        $comments = $this->rows->comments($profile->id, $offset, $limit);
        $posts = $this->postsById(array_map(static fn (CommentRecord $comment): string => $comment->post, $comments));

        return array_map(fn (CommentRecord $comment): array => $this->item('comments', $comment->id, [
            __('Comment', 'quelora-comments') => $comment->text,
            __('Type', 'quelora-comments') => null === $comment->parent
                ? __('Comment', 'quelora-comments')
                : __('Reply', 'quelora-comments'),
            __('Status', 'quelora-comments') => self::status($comment),
            __('Language', 'quelora-comments') => $comment->language,
            __('Audio', 'quelora-comments') => $comment->hasAudio ? __('Yes', 'quelora-comments') : null,
            __('Date', 'quelora-comments') => self::date($comment->createdAt),
        ] + self::post($posts[$comment->post] ?? null)), $comments);
    }

    /**
     * Recordings of audio comments, each with its comment and post.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function audio(ProfileRecord $profile, int $offset, int $limit): array
    {
        if (null === $this->audios) {
            return [];
        }
        $rows = $this->audios->pageOfProfile($profile->id, $offset, $limit);
        $posts = $this->postsById(array_map(static fn (array $row): string => $row['post'], $rows));

        return array_map(fn (array $row): array => $this->item('audio', $row['record']->id, [
            __('Comment ID', 'quelora-comments') => $row['record']->commentId,
            __('Date', 'quelora-comments') => self::date($row['record']->createdAt),
            __('Size', 'quelora-comments') => size_format($row['record']->bytes),
            __('Recording', 'quelora-comments') => 'data:audio/webm;base64,' . $row['record']->audioData,
        ] + self::post($posts[$row['post']] ?? null)), $rows);
    }

    /**
     * Likes given, on posts and on comments (the liked comment's text is its author's, so only its post is named).
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function likes(ProfileRecord $profile, int $offset, int $limit): array
    {
        $likes = $this->rows->likes($profile->id, $offset, $limit);
        $liked = $this->comments->findByIds(array_values(array_map(
            static fn (LikeRecord $like): string => $like->fkId,
            array_filter($likes, static fn (LikeRecord $like): bool => LikeRecord::TYPE_COMMENT === $like->fkType)
        )));
        $postIds = array_map(
            static fn (LikeRecord $like): string => LikeRecord::TYPE_POST === $like->fkType
                ? $like->fkId
                : (isset($liked[$like->fkId]) ? $liked[$like->fkId]->post : ''),
            $likes
        );
        $posts = $this->postsById(array_values(array_filter($postIds)));

        return array_map(fn (LikeRecord $like, string $postId): array => $this->item('likes', $like->id, [
            __('Liked', 'quelora-comments') => LikeRecord::TYPE_POST === $like->fkType
                ? __('Post', 'quelora-comments')
                : __('Comment', 'quelora-comments'),
            __('Date', 'quelora-comments') => self::date($like->createdAt),
        ] + self::post($posts[$postId] ?? null)), $likes, $postIds);
    }

    /**
     * Bookmarks or shares: a post and a date per row.
     *
     * @param list<BookmarkRecord|ShareRecord> $rows
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function postList(string $group, array $rows): array
    {
        $posts = $this->postsById(
            array_map(static fn (BookmarkRecord|ShareRecord $row): string => $row->postId, $rows)
        );

        return array_map(fn (BookmarkRecord|ShareRecord $row): array => $this->item($group, $row->id, [
            __('Date', 'quelora-comments') => self::date($row->createdAt),
        ] + self::post($posts[$row->postId] ?? null)), $rows);
    }

    /**
     * Members the member blocked, by handle.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function blocks(ProfileRecord $profile, int $offset, int $limit): array
    {
        $blocks = $this->rows->blocks($profile->id, $offset, $limit);
        $blocked = $this->profiles->findByIds(
            array_map(static fn (BlockRecord $block): string => $block->blockedId, $blocks)
        );
        $items = [];
        foreach ($blocks as $block) {
            $items[] = $this->item('blocks', $block->id, [
                __('Blocked member', 'quelora-comments') => ($blocked[$block->blockedId] ?? null)?->name,
                __('Date', 'quelora-comments') => self::date($block->createdAt),
            ]);
        }

        return $items;
    }

    /**
     * Follows both ways (decision D89): the members the member follows and the members who follow the member.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function follows(ProfileRecord $profile, int $offset, int $limit): array
    {
        $follows = $this->rows->follows($profile->id, $offset, $limit);
        $others = $this->profiles->findByIds(array_map(
            static fn (FollowRecord $follow): string => $follow->followerId === $profile->id
                ? $follow->profileId
                : $follow->followerId,
            $follows
        ));
        $items = [];
        foreach ($follows as $follow) {
            $following = $follow->followerId === $profile->id;
            $other = $following ? $follow->profileId : $follow->followerId;
            $items[] = $this->item('follows', $follow->id, [
                __('Relation', 'quelora-comments') => $following
                    ? __('Follows', 'quelora-comments')
                    : __('Followed by', 'quelora-comments'),
                __('Member', 'quelora-comments') => ($others[$other] ?? null)?->name,
                __('Date', 'quelora-comments') => self::date($follow->createdAt),
            ]);
        }

        return $items;
    }

    /**
     * Follow requests the member sent or received, with their answer.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function followRequests(ProfileRecord $profile, int $offset, int $limit): array
    {
        $requests = $this->rows->followRequests($profile->id, $offset, $limit);
        $others = $this->profiles->findByIds(array_map(
            static fn (FollowRequestRecord $request): string => $request->profileId === $profile->id
                ? $request->targetId
                : $request->profileId,
            $requests
        ));
        $items = [];
        foreach ($requests as $request) {
            $sent = $request->profileId === $profile->id;
            $other = $sent ? $request->targetId : $request->profileId;
            $items[] = $this->item('follow-requests', $request->id, [
                __('Request', 'quelora-comments') => $sent
                    ? __('Sent', 'quelora-comments')
                    : __('Received', 'quelora-comments'),
                __('Member', 'quelora-comments') => ($others[$other] ?? null)?->name,
                __('Status', 'quelora-comments') => self::requestStatus($request->status),
                __('Date', 'quelora-comments') => self::date($request->createdAt),
                __('Answered', 'quelora-comments') => null === $request->respondedAt
                    ? null
                    : self::date($request->respondedAt),
            ]);
        }

        return $items;
    }

    /**
     * Reports the member filed: what was reported, the reason and the member's own explanation.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function reports(ProfileRecord $profile, int $offset, int $limit): array
    {
        $items = [];
        foreach ($this->rows->reportEntries($profile->id, $offset, $limit) as $entry) {
            $report = $this->reports->findById($entry->reportId);
            $post = null === $report?->contextId ? null : $this->posts->findById($report->contextId);
            $items[] = $this->item('reports', $entry->id, [
                __('Reported', 'quelora-comments') => null === $report ? null : (
                    ReportRecord::TARGET_COMMENT === $report->targetType
                        ? __('Comment', 'quelora-comments')
                        : __('Member', 'quelora-comments')
                ),
                __('Reason', 'quelora-comments') => $entry->reportType,
                __('Details', 'quelora-comments') => $entry->reason,
                __('Source', 'quelora-comments') => $entry->source,
                __('Date', 'quelora-comments') => self::date($entry->createdAt),
            ] + self::post($post));
        }

        return $items;
    }

    /**
     * Notifications addressed to the member by other members' actions. The text they quote is a preview of the
     * member's own comment or of a post title.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function notifications(ProfileRecord $profile, int $offset, int $limit): array
    {
        $items = [];
        foreach ($this->rows->notifications($profile->id, $offset, $limit) as $activity) {
            $items[] = $this->item('notifications', $activity->id, [
                __('Notification', 'quelora-comments') => self::action($activity->actionType),
                __('From', 'quelora-comments') => $activity->authorUsername,
                __('About', 'quelora-comments') => $activity->targetPreview,
                __('Date', 'quelora-comments') => self::date($activity->createdAt),
            ]);
        }

        return $items;
    }

    /**
     * Browsers subscribed to push notifications: the push service address, never the keys.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function pushSubscriptions(ProfileRecord $profile, int $offset, int $limit): array
    {
        $rows = null === $this->push ? [] : $this->push->page($profile->id, $offset, $limit);

        return array_map(fn (PushSubscriptionRecord $row): array => $this->item('push-subscriptions', $row->id, [
            __('Push service address', 'quelora-comments') => $row->endpoint,
            __('Platform', 'quelora-comments') => $row->platform,
            __('Subscribed', 'quelora-comments') => self::date($row->createdAt),
            __('Last updated', 'quelora-comments') => self::date($row->updatedAt),
        ]), $rows);
    }

    /**
     * The profile's social accounts (decision D145): one item, a value per stored account and WhatsApp's audience.
     *
     * @return list<array<string, mixed>>
     */
    private function socialLinks(ProfileRecord $profile): array
    {
        if (null === $this->social || null === $profile->wpUserId) {
            return [];
        }
        $accounts = $this->social->read($profile->wpUserId);
        if ($accounts->isEmpty()) {
            return [];
        }
        $names = [
            'instagram' => 'Instagram',
            'x' => 'X',
            'tiktok' => 'TikTok',
            'youtube' => 'YouTube',
            'linkedin' => 'LinkedIn',
            'website' => __('Website', 'quelora-comments'),
            'whatsapp' => 'WhatsApp',
        ];
        $values = [];
        foreach ($accounts->accounts as $network => $value) {
            $values[$names[$network] ?? $network] = SocialNetworks::display($network, $value);
        }
        if (isset($accounts->accounts[SocialNetworks::WHATSAPP])) {
            $values[__('Who can see WhatsApp', 'quelora-comments')] = match ($accounts->whatsappAudience) {
                'everyone' => __('Everyone', 'quelora-comments'),
                'onlyme' => __('Only me', 'quelora-comments'),
                default => __('Followers', 'quelora-comments'),
            };
        }

        return [$this->item('social-links', $profile->id, $values)];
    }

    /**
     * Posts by id.
     *
     * @param list<string> $ids
     * @return array<string, PostRecord>
     * @throws DatabaseError
     */
    private function postsById(array $ids): array
    {
        $posts = [];
        foreach ($this->posts->findByIds(array_values(array_unique($ids))) as $post) {
            $posts[$post->id] = $post;
        }

        return $posts;
    }

    /**
     * An export item; values that are null or empty are left out.
     *
     * @param array<string, string|null> $values Name => value.
     * @return array<string, mixed>
     */
    private function item(string $group, string $id, array $values): array
    {
        $data = [];
        foreach ($values as $name => $value) {
            if (null !== $value && '' !== $value) {
                $data[] = ['name' => (string) $name, 'value' => $value];
            }
        }

        return [
            'group_id' => 'quelora-comments-' . $group,
            'group_label' => self::groupLabel($group),
            'group_description' => self::groupDescription($group),
            'item_id' => 'quelora-comments-' . $group . '-' . $id,
            'data' => $data,
        ];
    }

    /**
     * The post a row is about: title and address.
     *
     * @return array<string, string|null>
     */
    private static function post(?PostRecord $post): array
    {
        if (null === $post) {
            return [];
        }

        return [
            __('Post', 'quelora-comments') => $post->title,
            __('Post URL', 'quelora-comments') => $post->link,
        ];
    }

    /**
     * Whether a comment is shown, and who removed it otherwise (decision D77).
     */
    private static function status(CommentRecord $comment): string
    {
        if ($comment->visible) {
            return __('Published', 'quelora-comments');
        }

        if ($comment->pending()) {
            return __('Pending approval', 'quelora-comments');
        }

        return $comment->deletedByAuthor()
            ? __('Deleted by its author', 'quelora-comments')
            : __('Hidden by a moderator', 'quelora-comments');
    }

    /**
     * The kind of a notification, in words.
     */
    private static function action(string $type): string
    {
        return match ($type) {
            'reply' => __('Reply', 'quelora-comments'),
            'like' => __('Like', 'quelora-comments'),
            'mention' => __('Mention', 'quelora-comments'),
            'comment' => __('Comment on a post', 'quelora-comments'),
            'share' => __('Share', 'quelora-comments'),
            'follower' => __('New follower', 'quelora-comments'),
            'follower-request' => __('Follow request', 'quelora-comments'),
            'follow-approval' => __('Follow request approved', 'quelora-comments'),
            default => $type,
        };
    }

    /**
     * The status of a follow request, in words.
     */
    private static function requestStatus(string $status): string
    {
        return match ($status) {
            FollowRequestRecord::APPROVED => __('Approved', 'quelora-comments'),
            FollowRequestRecord::REJECTED => __('Rejected', 'quelora-comments'),
            default => __('Pending', 'quelora-comments'),
        };
    }

    private static function yes(bool $value): string
    {
        return $value ? __('Yes', 'quelora-comments') : __('No', 'quelora-comments');
    }

    /**
     * A stored date (`datetime(3)`, UTC) to the second.
     */
    private static function date(string $stored): string
    {
        return substr($stored, 0, 19) . ' UTC';
    }

    private static function groupLabel(string $group): string
    {
        return match ($group) {
            'profile' => __('Comment profile', 'quelora-comments'),
            'comments' => __('Comments and replies', 'quelora-comments'),
            'likes' => __('Likes', 'quelora-comments'),
            'bookmarks' => __('Bookmarks', 'quelora-comments'),
            'shares' => __('Shares', 'quelora-comments'),
            'blocks' => __('Blocked members', 'quelora-comments'),
            'follows' => __('Follows', 'quelora-comments'),
            'follow-requests' => __('Follow requests', 'quelora-comments'),
            'reports' => __('Reports', 'quelora-comments'),
            'push-subscriptions' => __('Push notification subscriptions', 'quelora-comments'),
            'social-links' => __('Profile links', 'quelora-comments'),
            'audio' => __('Audio recordings', 'quelora-comments'),
            default => __('Comment notifications', 'quelora-comments'),
        };
    }

    private static function groupDescription(string $group): string
    {
        return match ($group) {
            'profile' => __('The account\'s profile in the comment area, with its settings.', 'quelora-comments'),
            'comments' => __('Comments and replies written in the comment area.', 'quelora-comments'),
            'likes' => __('Posts and comments liked in the comment area.', 'quelora-comments'),
            'bookmarks' => __('Posts saved in the comment area.', 'quelora-comments'),
            'shares' => __('Posts shared from the comment area.', 'quelora-comments'),
            'blocks' => __('Members blocked in the comment area.', 'quelora-comments'),
            'follows' => __('Members followed, and members following, in the comment area.', 'quelora-comments'),
            'follow-requests' => __('Requests to follow sent and received in the comment area.', 'quelora-comments'),
            'reports' => __('Comments and members reported to the moderators.', 'quelora-comments'),
            'push-subscriptions' => __(
                'Browsers that receive push notifications of the comment area, by their push service address.',
                'quelora-comments'
            ),
            'social-links' => __(
                'Social accounts and website added to the profile in the comment area.',
                'quelora-comments'
            ),
            'audio' => __('Voice recordings of audio comments, as recorded in the browser.', 'quelora-comments'),
            default => __(
                'Notifications of other members\' replies, mentions, likes and follows.',
                'quelora-comments'
            ),
        };
    }
}
