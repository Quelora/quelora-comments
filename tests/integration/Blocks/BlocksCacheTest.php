<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Blocks;

use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Blocks\BlockOptions;
use Quelora\Comments\Blocks\SiteBlocks;
use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Domain\Moderation\MemberBans;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Privacy\CommentErasure;
use Quelora\Comments\Domain\Privacy\ProfileAnonymizer;
use Quelora\Comments\Domain\Profiles\ImageStore;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Privacy\PersonalDataQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\BlockListsQuery;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Public\Comments\CommentsTestCase;

/**
 * The blocks' cache follows the writes (task 11.2, specs/blocks.md §6): with a persistent object cache (WordPress's
 * own, reported as a drop-in, so the services of the routes, of the moderation and of the plugin's hooks share the
 * versions), a list read once is served from the cache until a comment write, a moderation, a ban, a privacy change,
 * an erasure or a post leaving the public bumps the blocks' version; then the next render reads the change.
 *
 * Each render builds the blocks anew, as the next page view would. Every case first proves the list is cached: a row
 * written around the services stays unseen until the write under test.
 */
final class BlocksCacheTest extends CommentsTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->useDropInCache();
    }

    public function test_a_comment_written_through_the_api(): void
    {
        $this->assertCachedUntil(function (): void {
            $response = $this->dispatch(
                'POST',
                '/comments/' . $this->post->entity . '/comment',
                ['Authorization' => 'Bearer ' . $this->user1['token']],
                ['text' => 'Written through the routes']
            );
            $this->assertSame(201, $response->get_status());
        });
        $this->assertStringContainsString('Written through the routes', $this->recent());
        $this->assertStringContainsString('Written around the services', $this->recent());
    }

    public function test_a_comment_deleted_by_its_author(): void
    {
        $this->undeleted();
        $this->assertStringContainsString('Deleted by its author', $this->recent());
        $this->assertCachedUntil(function (): void {
            $this->assertSame(200, $this->send('comments/delete')->status);
        });
        $this->assertStringNotContainsString('Deleted by its author', $this->recent());
    }

    public function test_a_comment_hidden_by_a_moderator(): void
    {
        $this->assertCachedUntil(function (): void {
            $comments = $this->commentRepository();
            $comment = $comments->findById($this->vars['COMMENT_ID_2']);
            $this->assertNotNull($comment);
            (new CommentModeration($comments, $this->cache()))->hide($comment);
        });
        $this->assertStringNotContainsString('Contract fixture comment from the second user', $this->recent());
    }

    public function test_a_ban(): void
    {
        $this->assertCachedUntil(function (): void {
            (new MemberBans($this->profileRepository(), $this->cache()))->ban($this->user2['profile']);
        });
        $this->assertStringNotContainsString('fixturetwo', $this->recent());
        $this->assertStringNotContainsString('fixturetwo', $this->top());
    }

    public function test_a_member_who_hides_their_activity(): void
    {
        $this->assertCachedUntil(function (): void {
            $response = $this->dispatch(
                'PATCH',
                '/profile/settings',
                ['Authorization' => 'Bearer ' . $this->user2['token']],
                ['key' => 'privacy.showActivity', 'value' => 'onlyme']
            );
            $this->assertSame(200, $response->get_status());
        });
        $this->assertStringNotContainsString('fixturetwo', $this->recent());
        $this->assertStringNotContainsString('fixturetwo', $this->top());
    }

    public function test_an_anonymized_profile(): void
    {
        $this->assertCachedUntil(function (): void {
            // What the personal data eraser and a deleted account do to the profile (decision D87).
            $profiles = $this->profileRepository();
            $anonymizer = new ProfileAnonymizer(
                $profiles,
                new UniqueNameGenerator(
                    static fn (string $name): bool => $profiles->nameExists($name),
                    static fn (int $min, int $max): int => random_int($min, $max),
                    $this->clock
                ),
                new ImageStore($this->clock),
                $this->cache()
            );
            $this->assertTrue($anonymizer->anonymize($this->user2['profile'], $this->user2['userId']));
        });
        $this->assertStringNotContainsString('fixturetwo', $this->recent());
        $this->assertStringNotContainsString('fixturetwo', $this->top());
    }

    public function test_erased_comments(): void
    {
        $this->assertCachedUntil(function (): void {
            // The eraser's comment step, which the plugin's own hooks run in a transaction of their own.
            $tables = new TableRegistry($this->db()->prefix);
            $transaction = new Transaction($this->db(), true);
            $erasure = new CommentErasure(
                new PersonalDataQuery($this->db(), $tables),
                $this->commentRepository($transaction),
                new TranslationRepository($this->db(), $tables, ObjectIdGenerator::fromSystem(), $this->clock),
                $transaction,
                $this->cache(),
                static fn (): string => 'This comment was removed.'
            );
            $this->assertGreaterThan(0, $erasure->erase($this->user2['profile'], 100));
        });
        $this->assertStringNotContainsString('Contract fixture comment from the second user', $this->recent());
    }

    public function test_a_post_that_stops_being_public(): void
    {
        $this->assertCachedUntil(function (): void {
            wp_update_post(['ID' => (int) $this->post->wpPostId, 'post_password' => 'secret']);
        });
        $this->assertStringContainsString('No comments to show.', $this->recent());
    }

    public function test_a_post_in_the_trash(): void
    {
        $this->assertCachedUntil(function (): void {
            wp_trash_post((int) $this->post->wpPostId);
        });
        $this->assertStringContainsString('No commented posts to show.', $this->render(BlockOptions::MOST_COMMENTED));
    }

    /**
     * Reads the lists once, writes a comment around the services (no bump: the list stays the cached one), then runs
     * the write under test and checks that the list is read again.
     */
    private function assertCachedUntil(callable $write): void
    {
        $this->assertStringContainsString('Contract fixture comment from the second user', $this->recent());
        $this->render(BlockOptions::MOST_COMMENTED);
        $this->top();
        $this->comment('AROUND', $this->user1, 'Written around the services', -1000);
        $cached = $this->recent();
        $this->assertStringNotContainsString('Written around the services', $cached, 'The cached list.');

        $write();

        $this->assertNotSame($cached, $this->recent(), 'Read again after the write.');
    }

    /**
     * Recent comments with room for every comment of the scenario.
     */
    private function recent(): string
    {
        return $this->render(BlockOptions::RECENT_COMMENTS);
    }

    /**
     * Top commenters.
     */
    private function top(): string
    {
        return $this->render(BlockOptions::TOP_COMMENTERS);
    }

    /**
     * A block as the next page view renders it.
     */
    private function render(string $block): string
    {
        $options = new WordPressOptionStore();
        $tables = new TableRegistry($this->db()->prefix);

        return (new SiteBlocks(
            new BlockListsQuery($this->db(), $tables),
            EnabledPostTypes::ofSite($options),
            new SitePostConfigStore($options),
            $this->cache(),
            $this->clock,
            new BuildAsset(QUELORA_COMMENTS_DIR, 'https://example.test/plugin/'),
            QUELORA_COMMENTS_DIR,
            'https://example.test/plugin/',
            self::VERSION,
            static fn (): bool => false
        ))->render($block, ['count' => 20]);
    }

    /**
     * A versioned cache over WordPress's object cache, which the drop-in makes persistent.
     */
    private function cache(): CacheService
    {
        return new CacheService(new WordPressObjectCache());
    }

    /**
     * The comments' repository, in savepoint mode inside the test's transaction; one shared Transaction when a caller
     * nests its own run() around the repository's.
     */
    private function commentRepository(?Transaction $transaction = null): CommentRepository
    {
        $tables = new TableRegistry($this->db()->prefix);

        return new CommentRepository(
            $this->db(),
            $tables,
            new Counters($this->db(), $tables),
            $transaction ?? new Transaction($this->db(), true),
            $this->clock
        );
    }

    private function profileRepository(): ProfileRepository
    {
        return new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock);
    }
}
