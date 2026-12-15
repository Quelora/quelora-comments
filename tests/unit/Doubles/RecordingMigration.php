<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Database\Migration;
use RuntimeException;

/**
 * Migration that records its runs in a shared log and can be told to fail.
 */
final class RecordingMigration implements Migration
{
    /**
     * @param int               $version Version reached by this migration.
     * @param \ArrayObject<int, int> $log Versions run so far, shared between migrations of a test.
     * @param bool              $fails   Whether up() throws.
     */
    public function __construct(
        private int $version,
        private \ArrayObject $log,
        private bool $fails = false
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * {@inheritDoc}
     */
    public function up(): void
    {
        if ($this->fails) {
            throw new RuntimeException('Synthetic failure');
        }
        $this->log[] = $this->version;
    }
}
