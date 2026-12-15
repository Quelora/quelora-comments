<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\RateLimit;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Infrastructure\Http\RateLimit\EventRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\IpRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateLimiting;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteHistory;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteRateLimiter;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryRateEvents;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers which requests decision D88 counts in the rate events table, and for whom: only without a persistent
 * object cache, only on the routes that count events, never an answer that stored the request's own row; members
 * by their author id, anonymous requests by address.
 */
final class RateLimitingTest extends WP_UnitTestCase
{
    private const START = 1796428800000;

    private const IP = '203.0.113.7';

    private FixedClock $clock;

    private InMemoryRateEvents $events;

    /**
     * Rows the member wrote in every window (the write history double).
     */
    private int $rows = 0;

    public function set_up(): void
    {
        parent::set_up();
        $this->clock = new FixedClock(self::START);
        $this->events = new InMemoryRateEvents();
    }

    public function test_with_a_persistent_cache_nothing_is_counted_in_the_table(): void
    {
        $limits = $this->limiting(true);
        $route = $this->route('GET', true);

        for ($i = 0; $i < 15; ++$i) {
            $limits->beforeAuthentication($route, self::IP);
            $this->assertNull($limits->afterAuthentication($route, null, self::IP));
            $limits->record($route, null, self::IP, new WP_REST_Response(null, 200));
        }

        $this->assertSame(0, $this->events->statements);
        $this->assertSame([], $this->events->counts);
    }

    public function test_an_anonymous_request_is_counted_by_address_until_the_strict_limit(): void
    {
        $limits = $this->limiting(false);
        $route = $this->route('GET', true);
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertNull($limits->afterAuthentication($route, null, self::IP), 'Request ' . $i);
            $limits->record($route, null, self::IP, new WP_REST_Response(null, 200));
        }

        $refused = $limits->afterAuthentication($route, null, self::IP);

        $this->assertNotNull($refused);
        $this->assertSame(429, $refused->get_status());
        $this->assertSame('Too many requests. Please slow down. [Strict]', $refused->get_data());
        $this->assertSame(10, $this->counted(Limiter::STRICT, 'ip:' . self::IP));
        $this->assertNull($limits->afterAuthentication($route, null, '203.0.113.8'), 'Another address.');
    }

    public function test_a_members_events_are_counted_by_author_and_add_to_their_rows(): void
    {
        $limits = $this->limiting(false);
        $route = $this->route('PATCH', true);
        $member = new AuthenticatedUser(7, 'a1b2');
        $this->rows = 4;
        for ($i = 1; $i <= 6; ++$i) {
            $this->assertNull($limits->afterAuthentication($route, $member, self::IP), 'Edit ' . $i);
            $limits->record($route, $member, self::IP, new WP_REST_Response(null, 200));
        }

        $this->assertSame(6, $this->counted(Limiter::STRICT, 'author:a1b2'));
        $this->assertSame(0, $this->counted(Limiter::STRICT, 'ip:' . self::IP), 'Not by address.');
        $this->assertSame(429, $limits->afterAuthentication($route, $member, self::IP)?->get_status());
    }

    public function test_an_answer_that_stored_its_row_is_not_counted(): void
    {
        $limits = $this->limiting(false);
        $route = $this->route('POST', true);
        $member = new AuthenticatedUser(7, 'a1b2');

        $limits->record($route, $member, self::IP, new WP_REST_Response(null, 201));
        $this->assertSame(0, $this->events->statements);

        $limits->record($route, $member, self::IP, new WP_REST_Response(null, 400));
        $this->assertSame(1, $this->counted(Limiter::STRICT, 'author:a1b2'));
    }

    public function test_routes_that_count_no_events_touch_nothing(): void
    {
        $limits = $this->limiting(false);
        $route = $this->route('GET', false);

        $this->assertNull($limits->afterAuthentication($route, null, self::IP));
        $limits->record($route, null, self::IP, new WP_REST_Response(null, 200));
        $limits->record($this->route('PUT', false), new AuthenticatedUser(7, 'a1b2'), self::IP, new WP_REST_Response());

        $this->assertSame(0, $this->events->statements);
    }

    /**
     * The events counted in the current window of a limiter for an actor.
     */
    private function counted(string $limiter, string $actor): int
    {
        $window = RateWindow::current(Limiter::named($limiter), $actor, $this->clock->now);

        return $this->events->counts[$window->bucket . '@' . $window->start] ?? 0;
    }

    private function route(string $method, bool $rateEvents): Route
    {
        return new Route(
            $method,
            '/probe',
            static fn (): WP_REST_Response => new WP_REST_Response(),
            rateEvents: $rateEvents
        );
    }

    private function limiting(bool $persistent): RateLimiting
    {
        $cache = new InMemoryPersistentCache($this->clock, $persistent);
        $history = new class ($this) implements WriteHistory {
            public function __construct(private RateLimitingTest $test)
            {
            }

            public function countSince(string $author, array $since, array $events = []): array
            {
                return $this->test->history($since, $events);
            }
        };

        return new RateLimiting(
            $cache,
            new IpRateLimiter($cache, $this->clock),
            new WriteRateLimiter($history, $this->clock),
            new EventRateLimiter($this->events, $this->clock)
        );
    }

    /**
     * The write history double: the same rows in every window, plus the counted events of each window.
     *
     * @param list<int>        $since
     * @param list<RateWindow> $events
     * @return list<int>
     */
    public function history(array $since, array $events): array
    {
        $counts = [] === $events ? array_fill(0, count($since), 0) : $this->events->counts($events);

        return array_map(fn (int $count): int => $this->rows + $count, $counts);
    }
}
