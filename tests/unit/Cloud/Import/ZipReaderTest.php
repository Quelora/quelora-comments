<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Import;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\ZipWriter;
use Quelora\Comments\Cloud\Import\InvalidPackage;
use Quelora\Comments\Cloud\Import\ZipReader;

/**
 * The import's ZIP reader: the entries of a package, read whole (the manifest) or extracted in slices with their
 * size and CRC checked, and the archives it refuses.
 */
final class ZipReaderTest extends TestCase
{
    private string $dir = '';

    private string $lines = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/quelora-zip-read-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $line = '{"_id":{"$oid":"aaaaaaaaaaaaaaaaaaaaaaa1"},"text":"Ñandú ' . str_repeat('x', 40) . '"}' . "\n";
        $this->lines = str_repeat($line, 3000);
        file_put_contents($this->dir . '/comments.jsonl', $this->lines);
        file_put_contents($this->dir . '/manifest.json', '{"format":"quelora-migration"}');
        $writer = new ZipWriter();
        $archive = $this->dir . '/package.zip';
        $first = $writer->add($archive, 0, $this->dir . '/manifest.json', 'manifest.json', 1767323045);
        $second = $writer->add($archive, $first['end'], $this->dir . '/comments.jsonl', 'comments.jsonl', 1767323045);
        $writer->finish($archive, $second['end'], [$first, $second], 1767323045);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testEntriesAreReadAndExtracted(): void
    {
        $zip = new ZipReader($this->dir . '/package.zip');

        $this->assertSame(['manifest.json', 'comments.jsonl'], array_keys($zip->entries()));
        $this->assertTrue($zip->has('comments.jsonl'));
        $this->assertFalse($zip->has('posts.jsonl'));
        $this->assertSame('{"format":"quelora-migration"}', $zip->read('manifest.json', 1000));
        $result = $zip->extract('comments.jsonl', $this->dir . '/out.jsonl');
        $this->assertSame(hash('sha256', $this->lines), $result['sha256']);
        $this->assertSame(strlen($this->lines), $result['bytes']);
        $this->assertSame(3000, $result['lines']);
        $this->assertSame($this->lines, file_get_contents($this->dir . '/out.jsonl'));
    }

    public function testAnEntryLargerThanAskedIsRefused(): void
    {
        $this->expectException(InvalidPackage::class);
        (new ZipReader($this->dir . '/package.zip'))->read('comments.jsonl', 100);
    }

    public function testADamagedEntryIsRefused(): void
    {
        $archive = $this->dir . '/package.zip';
        $bytes = (string) file_get_contents($archive);
        // Flip a byte in the middle of the compressed comments.
        $position = intdiv(strlen($bytes), 2);
        $bytes[$position] = chr(ord($bytes[$position]) ^ 0xFF);
        file_put_contents($archive, $bytes);

        try {
            (new ZipReader($archive))->extract('comments.jsonl', $this->dir . '/out.jsonl');
            $this->fail('Refused');
        } catch (InvalidPackage $invalid) {
            $this->assertContains($invalid->reason, ['damaged', 'not_zip']);
        }
    }

    public function testAFileThatIsNotAZipIsRefused(): void
    {
        file_put_contents($this->dir . '/plain.zip', str_repeat('plain text ', 100));

        try {
            (new ZipReader($this->dir . '/plain.zip'))->entries();
            $this->fail('Refused');
        } catch (InvalidPackage $invalid) {
            $this->assertSame('not_zip', $invalid->reason);
        }
    }
}
