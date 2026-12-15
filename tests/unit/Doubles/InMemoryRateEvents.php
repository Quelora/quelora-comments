<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\RateLimit\RateEvents;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;

/**
 * Rate events kept in an array keyed by bucket and window start, with the number of statements each call would run.
 */
final class InMemoryRateEvents implements RateEvents
{
    /** @var array<string, int> Count by "bucket@start". */
    public array $counts = [];

    /** Statements run: one per counts() and one per add(). */
    public int $statements = 0;

    /**
     * {@inheritDoc}
     */
    public function counts(array $windows): array
    {
        ++$this->statements;

        return array_map(fn (RateWindow $window): int => $this->counts[self::key($window)] ?? 0, $windows);
    }

    /**
     * {@inheritDoc}
     */
    public function add(array $windows): void
    {
        ++$this->statements;
        foreach ($windows as $window) {
            $key = self::key($window);
            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        }
    }

    private static function key(RateWindow $window): string
    {
        return $window->bucket . '@' . $window->start;
    }
}
