<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use WP_UnitTestCase;
use wpdb;

/**
 * Builds the repositories against the real tables, plus small fixtures.
 *
 * The WordPress test suite runs each test inside a transaction and rolls it back afterwards. The Transaction given
 * to the repositories is therefore built with `insideOuterTransaction: true`: every unit of work becomes a
 * SAVEPOINT, so nothing a test writes is committed and tests stay isolated (TransactionTest covers the production
 * mode separately).
 */
abstract class RepositoryTestCase extends WP_UnitTestCase
{
    /**
     * 2026-12-05 00:00:00 UTC, the epoch of the identifier test vectors.
     */
    protected const START_MS = 1796428800000;

    protected FixedClock $clock;

    protected ObjectIdGenerator $ids;

    protected TableRegistry $tables;

    protected Transaction $transaction;

    protected Counters $counters;

    public function set_up(): void
    {
        parent::set_up();

        $this->clock = new FixedClock(self::START_MS);
        // Ids follow the test clock, so ids created later sort after earlier ones.
        $this->ids = new ObjectIdGenerator(fn (): int => intdiv($this->clock->now, 1000), "\x0a\x1b\x2c\x3d\x4e", 0);
        $this->tables = new TableRegistry($this->db()->prefix);
        $this->transaction = new Transaction($this->db(), true);
        $this->counters = new Counters($this->db(), $this->tables);
    }

    protected function db(): wpdb
    {
        global $wpdb;

        return $wpdb;
    }

