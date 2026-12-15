<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Cache;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;

/**
 * Covers the version keys of decision D70: a bump invalidates every value of its tag at once, in the same request
 * and in later ones, and without a persistent cache nothing touches the backend.
 */
final class CacheServiceTest extends TestCase
{
    private FixedClock $clock;

    private int $computed = 0;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(1796428800000);
        $this->computed = 0;
    }

    public function testAPersistentCacheSharesValuesBetweenRequests(): void
    {
        $backend = new InMemoryPersistentCache($this->clock);
        $first = new CacheService($backend);
        $second = new CacheService($backend);

        self::assertSame('page 1', $this->page($first, 'p1'));
        self::assertSame('page 1', $this->page($first, 'p1'));
        self::assertSame('page 1', $this->page($second, 'p1'));
        self::assertSame(1, $this->computed);
        self::assertTrue($first->isPersistent());
    }

    public function testABumpInvalidatesEveryPageOfThePostInTheSameRequestAndLaterOnes(): void
    {
        $backend = new InMemoryPersistentCache($this->clock);
        $request = new CacheService($backend);
        $this->page($request, 'p1');
        $this->page($request, 'p1', 'cursor');
        $this->page($request, 'p2');
        self::assertSame(3, $this->computed);

        $request->bump(CacheService::post('p1'));

        self::assertSame('page 4', $this->page($request, 'p1'), 'Same request: recomputed.');
        self::assertSame('page 5', $this->page($request, 'p1', 'cursor'), 'Every page of the post.');
        self::assertSame('page 3', $this->page($request, 'p2'), 'Other posts keep their pages.');
        $next = new CacheService($backend);
        self::assertSame('page 4', $this->page($next, 'p1'), 'Later requests see the new version.');
        self::assertSame(5, $this->computed);
    }

    public function testValuesMayDependOnSeveralTags(): void
    {
        $request = new CacheService(new InMemoryPersistentCache($this->clock));

        self::assertSame('v1', $this->mixed($request));
        $request->bump(CacheService::profile('u1'));
        self::assertSame('v2', $this->mixed($request));
        $request->bump(CacheService::post('p1'));
        self::assertSame('v3', $this->mixed($request));
        self::assertSame('v3', $this->mixed($request));
    }

    public function testStoredValuesExpire(): void
    {
        $backend = new InMemoryPersistentCache($this->clock);
        $this->page(new CacheService($backend), 'p1');

        $this->clock->advance(59000);
        $this->page(new CacheService($backend), 'p1');
        self::assertSame(1, $this->computed);
        $this->clock->advance(2000);
        $this->page(new CacheService($backend), 'p1');
        self::assertSame(2, $this->computed);
    }

    public function testWithoutAPersistentCacheValuesLiveForOneRequestAndTheBackendIsNeverUsed(): void
    {
        // This double throws on any use: the pass-through mode must not read or write it.
        $backend = new InMemoryPersistentCache($this->clock, false);
        $request = new CacheService($backend);

        self::assertSame('page 1', $this->page($request, 'p1'));
        self::assertSame('page 1', $this->page($request, 'p1'), 'Memoised within the request.');
        $request->bump(CacheService::post('p1'));
        self::assertSame('page 2', $this->page($request, 'p1'), 'A bump still invalidates within the request.');
        self::assertSame('page 3', $this->page(new CacheService($backend), 'p1'), 'Nothing survives the request.');
        self::assertFalse($request->isPersistent());
    }

    public function testVersionsAreStableUntilBumped(): void
    {
        $backend = new InMemoryPersistentCache($this->clock);
        $request = new CacheService($backend);
        $tag = CacheService::post('p1');
        $version = $request->version($tag);

        self::assertSame($version, $request->version($tag));
        self::assertSame($version, (new CacheService($backend))->version($tag));
        $request->bump($tag);
        self::assertNotSame($version, $request->version($tag));
        self::assertSame($request->version($tag), (new CacheService($backend))->version($tag));
    }

    public function testRememberEachComputesTheMissingValuesTogether(): void
    {
        $backend = new InMemoryPersistentCache($this->clock);
        $calls = [];
        $each = function (CacheService $cache, array $ids) use (&$calls): array {
            return $cache->rememberEach(
                $ids,
                static fn (string $id): string => 'fields:' . $id,
                static fn (string $id): array => [CacheService::profile($id)],
                60,
                function (array $missing) use (&$calls): array {
                    $calls[] = $missing;

                    return array_combine(
                        $missing,
                        array_map(static fn (string $id): string => $id . count($calls), $missing)
                    );
                }
            );
        };

        self::assertSame(['a' => 'a1', 'b' => 'b1'], $each(new CacheService($backend), ['a', 'b']));
        $next = new CacheService($backend);
        $next->bump(CacheService::profile('b'));
        self::assertSame(['c' => 'c2', 'b' => 'b2', 'a' => 'a1'], $each($next, ['c', 'b', 'a']), 'In the asked order.');
        self::assertSame([['a', 'b'], ['c', 'b']], $calls, 'Only the misses, in one call.');

        $request = new CacheService(new InMemoryPersistentCache($this->clock, false));
        $calls = [];
        $each($request, ['a']);
        $each($request, ['a']);
        self::assertSame([['a']], $calls, 'Without a persistent cache: memoised for the request only.');
    }

    /**
     * A value that depends on a post and a profile.
     *
     * @phpstan-impure
     */
    private function mixed(CacheService $cache): string
    {
        $tags = [CacheService::post('p1'), CacheService::profile('u1')];

        return $cache->remember('mixed', $tags, 60, fn (): string => 'v' . ++$this->computed);
    }

    /**
     * @phpstan-impure
     */
    private function page(CacheService $cache, string $postId, string $cursor = ''): string
    {
        return $cache->remember(
            'thread:' . $postId . ':' . $cursor,
            [CacheService::post($postId)],
            60,
            fn (): string => 'page ' . ++$this->computed
        );
    }
}
