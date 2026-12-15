<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Cloud\Migration\MigrationExport;

/**
 * The export as the migration sees it: idle until started, then running until the test finishes or fails it.
 */
final class FakeMigrationExport implements MigrationExport
{
    public string $status = 'idle';

    public ?string $id = null;

    public ?string $sha256 = null;

    public int $starts = 0;

    public bool $refuse = false;

    public function describe(): array
    {
        if ('idle' === $this->status) {
            return ['status' => 'idle', 'available' => true];
        }

        return [
            'status' => $this->status,
            'id' => $this->id,
            'progress' => ['done' => 1, 'total' => 2],
            'package' => 'done' === $this->status
                ? [
                    'file' => 'quelora-export-site.example.test-20270115-080000.zip',
                    'size' => 1234,
                    'sha256' => $this->sha256,
                    'createdAt' => '2027-01-15T08:00:00.000Z',
                    'expiresAt' => '2027-01-22T08:00:00.000Z',
                ]
                : null,
        ];
    }

    public function start(): string
    {
        if ($this->refuse) {
            throw ExportRefused::because(ExportRefused::RUNNING);
        }
        ++$this->starts;
        $this->status = 'running';
        $this->id = sprintf('%024x', $this->starts);

        return $this->id;
    }

    public function path(): ?string
    {
        return 'done' === $this->status ? '/tmp/package.zip' : null;
    }

    public function finish(string $sha256): void
    {
        $this->status = 'done';
        $this->sha256 = $sha256;
    }

    public function fail(): void
    {
        $this->status = 'failed';
    }

    public function idle(): void
    {
        $this->status = 'idle';
        $this->id = null;
    }
}
