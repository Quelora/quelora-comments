<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\NativeComments;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Id\ObjectId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\NativeComments\GuestProfile;

/**
 * The import of native WordPress comments (stage 4.8): what is imported, threads, authors, text and dates,
 * idempotency and counters.
 */
final class NativeCommentImporterTest extends NativeImportTestCase
{
    public function test_only_approved_comments_are_imported(): void
    {
        $post = $this->wpPost();
        $approved = $this->nativeComment($post);
        $untyped = $this->nativeComment($post);
        // WordPress before 5.5 stored comments with an empty type.
        $this->db()->update($this->db()->comments, ['comment_type' => ''], ['comment_ID' => $untyped]);
        $left = [
            'pending' => $this->nativeComment($post, ['comment_approved' => '0']),
            'spam' => $this->nativeComment($post, ['comment_approved' => 'spam']),
            'trash' => $this->nativeComment($post, ['comment_approved' => 'trash']),
            'post-trashed' => $this->nativeComment($post, ['comment_approved' => 'post-trashed']),
            'pingback' => $this->nativeComment($post, ['comment_type' => 'pingback']),
            'trackback' => $this->nativeComment($post, ['comment_type' => 'trackback']),
            'note' => $this->nativeComment($post, ['comment_type' => 'note']),
            'review' => $this->nativeComment($post, ['comment_type' => 'review']),
        ];

        $this->importAll();

        $this->assertNotNull($this->imported($approved));
        $this->assertNotNull($this->imported($untyped));
        foreach ($left as $kind => $id) {
            $this->assertNull($this->map()->find($id), "{$kind} is not imported nor recorded");
        }
        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertSame(2, $this->counter(TableRegistry::POSTS, 'commentCount', $this->queloraPost($post)->id));
    }

    public function test_comments_of_posts_that_take_no_comments_wait_until_they_do(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        $draft = $this->wpPost(['post_status' => 'draft']);
        $private = $this->wpPost(['post_status' => 'private']);
        $product = $this->wpPost(['post_type' => 'quelora_product']);
        update_option(OptionNames::POST_TYPES, ['post', 'page']);
        $onDraft = $this->nativeComment($draft);
        $onPrivate = $this->nativeComment($private);
        $onProduct = $this->nativeComment($product);

        $this->importAll();

        foreach ([$onDraft, $onPrivate, $onProduct] as $id) {
            $this->assertNull($this->map()->find($id));
        }
        $this->assertSame(0, $this->rowCount(TableRegistry::COMMENTS));

        update_option(OptionNames::POST_TYPES, ['post', 'page', 'quelora_product']);
        $this->importAll();

        $this->assertNotNull($this->imported($onProduct), 'Enabling the type lets a later run import them.');
        $this->assertSame(1, $this->rowCount(TableRegistry::COMMENTS));
        unregister_post_type('quelora_product');
    }

    public function test_a_post_the_backfill_has_not_reached_gets_its_row(): void
    {
        $post = $this->withoutRow($this->wpPost());
        $comment = $this->nativeComment($post);

        $this->importAll();

        $quelora = $this->posts()->findByEntity(EntityId::fromPostId($post));
        $this->assertNotNull($quelora);
        $this->assertSame($quelora->id, $this->importedOrFail($comment)->post);
        $this->assertSame($quelora->entity, $this->importedOrFail($comment)->entity);
    }