    protected function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->now);
    }

    protected function posts(): PostRepository
    {
        return new PostRepository($this->db(), $this->tables, $this->counters, $this->clock);
    }

    protected function profiles(): ProfileRepository
    {
        return new ProfileRepository($this->db(), $this->tables, $this->clock);
    }

    protected function comments(): CommentRepository
    {
        return new CommentRepository($this->db(), $this->tables, $this->counters, $this->transaction, $this->clock);
    }

    protected function likes(): LikeRepository
    {
        return new LikeRepository(
            $this->db(),
            $this->tables,
            $this->counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
    }

    protected function bookmarks(): BookmarkRepository
    {
        return new BookmarkRepository(
            $this->db(),
            $this->tables,
            $this->counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
    }

    protected function shares(): ShareRepository
    {
        return new ShareRepository(
            $this->db(),
            $this->tables,
            $this->counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
    }

    protected function blocks(): BlockRepository
    {
        return new BlockRepository(
            $this->db(),
            $this->tables,
            $this->counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
    }

    protected function reports(): ReportRepository
    {
        return new ReportRepository($this->db(), $this->tables, $this->transaction, $this->clock, $this->ids);
    }

    protected function follows(): FollowRepository
    {
        return new FollowRepository(
            $this->db(),
            $this->tables,
            $this->counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
    }

    protected function activities(): ActivityRepository
    {
        return new ActivityRepository($this->db(), $this->tables, $this->clock);
    }

    /**
     * Stores a post with zero counters.
     */
    protected function makePost(int $wpPostId = 0): PostRecord
    {
        $post = new PostRecord(
            id: $this->ids->generate(),
            entity: substr(hash('sha256', 'post-' . $this->ids->generate()), 0, 24),
            config: [],
            createdAt: $this->now(),
            updatedAt: $this->now(),
            wpPostId: $wpPostId > 0 ? $wpPostId : null
        );
        $this->posts()->insert($post);

        return $post;
    }

    /**
     * Stores a profile with zero counters.
     */
    protected function makeProfile(string $name, ?int $wpUserId = null): ProfileRecord
    {
        $profile = new ProfileRecord(
            id: $this->ids->generate(),
            author: hash('sha256', $name),
            name: $name,
            lastActivityDate: $this->now(),
            trustLastCalc: $this->now(),
            lastActivityViewed: $this->now(),
            createdAt: $this->now(),
            updatedAt: $this->now(),
            wpUserId: $wpUserId
        );
        $this->profiles()->insert($profile);

        return $profile;
    }

    /**
     * Builds (does not store) a visible comment, or a reply when a parent is given.
     */
    protected function newComment(PostRecord $post, ProfileRecord $author, ?CommentRecord $parent = null): CommentRecord
    {
        $id = $this->ids->generate();

        return new CommentRecord(
            id: $id,
            post: $post->id,
            entity: $post->entity,
            profileId: $author->id,
            author: $author->author,
            text: 'Text of ' . $id,
            createdAt: $this->now(),
            updatedAt: $this->now(),
            parent: $parent?->id,
            root: null === $parent ? $id : $parent->root
        );
    }

    /**
     * Stores a comment (counting it) and moves the clock, so the next row is strictly newer.
     */
    protected function makeComment(
        PostRecord $post,
        ProfileRecord $author,
        ?CommentRecord $parent = null
    ): CommentRecord {
        $comment = $this->newComment($post, $author, $parent);
        $this->comments()->insert($comment);
        $this->clock->advance(1000);

        return $comment;
    }

    /**
     * Asserts that the stored counters of the given rows equal the recount formulas of specs/data-model.md §12.3,
     * which is what decision D6 promises for every counter except the post's share total.
     *
     * @param list<string> $postIds
     * @param list<string> $profileIds
     * @param list<string> $commentIds
     */
    protected function assertCountersMatchRecount(array $postIds, array $profileIds, array $commentIds): void
    {
        $comments = $this->tables->name('quelora_comments');
        $likes = $this->tables->name('quelora_profile_likes');
        $bookmarks = $this->tables->name('quelora_profile_bookmarks');
        $shares = $this->tables->name('quelora_profile_shares');
        $blocks = $this->tables->name('quelora_profile_blocks');
        $followers = $this->tables->name('quelora_profile_followers');
        $wpdb = $this->db();

        foreach ($postIds as $id) {
            $this->assertSame(
                (int) $wpdb->get_var(
                    $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE post = %s AND visible = 1', $comments, $id)
                ),
                $this->counter('quelora_posts', 'commentCount', $id),
                "posts.commentCount of {$id}"
            );
            $this->assertSame(
                (int) $wpdb->get_var(
                    $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE fk_type = 'post' AND fk_id = %s", $likes, $id)
                ),
                $this->counter('quelora_posts', 'likesCount', $id),
                "posts.likesCount of {$id}"
            );
            $this->assertGreaterThanOrEqual(
                (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE post_id = %s', $shares, $id)),
                $this->counter('quelora_posts', 'sharesCount', $id),
                "posts.sharesCount of {$id} counts every share row"
            );
        }
        foreach ($commentIds as $id) {
            $this->assertSame(
                (int) $wpdb->get_var(
                    $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE parent = %s AND visible = 1', $comments, $id)
                ),
                $this->counter('quelora_comments', 'repliesCount', $id),
                "comments.repliesCount of {$id}"
            );
            $this->assertSame(
                (int) $wpdb->get_var(
                    $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE fk_type = 'comment' AND fk_id = %s", $likes, $id)
                ),
                $this->counter('quelora_comments', 'likesCount', $id),
                "comments.likesCount of {$id}"
            );
        }
        $profileFormulas = [
            'likesCount' => [$likes, 'profile_id'],
            'bookmarksCount' => [$bookmarks, 'profile_id'],
            'sharesCount' => [$shares, 'profile_id'],
            'blockedCount' => [$blocks, 'blocker_id'],
            'followersCount' => [$followers, 'profile_id'],
            'followingCount' => [$followers, 'follower_id'],
        ];
        foreach ($profileIds as $id) {
            foreach ($profileFormulas as $column => [$table, $owner]) {
                $this->assertSame(
                    (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE %i = %s', $table, $owner, $id)),
                    $this->counter('quelora_profiles', $column, $id),
                    "profiles.{$column} of {$id}"
                );
            }
            $this->assertSame(
                (int) $wpdb->get_var(
                    $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE profile_id = %s AND visible = 1', $comments, $id)
                ),
                $this->counter('quelora_profiles', 'commentsCount', $id),
                "profiles.commentsCount of {$id}"
            );
        }
    }

    /**
     * Current value of a counter column, read from the database.
     */
    protected function counter(string $base, string $column, string $id): int
    {
        $value = $this->counters->value($base, $column, $id);
        $this->assertNotNull($value, "{$base} row {$id} exists");

        return (int) $value;
    }

    /**
     * Number of rows matching a column value, read from the database.
     */
    protected function countRows(string $base, string $column, string $value): int
    {
        $wpdb = $this->db();

        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE %i = %s', $this->tables->name($base), $column, $value)
        );
    }
}
