<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Schema\CreatePushSubscriptions;
use Quelora\Comments\Infrastructure\Database\Schema\CreateUsageTable;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * WordPress.org's "Common issues" forbid heredoc and nowdoc syntax. The schema statements are plain strings; the two
 * written as nowdocs until the final pre-submission pass are pinned to the hashes of their nowdoc values, so the
 * conversion changed no byte of what dbDelta() compares.
 */
final class SchemaStatementsTest extends TestCase
{
    public function testNoHeredocOrNowdocIsLeftInTheShippedPhp(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && T_START_HEREDOC === $token[0]) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $token[2];
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function testTheConvertedStatementsAreUnchanged(): void
    {
        $this->assertSame(
            '2afd88bc95611f81837c04f3e7a2939ce408d0a93b17e274000ab1910a4d693b',
            hash('sha256', CreateUsageTable::STATEMENT)
        );
        $this->assertSame(
            '6d268d65618de9bafeb150d88c7a9b70369ef1b3ca788ce6da786e48c5bf190c',
            hash('sha256', CreatePushSubscriptions::STATEMENT)
        );
    }
}
