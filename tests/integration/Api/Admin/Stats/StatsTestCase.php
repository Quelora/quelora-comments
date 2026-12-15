<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Stats;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;

/**
 * The statistics routes (specs/admin-api.md T1–T4) on the scenario the fixtures were recorded on: the two posts and
 * the comments of the public cases, then two more posts made by the admin post form (P3), the third one edited.
 *
 * The posts are created one day apart, the first three days before the test clock, so the default range of the last
 * seven days holds all four; the recorded counters are set on them (the first post's like and share, the second's
 * comment and like).
 */
abstract class StatsTestCase extends ModerationTestCase
{
    protected const DAY_MS = 86_400_000;

    /** Entities of the third and fourth posts. */
    protected const ENTITY_3 = 'f1f1f1f1f1f1f1f1f1f10003';
    protected const ENTITY_4 = 'f1f1f1f1f1f1f1f1f1f10004';

    public function set_up(): void
    {
        parent::set_up();
        $posts = $this->table(TableRegistry::POSTS);
        $this->db()->update($posts, [
            'title' => 'Contract fixture post',
            'link' => 'https://example.test/contract-post',
            'likesCount' => 1,
            'sharesCount' => 1,
            'created_at' => $this->daysAgo(3),
        ], ['_id' => $this->post->id]);
        $this->db()->update($posts, [
            'title' => 'Contract fixture post two',
            'link' => 'https://example.test/contract-post-2',
            'likesCount' => 1,
            'commentCount' => 1,
            'created_at' => $this->daysAgo(2),
        ], ['_id' => $this->post2->id]);
        $this->insertPost(self::ENTITY_3, 'Contract fixture post three (edited)', 'contract-post-3', 1);
        $this->insertPost(self::ENTITY_4, 'Contract fixture post four', 'contract-post-4', 0);
    }

    /**
     * A post as the admin post form stores it.
     */
    protected function insertPost(string $entity, ?string $title, string $slug, int $daysAgo): void
    {
        $created = $this->daysAgo($daysAgo);
        $this->posts()->insert(new PostRecord(
            // After the ids of the first two posts, so `_id` orders the four as they were created.
            id: 'ffffffff' . substr($entity, 8),
            entity: $entity,
            config: [],
            createdAt: $created,
            updatedAt: $created,
            title: $title,
            link: 'https://example.test/' . $slug
        ));
    }

    /**
     * A `datetime(3)` some days before the test clock.
     */
    protected function daysAgo(int $days): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->now - $days * self::DAY_MS);
    }

    /**
     * The hours of stored rows as HourlyActivityQuery counts them: `YYYY-MM-DD HH` of each `created_at`.
     *
     * @param list<string> $dates `datetime(3)` values.
     * @return array<string, int> Rows per hour.
     */
    protected static function perHour(array $dates): array
    {
        $hours = [];
        foreach ($dates as $date) {
            $hour = substr($date, 0, 13);
            $hours[$hour] = ($hours[$hour] ?? 0) + 1;
        }

        return $hours;
    }

    /**
     * A column of the stored rows of a table that match a condition.
     *
     * @param array<string, string> $where     Column values.
     * @param string                $condition A literal condition of the test.
     * @return list<string>
     */
    protected function columnOf(string $table, string $column, array $where = [], string $condition = '1 = 1'): array
    {
        $sql = 'SELECT %i FROM %i WHERE ' . $condition;
        $args = [$column, $this->table($table)];
        foreach ($where as $name => $value) {
            $sql .= ' AND %i = %s';
            $args[] = $name;
            $args[] = $value;
        }

        return array_map('strval', $this->db()->get_col($this->db()->prepare($sql, ...$args)));
    }
}
