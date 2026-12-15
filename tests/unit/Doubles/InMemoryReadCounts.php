<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\RateLimit\ReadCounts;

/**
 * Read counts kept in an array keyed by bucket and minute, with the statements each call would run, the writes apart.
 */
final class InMemoryReadCounts implements ReadCounts
{
    /** @var array<string, int> Count by "bucket@minute". */
    public array $rows = [];

    /** Statements run: one per call. */
    public int $statements = 0;

    /**
     * Writes run, as [bucket, minute]: one per add() and record().
     *
     * @var list<array{string, int}>
     */
    public array $writes = [];

    /**
     * {@inheritDoc}
     */
    public function counts(string $bucket, int $minute, int $hour): array
    {
        ++$this->statements;
        $total = 0;
        foreach ($this->rows as $key => $count) {
            [$rowBucket, $start] = explode('@', $key);
            if ($rowBucket === $bucket && (int) $start >= min($minute, $hour)) {
                $total += $count;
            }
        }

        return [$this->rows[$bucket . '@' . $minute] ?? 0, $total];
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $bucket, int $minute, int $count = 1): void
    {
        ++$this->statements;
        $this->writes[] = [$bucket, $minute];
        $key = $bucket . '@' . $minute;
        $this->rows[$key] = ($this->rows[$key] ?? 0) + max(1, $count);
    }

    /**
     * {@inheritDoc}
     */
    public function record(string $bucket, int $minute, int $count): void
    {
        ++$this->statements;
        $this->writes[] = [$bucket, $minute];
        $key = $bucket . '@' . $minute;
        $this->rows[$key] = max($this->rows[$key] ?? 0, $count);
    }
}
