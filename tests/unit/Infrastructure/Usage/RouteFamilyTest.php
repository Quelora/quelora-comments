<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Usage;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Usage\RouteFamily;
use Quelora\Comments\Infrastructure\Usage\UsageDelta;
use Quelora\Comments\Infrastructure\Usage\UsageMetric;

/**
 * Routes are counted by family, never by path, and a metric name can only be one of the known ones, so the usage
 * table holds no entity, comment id, member id or address (stage 10, specs/usage-capacity.md §3.1).
 */
final class RouteFamilyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function routes(): iterable
    {
        $entity = str_repeat('a', 24);
        $comment = str_repeat('b', 24);
        yield 'config' => ['/quelora/v1/config', RouteFamily::CONFIG];
        yield 'health' => ['/quelora/v1/health', RouteFamily::CONFIG];
        yield 'thread' => ["/quelora/v1/posts/{$entity}/thread", RouteFamily::THREADS];
        yield 'replies' => ["/quelora/v1/posts/{$entity}/replies/{$comment}", RouteFamily::THREADS];
        yield 'stats' => ['/quelora/v1/posts/stats', RouteFamily::STATS];
        yield 'comment' => ["/quelora/v1/comments/{$entity}/comment", RouteFamily::COMMENTS];
        yield 'edit' => ["/quelora/v1/comments/{$entity}/comment/{$comment}/edit", RouteFamily::COMMENTS];
        yield 'like' => ["/quelora/v1/comments/{$entity}/comment/{$comment}/like", RouteFamily::REACTIONS];
        yield 'post like' => ["/quelora/v1/posts/{$entity}/like", RouteFamily::REACTIONS];
        yield 'likers' => ["/quelora/v1/comments/likes/{$entity}", RouteFamily::REACTIONS];
        yield 'bookmark' => ["/quelora/v1/profile/{$entity}/bookmark", RouteFamily::REACTIONS];
        yield 'notifications' => ['/quelora/v1/profile/following/activities', RouteFamily::NOTIFICATIONS];
        yield 'profile' => ['/quelora/v1/profile/get', RouteFamily::PROFILES];
        yield 'follow' => ['/quelora/v1/profile/12/follow', RouteFamily::PROFILES];
        yield 'giphy' => ['/quelora/v1/giphy/search', RouteFamily::SERVICES];
        yield 'translate' => ["/quelora/v1/comments/{$entity}/comment/{$comment}/translate", RouteFamily::SERVICES];
        yield 'gamification' => ['/quelora/v1/gamification/me', RouteFamily::GAMIFICATION];
        yield 'admin' => ['/quelora/v1/admin/jobs', RouteFamily::ADMIN];
        yield 'unknown' => ['/quelora/v1/something', RouteFamily::OTHER];
        yield 'any case' => ['/QUELORA/V1/Config', RouteFamily::CONFIG];
        yield 'any case, a thread' => ["/Quelora/v1/POSTS/{$entity}/Thread", RouteFamily::THREADS];
        yield 'any case, admin' => ['/quelora/v1/ADMIN/usage', RouteFamily::ADMIN];
        yield 'another namespace' => ['/wp/v2/posts', null];
        yield 'a lookalike namespace' => ['/quelora/v10/config', null];
    }

    /**
     * @dataProvider routes
     */
    public function testEachRouteHasOneFamily(string $route, ?string $family): void
    {
        self::assertSame($family, RouteFamily::of($route));
    }

    public function testOnlyReadingMethodsRead(): void
    {
        self::assertFalse(RouteFamily::writes('GET'));
        self::assertFalse(RouteFamily::writes('head'));
        self::assertTrue(RouteFamily::writes('POST'));
        self::assertTrue(RouteFamily::writes('PATCH'));
        self::assertTrue(RouteFamily::writes('DELETE'));
    }

    public function testMetricNamesAreClosed(): void
    {
        self::assertSame('rest.threads.read', UsageMetric::rest(RouteFamily::THREADS, false));
        self::assertSame('rest.comments.write', UsageMetric::rest(RouteFamily::COMMENTS, true));
        self::assertSame('spend.giphy', UsageMetric::spend('giphy'));
        foreach (['rest.threads.read', 'spend.push', 'cron.overdue', 'jobs.backlog', 'jobs.lateness'] as $metric) {
            self::assertTrue(UsageMetric::valid($metric), $metric);
        }
        foreach (
            [
                'rest.threads',
                'rest.unknown.read',
                'rest.threads.delete',
                'spend.paypal',
                'jobs.other',
                'rest.203.0.113.7',
                'spend.' . str_repeat('a', 40),
                'REST.threads.read',
            ] as $metric
        ) {
            self::assertFalse(UsageMetric::valid($metric), $metric);
        }
    }

    public function testADeltaRefusesUnknownMetricsAndNegativeValues(): void
    {
        $delta = (new UsageDelta('rest.threads.read', 10, 1, 900, 3, 0, 2048))
            ->plus(new UsageDelta('rest.threads.read', 10, 1, 100, 5, 0, 1024));
        self::assertSame([20, 2, 1000, 8, 0, 2048], [
            $delta->events,
            $delta->samples,
            $delta->timeUs,
            $delta->queries,
            $delta->units,
            $delta->peak,
        ]);

        $this->expectException(InvalidArgumentException::class);
        new UsageDelta('203.0.113.7');
    }

    public function testADeltaRefusesNegativeValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UsageDelta('spend.email', -1);
    }
}
