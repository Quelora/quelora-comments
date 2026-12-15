<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use LogicException;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * An object cache that outlives requests, like a Redis or Memcached drop-in: one instance is shared by every
 * "request" (every service graph) a test builds. Expiry follows the test clock.
 *
 * Built with `persistent: false` it stands for a site without a drop-in, where the layers above must not use the
 * backend at all: any use then fails the test.
 */
final class InMemoryPersistentCache implements ObjectCache
{
    /**
     * Stored values with their expiry in epoch milliseconds (0: none).
     *
     * @var array<string, array{value: mixed, expires: int}>
     */
    private array $entries = [];

    /**
     * @param Clock $clock      Decides expiry.
     * @param bool  $persistent False to stand for a site without a persistent object cache.
     */
    public function __construct(private Clock $clock, private bool $persistent = true)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key): mixed
    {
        $this->assertUsable();
        $entry = $this->entries[$key] ?? null;
        if (null === $entry) {
            return null;
        }
        if (0 !== $entry['expires'] && $entry['expires'] <= $this->clock->milliseconds()) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry['value'];
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->assertUsable();
        $this->entries[$key] = [
            'value' => $value,
            'expires' => $ttl > 0 ? $this->clock->milliseconds() + $ttl * 1000 : 0,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $key, mixed $value, int $ttl): bool
    {
        if (null !== $this->get($key)) {
            return false;
        }
        $this->set($key, $value, $ttl);

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $ttl): int
    {
        $this->add($key, 0, $ttl);
        $entry = $this->entries[$key];
        $count = (is_int($entry['value']) ? $entry['value'] : 0) + 1;
        $this->entries[$key]['value'] = $count;

        return $count;
    }

    /**
     * Number of live entries whose key starts with the prefix (to check what a request stored).
     */
    public function count(string $prefix = ''): int
    {
        $count = 0;
        foreach (array_keys($this->entries) as $key) {
            if (str_starts_with($key, $prefix) && null !== $this->get($key)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Forgets everything, like a restarted cache server.
     */
    public function flush(): void
    {
        $this->entries = [];
    }

    private function assertUsable(): void
    {
        if (!$this->persistent) {
            throw new LogicException('A non-persistent object cache must not be used across requests.');
        }
    }
}