    public function test_threads_keep_their_shape(): void
    {
        $post = $this->wpPost();
        $a = $this->nativeComment($post);
        $b = $this->nativeReply($post, $a);
        $c = $this->nativeReply($post, $b);
        $d = $this->nativeReply($post, $c);
        $e = $this->nativeReply($post, $a);
        $f = $this->nativeComment($post);

        $this->importAll(2);

        [$qa, $qb, $qc, $qd, $qe, $qf] = array_map([$this, 'importedOrFail'], [$a, $b, $c, $d, $e, $f]);
        $this->assertNull($qa->parent);
        $this->assertSame($qa->id, $qa->root);
        $this->assertSame($qa->id, $qb->parent);
        $this->assertSame($qb->id, $qc->parent);
        $this->assertSame($qc->id, $qd->parent);
        $this->assertSame($qa->id, $qe->parent);
        foreach ([$qb, $qc, $qd, $qe] as $reply) {
            $this->assertSame($qa->id, $reply->root, 'Every reply is in the thread of its top-level comment.');
        }
        $this->assertNull($qf->parent);
        $this->assertSame($qf->id, $qf->root);

        $this->assertSame(2, $qa->repliesCount, 'Direct replies only.');
        $this->assertSame(1, $qb->repliesCount);
        $this->assertSame(1, $qc->repliesCount);
        $this->assertSame(0, $qd->repliesCount);
        $postId = $this->queloraPost($post)->id;
        $this->assertSame(6, $this->counter(TableRegistry::POSTS, 'commentCount', $postId));
        $this->assertCountersMatchRecount(
            [$postId],
            [$qa->profileId],
            [$qa->id, $qb->id, $qc->id, $qd->id, $qe->id, $qf->id]
        );
    }

    public function test_a_reply_to_a_comment_that_is_not_imported_hangs_from_the_nearest_imported_ancestor(): void
    {
        $post = $this->wpPost();
        $top = $this->nativeComment($post);
        $pending = $this->nativeReply($post, $top, ['comment_approved' => '0']);
        $underPending = $this->nativeReply($post, $pending);
        $spam = $this->nativeComment($post, ['comment_approved' => 'spam']);
        $underSpam = $this->nativeReply($post, $spam);
        $empty = $this->nativeReply($post, $top, ['comment_content' => '<img src="https://example.org/a.png">']);
        $underEmpty = $this->nativeReply($post, $empty);
        $orphan = $this->nativeReply($post, $top);
        $this->db()->delete($this->db()->comments, ['comment_ID' => $top]);
        $afterDeleted = $this->nativeReply($post, $orphan);

        $this->importAll();

        $qOrphan = $this->importedOrFail($orphan);
        $this->assertNull($qOrphan->parent, 'Its parent was deleted: it becomes a top-level comment.');
        $this->assertSame($qOrphan->id, $qOrphan->root);
        $this->assertSame($qOrphan->id, $this->importedOrFail($afterDeleted)->parent);
        $this->assertNull($this->importedOrFail($underPending)->parent, 'Pending parent, deleted grandparent.');
        $this->assertNull($this->importedOrFail($underSpam)->parent, 'A spam top-level comment.');
        $this->assertNull($this->importedOrFail($underEmpty)->parent, 'Parent without text, deleted grandparent.');
        $this->assertNull($this->imported($empty));
        $this->assertNotNull($this->map()->find($empty), 'A comment without text is recorded as skipped.');
        $this->assertNull($this->map()->find($empty)->commentId);
    }

    public function test_a_reply_under_a_skipped_comment_joins_the_skipped_comments_parent(): void
    {
        $post = $this->wpPost();
        $top = $this->nativeComment($post);
        $pending = $this->nativeReply($post, $top, ['comment_approved' => '0']);
        $reply = $this->nativeReply($post, $pending);
        $empty = $this->nativeReply($post, $top, ['comment_content' => '<p></p>']);
        $underEmpty = $this->nativeReply($post, $empty);

        $this->importAll();

        $qTop = $this->importedOrFail($top);
        $this->assertSame($qTop->id, $this->importedOrFail($reply)->parent);
        $this->assertSame($qTop->id, $this->importedOrFail($underEmpty)->parent);
        $this->assertSame(2, $this->comments()->findById($qTop->id)?->repliesCount);
    }

