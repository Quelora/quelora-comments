<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry as T;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the recount writes the plugin's own counters, in batches.

/**
 * Recomputes the denormalized counters from the relations (specs/data-model.md §12.3), the import's final step: the
 * package's counts may include documents the cloud did not export. Three passes over the whole tables, 1,000 rows a
 * batch in `_id` order: posts, comments, profiles. Each batch counts through derived tables (MySQL cannot read the
 * table an UPDATE writes in a subquery) and bumps the cache versions of the posts and profiles it wrote.
 */
final class CounterRecount
{
    public const POSTS = 'posts';

    public const COMMENTS = 'comments';

    public const PROFILES = 'profiles';

    /** The passes, in order. */
    public const PASSES = [self::POSTS, self::COMMENTS, self::PROFILES];

    public function __construct(private wpdb $db, private T $tables, private ?CacheService $cache = null)
    {
    }

    /**
     * Recounts up to `$limit` rows of the pass after `$after`.
     *
     * @return array{last: string, more: bool}
     * @throws DatabaseError
     */
    public function batch(string $pass, string $after, int $limit): array
    {
        $base = [self::POSTS => T::POSTS, self::COMMENTS => T::COMMENTS, self::PROFILES => T::PROFILES][$pass] ?? null;
        if (null === $base) {
            return ['last' => $after, 'more' => false];
        }
        $wpdb = $this->db;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT _id FROM %i WHERE _id > %s ORDER BY _id LIMIT %d',
            $this->tables->name($base),
            $after,
            $limit
        ));
        $this->failOnError();
        $ids = array_map('strval', $ids);
        if ([] === $ids) {
            return ['last' => $after, 'more' => false];
        }
        match ($pass) {
            self::POSTS => $this->posts($ids),
            self::COMMENTS => $this->comments($ids),
            default => $this->profiles($ids),
        };
        if (null !== $this->cache && self::COMMENTS !== $pass) {
            foreach ($ids as $id) {
                $this->cache->bump(self::POSTS === $pass ? CacheService::post($id) : CacheService::profile($id));
            }
            $this->cache->bump(CacheService::blocks());
        }

        return ['last' => $ids[count($ids) - 1], 'more' => count($ids) >= $limit];
    }

    /**
     * `commentCount` (visible comments at every depth), `likesCount`, and `sharesCount` (never below the stored value:
     * anonymous shares have no row).
     *
     * @param list<string> $ids
     * @throws DatabaseError
     */
    private function posts(array $ids): void
    {
        $in = self::in($ids);
        $sql = 'UPDATE %i p'
            . ' LEFT JOIN (SELECT post, COUNT(*) n FROM %i WHERE visible = 1 AND post IN (' . $in . ') GROUP BY post) c'
            . ' ON c.post = p._id'
            . " LEFT JOIN (SELECT fk_id, COUNT(*) n FROM %i WHERE fk_type = 'post' AND fk_id IN (" . $in . ')'
            . ' GROUP BY fk_id) l ON l.fk_id = p._id'
            . ' LEFT JOIN (SELECT post_id, COUNT(*) n FROM %i WHERE post_id IN (' . $in . ') GROUP BY post_id) s'
            . ' ON s.post_id = p._id'
            . ' SET p.commentCount = COALESCE(c.n, 0), p.likesCount = COALESCE(l.n, 0),'
            . ' p.sharesCount = GREATEST(p.sharesCount, COALESCE(s.n, 0))'
            . ' WHERE p._id IN (' . $in . ')';
        $this->run($sql, [
            [$this->tables->name(T::POSTS), $this->tables->name(T::COMMENTS)],
            $ids,
            [$this->tables->name(T::PROFILE_LIKES)],
            $ids,
            [$this->tables->name(T::PROFILE_SHARES)],
            $ids,
            $ids,
        ]);
    }

    /**
     * `repliesCount` (visible direct replies) and `likesCount`.
     *
     * @param list<string> $ids
     * @throws DatabaseError
     */
    private function comments(array $ids): void
    {
        $in = self::in($ids);
        $sql = 'UPDATE %i c'
            . ' LEFT JOIN (SELECT parent, COUNT(*) n FROM %i WHERE visible = 1 AND parent IN (' . $in . ')'
            . ' GROUP BY parent) r ON r.parent = c._id'
            . " LEFT JOIN (SELECT fk_id, COUNT(*) n FROM %i WHERE fk_type = 'comment' AND fk_id IN (" . $in . ')'
            . ' GROUP BY fk_id) l ON l.fk_id = c._id'
            . ' SET c.repliesCount = COALESCE(r.n, 0), c.likesCount = COALESCE(l.n, 0)'
            . ' WHERE c._id IN (' . $in . ')';
        $this->run($sql, [
            [$this->tables->name(T::COMMENTS), $this->tables->name(T::COMMENTS)],
            $ids,
            [$this->tables->name(T::PROFILE_LIKES)],
            $ids,
            $ids,
        ]);
    }

    /**
     * Likes, bookmarks and shares given, blocks made, visible comments, followers and followings (D89).
     *
     * @param list<string> $ids
     * @throws DatabaseError
     */
    private function profiles(array $ids): void
    {
        $in = self::in($ids);
        $counts = [
            'likesCount' => [T::PROFILE_LIKES, 'profile_id', ''],
            'bookmarksCount' => [T::PROFILE_BOOKMARKS, 'profile_id', ''],
            'sharesCount' => [T::PROFILE_SHARES, 'profile_id', ''],
            'blockedCount' => [T::PROFILE_BLOCKS, 'blocker_id', ''],
            'commentsCount' => [T::COMMENTS, 'profile_id', 'visible = 1 AND '],
            'followersCount' => [T::PROFILE_FOLLOWERS, 'profile_id', ''],
            'followingCount' => [T::PROFILE_FOLLOWERS, 'follower_id', ''],
        ];
        $joins = '';
        $sets = [];
        $args = [[$this->tables->name(T::PROFILES)]];
        $alias = 0;
        foreach ($counts as $column => [$base, $key, $filter]) {
            ++$alias;
            $joins .= ' LEFT JOIN (SELECT %i k, COUNT(*) n FROM %i WHERE ' . $filter . '%i IN (' . $in . ')'
                . " GROUP BY %i) j{$alias} ON j{$alias}.k = pr._id";
            $sets[] = "pr.%i = COALESCE(j{$alias}.n, 0)";
            $args[] = [$key, $this->tables->name($base), $key];
            $args[] = $ids;
            $args[] = [$key];
        }
        $sql = 'UPDATE %i pr' . $joins . ' SET ' . implode(', ', $sets) . ' WHERE pr._id IN (' . $in . ')';
        $args[] = array_keys($counts);
        $args[] = $ids;
        $this->run($sql, $args);
    }

    /**
     * Runs a prepared statement whose arguments come in groups, in placeholder order.
     *
     * @param list<list<string>> $groups
     * @throws DatabaseError
     */
    private function run(string $sql, array $groups): void
    {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statements above, placeholders only.
        $wpdb->query($wpdb->prepare($sql, array_merge(...$groups)));
        $this->failOnError();
    }

    /**
     * @param list<string> $ids
     */
    private static function in(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '%s'));
    }

    /**
     * @throws DatabaseError
     */
    private function failOnError(): void
    {
        if ('' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError('Could not recount the counters: ' . $this->db->last_error);
        }
    }
}
