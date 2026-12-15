<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Cache;

use Closure;

/**
 * Cached reads with version keys (decision D70, docs/architecture.md "Caching").
 *
 * Every cached value depends on one or more tags, such as a post or a profile. Each tag has a version token; the
 * token is part of the key of every value that depends on the tag, so replacing the token (bump()) makes all of
 * them unreachable at once, without listing or deleting keys. Old entries simply expire.
 *
 * With a persistent object cache, versions and values are shared between requests. Without one, nothing is read
 * from or written to the backend (it would be forgotten at the end of the request anyway): values are only
 * memoised for the current request, and a bump still invalidates them within that request.
 *
 * A version token is random rather than a counter: if the backend evicts a version key, the new token cannot
 * collide with one that older cached values still carry.
 */
final class CacheService
{
    /**
     * Tag prefix of a post's thread, replies and stats (by post `_id`).
     */
    private const POST = 'post';

    /**
     * Tag prefix of a profile's reads (by profile `_id`).
     */
    private const PROFILE = 'profile';

    /**
     * Tag of the site-wide lists of the WordPress blocks (recent comments, most commented posts, top commenters).
     */
    private const BLOCKS = 'blocks';

    /** @var Closure(): string */
    private Closure $tokens;

    /**
     * Version tokens already read or bumped by this request.
     *
     * @var array<string, string>
     */
    private array $versions = [];

    /**
     * Values already computed or read by this request, by full key.
     *
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * @param ObjectCache             $cache  The backend; used only when it is persistent.
     * @param (Closure(): string)|null $tokens New version tokens; random by default.
     */
    public function __construct(private ObjectCache $cache, ?Closure $tokens = null)
    {
        $this->tokens = $tokens ?? static fn (): string => bin2hex(random_bytes(8));
    }

    /**
     * The tag of everything a post's thread shows (its comments, replies, counters and stats).
     */
    public static function post(string $postId): string
    {
        return self::POST . ':' . $postId;
    }

    /**
     * The tag of everything shown about a profile.
     */
    public static function profile(string $profileId): string
    {
        return self::PROFILE . ':' . $profileId;
    }

    /**
     * The tag of the WordPress blocks' site-wide lists (task 11.2): bumped by every write that changes what they show
     * (a comment written, edited, deleted, hidden or shown, a ban, an erasure, a member's name, picture or privacy, a
     * post published, unpublished or trashed).
     */
    public static function blocks(): string
    {
        return self::BLOCKS;
    }

    /**
     * Whether cached values are shared between requests.
     */
    public function isPersistent(): bool
    {
        return $this->cache->isPersistent();
    }

    /**
     * The current version token of a tag (for ETags or keys built elsewhere).
     */
    public function version(string $tag): string
    {
        if (isset($this->versions[$tag])) {
            return $this->versions[$tag];
        }
        $token = null;
        if ($this->cache->isPersistent()) {
            $key = self::versionKey($tag);
            $token = $this->cache->get($key);
            if (!is_string($token)) {
                $token = ($this->tokens)();
                // Another request may create the version at the same moment: both then use the stored one.
                if (!$this->cache->add($key, $token, 0)) {
                    $stored = $this->cache->get($key);
                    $token = is_string($stored) ? $stored : $token;
                }
            }
        }

        return $this->versions[$tag] = $token ?? ($this->tokens)();
    }

    /**
     * Invalidates every cached value that depends on the tag, for this request and (with a persistent cache) for
     * every later one. Call it after each write that changes what the tag's reads show.
     */
    public function bump(string $tag): void
    {
        $token = ($this->tokens)();
        $this->versions[$tag] = $token;
        if ($this->cache->isPersistent()) {
            $this->cache->set(self::versionKey($tag), $token, 0);
        }
    }

    /**
     * The cached value for the key at the current versions of its tags, computed and stored on a miss.
     *
     * @template T
     * @param string       $key     What is cached, including every input that changes it (route, page, cursor).
     * @param list<string> $tags    Tags whose bump must invalidate the value.
     * @param int          $ttl     Seconds a stored value lives (the original's guest TTL is 60).
     * @param Closure(): T $compute Builds the value; it must not return null.
     * @return T
     */
    public function remember(string $key, array $tags, int $ttl, Closure $compute): mixed
    {
        $full = $this->valueKey($key, $tags);
        if (array_key_exists($full, $this->values)) {
            return $this->values[$full];
        }
        if ($this->cache->isPersistent()) {
            $stored = $this->cache->get($full);
            if (null !== $stored) {
                return $this->values[$full] = $stored;
            }
        }
        $value = $compute();
        $this->values[$full] = $value;
        if ($this->cache->isPersistent()) {
            $this->cache->set($full, $value, $ttl);
        }

        return $value;
    }

    /**
     * remember() for many values at once whose misses one computation fills: the values of these ids, each cached
     * under its own key and tags, with the missing ones computed together (one query for a page's profiles, say).
     *
     * @template T
     * @param list<string>                                  $ids     Distinct ids.
     * @param Closure(string): string                       $keyOf   The cache key of an id's value.
     * @param Closure(string): list<string>                 $tagsOf  The tags of an id's value.
     * @param int                                           $ttl     Seconds a stored value lives.
     * @param Closure(list<string>): array<string, T>       $compute The values of the missing ids, by id; an id it
     *                                                               leaves out is not cached. Values must not be null.
     * @return array<string, T> By id, in the order of `$ids`.
     */
    public function rememberEach(array $ids, Closure $keyOf, Closure $tagsOf, int $ttl, Closure $compute): array
    {
        $found = [];
        $keys = [];
        $missing = [];
        foreach ($ids as $id) {
            $full = $this->valueKey($keyOf($id), $tagsOf($id));
            $keys[$id] = $full;
            if (array_key_exists($full, $this->values)) {
                $found[$id] = $this->values[$full];
                continue;
            }
            $stored = $this->cache->isPersistent() ? $this->cache->get($full) : null;
            if (null !== $stored) {
                $found[$id] = $this->values[$full] = $stored;
                continue;
            }
            $missing[] = $id;
        }
        if ([] !== $missing) {
            foreach ($compute($missing) as $id => $value) {
                if (!isset($keys[$id]) || null === $value) {
                    continue;
                }
                $found[$id] = $this->values[$keys[$id]] = $value;
                if ($this->cache->isPersistent()) {
                    $this->cache->set($keys[$id], $value, $ttl);
                }
            }
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (array_key_exists($id, $found)) {
                $ordered[$id] = $found[$id];
            }
        }

        return $ordered;
    }

    /**
     * Backend key of a tag's version.
     */
    private static function versionKey(string $tag): string
    {
        return 'v:' . $tag;
    }

    /**
     * Backend key of a value: hashed, because keys and tag lists can exceed the key length some backends allow
     * (Memcached: 250 bytes).
     *
     * @param list<string> $tags
     */
    private function valueKey(string $key, array $tags): string
    {
        $parts = [$key];
        foreach ($tags as $tag) {
            $parts[] = $tag . '=' . $this->version($tag);
        }

        return 'c:' . md5(implode("\n", $parts));
    }
}