    public function test_a_parent_stored_after_its_reply_is_imported_first(): void
    {
        $post = $this->wpPost();
        $reply = $this->nativeComment($post);
        $parent = $this->nativeComment($post);
        $this->db()->update($this->db()->comments, ['comment_parent' => $parent], ['comment_ID' => $reply]);

        $this->importAll(1);

        $qParent = $this->importedOrFail($parent);
        $this->assertSame($qParent->id, $this->importedOrFail($reply)->parent);
        $this->assertSame(1, $qParent->repliesCount);
        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS), 'The parent is imported once.');
    }

    public function test_a_parent_cycle_ends(): void
    {
        $post = $this->wpPost();
        $first = $this->nativeComment($post);
        $second = $this->nativeReply($post, $first);
        $this->db()->update($this->db()->comments, ['comment_parent' => $second], ['comment_ID' => $first]);

        $this->importAll();

        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS));
        $qFirst = $this->importedOrFail($first);
        $qSecond = $this->importedOrFail($second);
        $this->assertTrue(
            (null === $qFirst->parent) !== (null === $qSecond->parent),
            'One of them is the top-level comment of the other.'
        );
    }

    public function test_members_comments_belong_to_their_profiles_and_guests_to_the_placeholder(): void
    {
        $post = $this->wpPost();
        $known = self::factory()->user->create(['role' => 'subscriber']);
        $knownProfile = $this->makeProfile('knownmember', $known);
        $newcomer = self::factory()->user->create([
            'role' => 'author',
            'user_email' => 'newcomer@example.org',
            'first_name' => 'New',
            'last_name' => 'Comer',
        ]);
        $byKnown = $this->nativeComment($post, ['user_id' => $known, 'comment_author' => 'Known']);
        $byNewcomer = $this->nativeComment($post, ['user_id' => $newcomer, 'comment_author' => 'Newcomer']);
        $byGuest = $this->nativeComment($post);
        $byOtherGuest = $this->nativeComment($post, [
            'comment_author' => 'Another Synthetic Guest',
            'comment_author_email' => 'another.guest@example.org',
        ]);
        $byGone = $this->nativeComment($post, ['user_id' => 999999, 'comment_author' => 'Gone']);

        $this->importAll();

        $this->assertSame($knownProfile->id, $this->importedOrFail($byKnown)->profileId);
        $this->assertSame($knownProfile->author, $this->importedOrFail($byKnown)->author);
        $this->assertSame(1, $this->counter(TableRegistry::PROFILES, 'commentsCount', $knownProfile->id));
        $this->assertSame(
            $knownProfile->lastActivityDate,
            $this->profiles()->findById($knownProfile->id)?->lastActivityDate,
            'An import is not the member\'s activity.'
        );

        $newProfile = $this->profiles()->findByWpUserId($newcomer);
        $this->assertNotNull($newProfile, 'Created as on a first interaction.');
        $this->assertSame(AuthorId::fromUserId($newcomer), $newProfile->author);
        $this->assertSame('newcomer', $newProfile->name);
        $this->assertSame('New', $newProfile->givenName);
        $this->assertSame($newProfile->id, $this->importedOrFail($byNewcomer)->profileId);

        $guest = $this->profiles()->findByAuthor(GuestProfile::AUTHOR);
        $this->assertNotNull($guest);
        foreach ([$byGuest, $byOtherGuest, $byGone] as $id) {
            $this->assertSame($guest->id, $this->importedOrFail($id)->profileId, 'One placeholder for every guest.');
            $this->assertSame(GuestProfile::AUTHOR, $this->importedOrFail($id)->author);
        }
        $this->assertSame('guest', $guest->name);
        $this->assertSame('Guest', $guest->givenName);
        $this->assertNull($guest->wpUserId, 'Nobody signs in as the placeholder.');
        $this->assertNull($guest->email);
        $this->assertNull($guest->picture);
        $this->assertFalse($guest->settings->notificationsEmail);
        $this->assertSame(3, $this->counter(TableRegistry::PROFILES, 'commentsCount', $guest->id));
        $this->assertCountersMatchRecount([], [$knownProfile->id, $newProfile->id, $guest->id], []);
    }

    public function test_no_personal_data_of_guests_reaches_the_quelora_tables(): void
    {
        $post = $this->wpPost();
        $this->nativeComment($post);
        $this->nativeReply($post, $this->nativeComment($post));

        $this->importAll();

        $wpdb = $this->db();
        foreach (TableRegistry::baseNames() as $base) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i', $this->tables->name($base)), ARRAY_A);
            $dump = (string) wp_json_encode($rows);
            $private = [self::GUEST_NAME, self::GUEST_EMAIL, self::GUEST_IP, 'guest.example.org', 'Synthetic Agent'];
            foreach ($private as $value) {
                $this->assertStringNotContainsString($value, $dump, "{$base} holds no {$value}");
            }
        }
    }

    public function test_text_is_imported_as_plain_text_with_its_date_and_the_site_language(): void
    {
        $post = $this->wpPost();
        $native = $this->nativeComment($post, [
            'comment_content' => "Read <a href=\"https://example.org/\">this</a> &amp; <strong>that</strong>.<br>Bye",
            'comment_date_gmt' => '2019-05-06 07:08:09',
            'comment_date' => '2019-05-06 07:08:09',
        ]);

        $this->importAll();

        $comment = $this->importedOrFail($native);
        $this->assertSame("Read this & that.\nBye", $comment->text);
        $this->assertSame('2019-05-06 07:08:09.000', $comment->createdAt);
        $this->assertSame($comment->createdAt, $comment->updatedAt);
        $this->assertSame(strtotime('2019-05-06 07:08:09 UTC'), ObjectId::timestamp($comment->id), 'Ids sort by date.');
        $this->assertSame(substr(get_locale(), 0, 2), $comment->language);
        $this->assertTrue($comment->visible);
        $this->assertSame(0, $comment->likesCount);
    }

    public function test_a_comment_without_a_gmt_date_uses_its_local_date(): void
    {
        update_option('timezone_string', '');
        update_option('gmt_offset', 2);
        $post = $this->wpPost();
        $native = $this->nativeComment($post);
        $this->db()->update(
            $this->db()->comments,
            ['comment_date' => '2018-03-04 12:00:00', 'comment_date_gmt' => '0000-00-00 00:00:00'],
            ['comment_ID' => $native]
        );

        $this->importAll();

        $this->assertSame('2018-03-04 10:00:00.000', $this->importedOrFail($native)->createdAt);
    }

    public function test_ids_follow_the_native_dates_so_threads_read_in_order(): void
    {
        $post = $this->wpPost();
        $older = $this->nativeComment($post, ['comment_date_gmt' => '2015-01-01 00:00:00']);
        $newer = $this->nativeComment($post, ['comment_date_gmt' => '2016-01-01 00:00:00']);
        $quelora = $this->queloraPost($post);
        $this->clock->advance(86_400_000);
        $live = $this->makeComment($quelora, $this->makeProfile('livemember'));

        $this->importAll();

        $ids = [$this->importedOrFail($older)->id, $this->importedOrFail($newer)->id, $live->id];
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        $this->assertSame($ids, $sorted);
    }

    public function test_importing_twice_changes_nothing_and_a_later_run_imports_only_new_comments(): void
    {
        $post = $this->wpPost();
        $member = self::factory()->user->create();
        $top = $this->nativeComment($post, ['user_id' => $member]);
        $this->nativeReply($post, $top);
        $this->nativeReply($post, $top, ['comment_content' => '<br>']);
        $quelora = $this->queloraPost($post);
        $existing = $this->makeComment($quelora, $this->makeProfile('earlymember'));

        $this->importAll();
        $snapshot = $this->snapshot();

        $this->importAll();
        $this->importAll(1);

        $this->assertSame($snapshot, $this->snapshot(), 'Nothing is imported twice.');
        $this->assertSame(3, $this->counter(TableRegistry::POSTS, 'commentCount', $quelora->id));

        $late = $this->nativeReply($post, $top);
        $this->importAll();

        $this->assertSame(4, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertSame($this->importedOrFail($top)->id, $this->importedOrFail($late)->parent);
        $this->assertSame(2, $this->importedOrFail($top)->repliesCount);
        $this->assertSame(4, $this->counter(TableRegistry::POSTS, 'commentCount', $quelora->id));
        $this->assertCountersMatchRecount(
            [$quelora->id],
            [$this->importedOrFail($top)->profileId, $existing->profileId],
            [$this->importedOrFail($top)->id, $existing->id]
        );
    }

    public function test_post_counters_match_the_native_comments(): void
    {
        $first = $this->wpPost();
        $second = $this->wpPost();
        foreach ([$first => 3, $second => 5] as $post => $count) {
            $parent = 0;
            for ($i = 0; $i < $count; ++$i) {
                $parent = $this->nativeComment($post, ['comment_parent' => $i % 2 === 1 ? $parent : 0]);
            }
            $this->nativeComment($post, ['comment_type' => 'pingback']);
            $this->nativeComment($post, ['comment_approved' => '0']);
        }

        $this->importAll(2);

        foreach ([$first => 3, $second => 5] as $post => $count) {
            $native = get_comments(['post_id' => $post, 'status' => 'approve', 'type' => 'comment', 'count' => true]);
            $this->assertSame($count, (int) $native);
            $this->assertSame(
                $count,
                $this->counter(TableRegistry::POSTS, 'commentCount', $this->queloraPost($post)->id)
            );
        }
    }

    public function test_the_caches_of_changed_posts_and_profiles_are_bumped(): void
    {
        $post = $this->wpPost();
        $other = $this->wpPost();
        $member = self::factory()->user->create();
        $profile = $this->makeProfile('cachedmember', $member);
        $this->nativeComment($post, ['user_id' => $member]);
        $quelora = $this->queloraPost($post);
        $untouched = $this->queloraPost($other);
        // WordPress's own object cache, taken for a persistent one: versions outlive a CacheService.
        $previous = wp_using_ext_object_cache(true);
        try {
            $version = static fn (string $tag): string => (new CacheService(new WordPressObjectCache()))->version($tag);
            $before = $version(CacheService::post($quelora->id));
            $otherBefore = $version(CacheService::post($untouched->id));
            $profileBefore = $version(CacheService::profile($profile->id));

            $this->importAll();

            $this->assertNotSame($before, $version(CacheService::post($quelora->id)));
            $this->assertSame($otherBefore, $version(CacheService::post($untouched->id)));
            $this->assertNotSame($profileBefore, $version(CacheService::profile($profile->id)));
        } finally {
            wp_using_ext_object_cache($previous);
        }
    }

    /**
     * The Quelora post of a WordPress post.
     */
    private function queloraPost(int $wpPostId): PostRecord
    {
        $post = $this->posts()->findByEntity(EntityId::fromPostId($wpPostId));
        $this->assertNotNull($post);

        return $post;
    }

    /**
     * Every comment row and every map row, to compare two moments.
     *
     * @return array{comments: mixed, map: mixed, profiles: mixed, posts: mixed}
     */
    private function snapshot(): array
    {
        $wpdb = $this->db();
        $read = fn (string $base, string $order): mixed => $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i ORDER BY %i', $this->tables->name($base), $order),
            ARRAY_A
        );

        return [
            'comments' => $read(TableRegistry::COMMENTS, '_id'),
            'map' => $read(TableRegistry::COMMENT_IMPORTS, 'source_id'),
            'profiles' => $read(TableRegistry::PROFILES, '_id'),
            'posts' => $read(TableRegistry::POSTS, '_id'),
        ];
    }
}
