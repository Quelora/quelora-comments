<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\RateLimit;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteHistory;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteRateLimiter;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;

/**
 * Covers the write limits without a persistent object cache: counted from the rows the user wrote in each
 * limiter's window.
 */
final class WriteRateLimiterTest extends TestCase
{
    private const NOW = 1796428800000;

    private const AUTHOR = 'a1b2';

    /**
     * Creation times of the user's rows, in epoch milliseconds.
     *
     * @var list<int>
     */
    private array $rows = [];

    /**
     * The instants the limiter asked about.
     *
     * @var list<int>
     */
    private array $asked = [];

    /**
     * Counted events by bucket (decision D88).
     *
     * @var array<string, int>
     */
    private array $events = [];

    /**
     * The event windows the limiter passed on.
     *
     * @var list<RateWindow>
     */
    private array $askedEvents = [];

    public function testAWriteIsRefusedOnceTheWindowHoldsAsManyRowsAsTheLimiterAllows(): void
    {
        $this->rows = array_fill(0, 9, self::NOW - 1000);
        self::assertNull($this->limiter()->exceeded($this->limiters(), self::AUTHOR));

        $this->rows[] = self::NOW - 1999;
        $exceeded = $this->limiter()->exceeded($this->limiters(), self::AUTHOR);

        self::assertNotNull($exceeded);
        self::assertSame(Limiter::STRICT, $exceeded->name);
        self::assertSame([self::NOW - 60000, self::NOW - 2000], $this->asked);
    }

    public function testRowsOlderThanTheWindowDoNotCount(): void
    {
        $this->rows = array_fill(0, 50, self::NOW - 2001);

        self::assertNull($this->limiter()->exceeded($this->limiters(), self::AUTHOR));
    }

    public function testTheGlobalLimiterIsCheckedFirst(): void
    {
        $this->rows = array_fill(0, 600, self::NOW - 100);

        $exceeded = $this->limiter()->exceeded($this->limiters(), self::AUTHOR);

        self::assertNotNull($exceeded);
        self::assertSame(Limiter::GLOBAL, $exceeded->name);
    }

    public function testTheEventsOfARouteThatCountsThemAddToTheRows(): void
    {
        $this->rows = array_fill(0, 4, self::NOW - 1000);
        $windows = [
            RateWindow::current(Limiter::named(Limiter::GLOBAL), 'author:' . self::AUTHOR, self::NOW),
            RateWindow::current(Limiter::named(Limiter::STRICT), 'author:' . self::AUTHOR, self::NOW),
        ];
        $this->events = [$windows[1]->bucket => 5];
        self::assertNull($this->limiter()->exceeded($this->limiters(), self::AUTHOR, $windows));
        self::assertSame($windows, $this->askedEvents);

        $this->events[$windows[1]->bucket] = 6;
        $exceeded = $this->limiter()->exceeded($this->limiters(), self::AUTHOR, $windows);

        self::assertSame(Limiter::STRICT, $exceeded?->name, 'Four rows and six events fill the strict window.');
        self::assertNull($this->limiter()->exceeded($this->limiters(), self::AUTHOR), 'Rows alone stay under.');
    }

    public function testARouteWithoutLimitersReadsNothing(): void
    {
        self::assertNull($this->limiter()->exceeded([], self::AUTHOR));
        self::assertSame([], $this->asked);
    }

    /**
     * @return list<Limiter>
     */
    private function limiters(): array
    {
        return [Limiter::named(Limiter::GLOBAL), Limiter::named(Limiter::STRICT)];
    }

    private function limiter(): WriteRateLimiter
    {
        $history = new class ($this) implements WriteHistory {
            public function __construct(private WriteRateLimiterTest $test)
            {
            }

            public function countSince(string $author, array $since, array $events = []): array
            {
                return $this->test->rowsSince($author, $since, $events);
            }
        };

        return new WriteRateLimiter($history, new FixedClock(self::NOW));
    }

    /**
     * The fake history: counts the rows at or after each instant, plus the events of the window of the same index.
     *
     * @param list<int>        $since
     * @param list<RateWindow> $events
     * @return list<int>
     */
    public function rowsSince(string $author, array $since, array $events): array
    {
        self::assertSame(self::AUTHOR, $author);
        $this->asked = $since;
        $this->askedEvents = $events;

        return array_map(
            fn (int $instant, int $index): int => count(
                array_filter($this->rows, static fn (int $row): bool => $row >= $instant)
            ) + (isset($events[$index]) ? ($this->events[$events[$index]->bucket] ?? 0) : 0),
            $since,
            array_keys($since)
        );
    }
}
