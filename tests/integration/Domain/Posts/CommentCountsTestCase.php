<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Seo\CloudCommentCounts;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Domain\Posts\CommentCounts;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostCommentCounts;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * The comment counts of task 3.15, built as Plugin builds them, with fresh state per test (the plugin's own instance
 * remembers the counts it read), and posts with Quelora comments.
 */
abstract class CommentCountsTestCase extends RepositoryTestCase
{
    protected EnabledPostTypes $types;

    protected PostCommentCounts $local;

    protected CommentCounts $counts;

    public function set_up(): void
    {
        parent::set_up();
        $this->buildCounts();
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::MODE);
        parent::tear_down();
    }

    /**
     * (Re)builds the counts, empty.
     */
    protected function buildCounts(): void
    {
        $options = new WordPressOptionStore();
        $this->types = EnabledPostTypes::ofSite($options);
        $this->local = new PostCommentCounts($this->db(), $this->tables);
        $this->counts = new CommentCounts(
            $this->types,
            $this->local,
            new CloudCommentCounts($this->snapshots(), new ClientId($options)),
            static fn (): bool => CloudMode::CLOUD === (new CloudMode(new WordPressOptionStore()))->current()
        );
    }

    /**
     * A published post with open comments whose Quelora post has this many comments.
     *
     * @param array<string, mixed> $args wp_insert_post() arguments.
     */
    protected function postWithComments(int $count, array $args = []): int
    {
        $postId = self::factory()->post->create(
            array_merge(['post_status' => 'publish', 'comment_status' => 'open'], $args)
        );
        if ($count > 0) {
            $this->setCount($postId, $count);
        }

        return $postId;
    }

    /**
     * Sets the `commentCount` of the post's Quelora post, created on publish (decision D73).
     */
    protected function setCount(int $postId, int $count): void
    {
        $updated = $this->db()->update(
            $this->tables->name(TableRegistry::POSTS),
            ['commentCount' => $count],
            ['entity' => EntityId::fromPostId($postId)]
        );
        $this->assertSame(1, $updated, 'The post has a Quelora post.');
    }

    /**
     * The `_id` of the post's Quelora post.
     */
    protected function queloraId(int $postId): string
    {
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);

        return $record->id;
    }

    /**
     * Switches the site to cloud mode (the option only: the plugin's hooks stay as they were registered).
     */
    protected function cloudMode(): void
    {
        update_option(OptionNames::MODE, CloudMode::CLOUD);
    }

    /**
     * The thread snapshots of cloud mode.
     */
    protected function snapshots(): CloudThreadSnapshots
    {
        return new CloudThreadSnapshots(new WordPressTransients(), new WordPressOptionStore());
    }

    /**
     * Stores a snapshot of the post's cloud thread with this total.
     */
    protected function snapshot(int $postId, int $total): void
    {
        $this->snapshots()->save($postId, (new ClientId(new WordPressOptionStore()))->current(), $total, [], time());
    }

    /**
     * Number of statements the callback runs.
     *
     * @param callable(): mixed $callback
     */
    protected function queriesOf(callable $callback): int
    {
        return count($this->statementsOf($callback));
    }

    /**
     * The statements the callback runs.
     *
     * @param callable(): mixed $callback
     * @return list<string>
     */
    protected function statementsOf(callable $callback): array
    {
        $statements = [];
        $record = static function (string $query) use (&$statements): string {
            $statements[] = $query;

            return $query;
        };
        add_filter('query', $record);
        try {
            $callback();
        } finally {
            remove_filter('query', $record);
        }

        return $statements;
    }
}
