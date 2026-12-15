<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Closure;
use InvalidArgumentException;

/**
 * The job types the plugin knows: a handler and the number of attempts for each, and the conditions that pause some
 * types (the runner leaves a paused type's jobs waiting, attempts untouched, until the condition clears).
 */
final class JobRegistry
{
    /**
     * Attempts when the type does not say: the column default of `quelora_jobs.max_attempts`.
     */
    public const DEFAULT_MAX_ATTEMPTS = 5;

    /** @var array<string, JobHandler> */
    private array $handlers = [];

    /** @var array<string, int> */
    private array $maxAttempts = [];

    /** @var list<array{0: Closure(): bool, 1: list<string>}> */
    private array $pauses = [];

    /**
     * Pauses job types while a condition holds (asked before each job the runner claims, so keep it cheap).
     *
     * @param Closure(): bool $paused Whether the types are paused now.
     * @param list<string>    $types  The job types.
     */
    public function pauseWhile(Closure $paused, array $types): void
    {
        $this->pauses[] = [$paused, $types];
    }

    /**
     * The types paused now.
     *
     * @return list<string>
     */
    public function pausedTypes(): array
    {
        $paused = [];
        foreach ($this->pauses as [$condition, $types]) {
            if ($condition()) {
                array_push($paused, ...$types);
            }
        }

        return array_values(array_unique($paused));
    }

    /**
     * Registers a type.
     *
     * @param string $type        Up to 64 ASCII characters (the `type` column).
     * @throws InvalidArgumentException When the type is malformed or already registered, or attempts are below 1.
     */
    public function register(string $type, JobHandler $handler, int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS): void
    {
        if (1 !== preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $type)) {
            throw new InvalidArgumentException('A job type is 1 to 64 lowercase letters, digits, ".", "_" or "-".');
        }
        if (isset($this->handlers[$type])) {
            throw new InvalidArgumentException('A job type is registered once.');
        }
        if ($maxAttempts < 1 || $maxAttempts > 65535) {
            throw new InvalidArgumentException('Attempts range from 1 to 65535 (the column).');
        }
        $this->handlers[$type] = $handler;
        $this->maxAttempts[$type] = $maxAttempts;
    }

    /**
     * The handler of a type, or null when it is not registered (a job left by an older version).
     */
    public function handler(string $type): ?JobHandler
    {
        return $this->handlers[$type] ?? null;
    }

    /**
     * Attempts allowed for a registered type.
     *
     * @throws UnknownJobType When the type is not registered.
     */
    public function maxAttempts(string $type): int
    {
        if (!isset($this->maxAttempts[$type])) {
            $error = UnknownJobType::named($type);
            throw $error;
        }

        return $this->maxAttempts[$type];
    }
}
