<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Export;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ZipWriter;
use ZipArchive;

/**
 * The package's ZIP, appended one entry per export job: readable by a standard reader, with each entry's CRC and
 * UTF-8 name, and the same bytes when an entry is written again after a failure.
 */
final class ZipWriterTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quelora-zip-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $line = '{"_id":{"$oid":"aaaaaaaaaaaaaaaaaaaaaaa1"}}' . "\n";
        file_put_contents($this->dir . '/posts.jsonl', str_repeat($line, 500));
        file_put_contents($this->dir . '/empty.jsonl', '');
        file_put_contents($this->dir . '/manifest.json', '{"site":"Ñandú"}');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testEntriesAppendedOneByOneMakeAValidArchive(): void
    {
        $archive = $this->dir . '/package.zip';
        $zip = new ZipWriter();
        $entries = [];
        $offset = 0;
        foreach (['posts.jsonl', 'empty.jsonl', 'manifest.json'] as $name) {
            $entry = $zip->add($archive, $offset, $this->dir . '/' . $name, $name, 1796464800);
            $entries[] = $entry;
            $offset = $entry['end'];
        }
        $length = $zip->finish($archive, $offset, $entries, 1796464800);

        $this->assertSame($length, filesize($archive));
        $this->assertLessThan(filesize($this->dir . '/posts.jsonl'), $entries[0]['compressed'], 'Deflated.');
        $this->assertSame(3, $this->readable($archive));
    }

    public function testAnEntryWrittenAgainAtItsOffsetReplacesThePartialOne(): void
    {
        $archive = $this->dir . '/package.zip';
        $zip = new ZipWriter();
        $first = $zip->add($archive, 0, $this->dir . '/posts.jsonl', 'posts.jsonl', 1796464800);
        // A failed attempt left the second entry half written; the retry starts again at the same offset.
        $zip->add($archive, $first['end'], $this->dir . '/manifest.json', 'manifest.json', 1796464800);
        file_put_contents($archive, 'garbage', FILE_APPEND);
        $second = $zip->add($archive, $first['end'], $this->dir . '/manifest.json', 'manifest.json', 1796464800);
        $zip->finish($archive, $second['end'], [$first, $second], 1796464800);

        $this->assertSame(2, $this->readable($archive));
    }

    public function testAMissingFileFails(): void
    {
        $this->expectException(ExportFailure::class);
        (new ZipWriter())->add($this->dir . '/package.zip', 0, $this->dir . '/missing.jsonl', 'missing.jsonl', 0);
    }

    /**
     * Opens the archive with PHP's reader, checks every entry against its source file; returns the entry count.
     */
    private function readable(string $archive): int
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($archive, ZipArchive::CHECKCONS));
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $this->assertSame(file_get_contents($this->dir . '/' . $name), $zip->getFromIndex($i), $name);
            $stat = $zip->statIndex($i);
            $this->assertIsArray($stat);
            $this->assertSame((int) hexdec((string) hash_file('crc32b', $this->dir . '/' . $name)), $stat['crc']);
        }
        $count = $zip->numFiles;
        $zip->close();

        return $count;
    }
}
