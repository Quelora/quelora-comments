<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Export;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportCollection;
use Quelora\Comments\Cloud\Export\ExportRun;
use Quelora\Comments\Cloud\Export\Manifest;

/**
 * The export's state between its jobs, the progress and the package's name.
 */
final class ExportRunTest extends TestCase
{
    public function testTheStoredFormReadsBack(): void
    {
        $run = new ExportRun(
            'aaaaaaaaaaaaaaaaaaaaaaa1',
            ExportRun::RUNNING,
            ExportRun::STEP_ARCHIVE,
            1796464800250,
            null,
            str_repeat('ab', 16),
            'quelora-export-x.test-20261205-100000.zip',
            [new ExportCollection('posts', 3, 3, 'bbbbbbbbbbbbbbbbbbbbbbb2', 120, str_repeat('f', 64))],
            1,
            str_repeat('e', 64),
            ['A warning.'],
            null,
            4,
            [['name' => 'posts.jsonl', 'crc' => 1, 'compressed' => 2, 'size' => 3, 'offset' => 0, 'method' => 8,
                'end' => 43]],
            43
        );

        $this->assertEquals($run, ExportRun::fromArray($run->toArray()));
    }

    public function testADamagedOptionIsNoExport(): void
    {
        $this->assertNull(ExportRun::fromArray('x'));
        $this->assertNull(ExportRun::fromArray(['id' => 'a', 'status' => 'lost']));
        $this->assertNull(ExportRun::fromArray([
            'id' => 'a', 'status' => ExportRun::DONE, 'step' => 'done', 'directory' => 'd', 'file' => 'f',
            'startedAt' => 1, 'collections' => [['name' => 'posts']],
        ]));
    }

    public function testTheProgressCountsBatchesFilesAndFixedSteps(): void
    {
        $run = new ExportRun('a', ExportRun::RUNNING, ExportRun::STEP_COLLECTIONS, 0, null, 'd', 'f.zip', [
            new ExportCollection('posts', 2500),
            new ExportCollection('profiles', 0),
        ]);

        // 3 + 1 batches, client.json, manifest, 4 files into the ZIP (2 collections, client, manifest), cleanup.
        $this->assertSame(3 + 1 + 2 + 4 + 1, $run->stepsTotal(1000));
        $this->assertSame(['posts.jsonl', 'profiles.jsonl', 'client.json', 'manifest.json'], $run->files());
    }

    public function testThePackageIsNamedAfterTheHostAndTheUtcTime(): void
    {
        $this->assertSame(
            'quelora-export-blog.example.test-20261205-100000.zip',
            CloudExport::fileName('Blog.Example.TEST', 1796464800250)
        );
        $this->assertSame('quelora-export-site-19700101-000000.zip', CloudExport::fileName('', 0));
        $this->assertSame('2026-12-05T10:00:00.250Z', Manifest::time(1796464800250));
    }
}
