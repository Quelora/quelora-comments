<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Export;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Export\FileDigests;

/**
 * The SHA-256 of a folder of a package (specs/migration-format.md "Folders"): that of its files' SHA-256, sorted, each
 * followed by a newline; the order the files were listed in does not matter.
 */
final class FileDigestsTest extends TestCase
{
    public function testTheDigestOfTheSortedDigests(): void
    {
        $a = hash('sha256', 'a');
        $b = hash('sha256', 'b');

        $this->assertSame(hash('sha256', min($a, $b) . "\n" . max($a, $b) . "\n"), FileDigests::of([$b, $a]));
        $this->assertSame(FileDigests::of([$a, $b]), FileDigests::of([$b, $a]));
        $this->assertSame(hash('sha256', ''), FileDigests::of([]));
    }

    public function testFileNames(): void
    {
        $this->assertSame(1, preg_match(FileDigests::NAME, '0123456789abcdef0123456789abcdef.png'));
        foreach (['', '.hidden', '../up.png', 'a/b.png', 'a b.png'] as $name) {
            $this->assertSame(0, preg_match(FileDigests::NAME, $name), $name);
        }
    }
}
