<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Migration\MigrationUpload;

/**
 * The upload's jobs as the migration sees them: the migrations queued, and whether a job waits or runs.
 */
final class FakeMigrationUpload implements MigrationUpload
{
    /** @var list<string> The migrations whose upload was queued. */
    public array $queued = [];

    public bool $running = false;

    public ?string $lastError = null;

    public function queue(string $migrationId): void
    {
        $this->queued[] = $migrationId;
        $this->running = true;
    }

    public function running(): bool
    {
        return $this->running;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
