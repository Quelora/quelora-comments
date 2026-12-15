<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

/**
 * What the probe routes read and write, kept across the simulated requests of one test.
 */
final class ProbeState
{
    /**
     * How many times a thread body was built instead of read from the cache.
     */
    public int $computed = 0;

    /**
     * Likes per entity.
     *
     * @var array<string, int>
     */
    public array $likes = [];
}
