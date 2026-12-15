<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Cache\Transients;

/**
 * Transients kept in an array, with the TTL each was stored with; nothing expires on its own.
 */
final class InMemoryTransients implements Transients
{
    /** @var array<string, array{value: mixed, ttl: int}> */
    public array $entries = [];

    /**
     * The names given to prime(), call by call.
     *
     * @var list<list<string>>
     */
    public array $primed = [];

    /**
     * {@inheritDoc}
     */
    public function get(string $name): mixed
    {
        return $this->entries[$name]['value'] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function prime(array $names): void
    {
        $this->primed[] = $names;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $name, mixed $value, int $ttl): void
    {
        $this->entries[$name] = ['value' => $value, 'ttl' => $ttl];
    }
}
