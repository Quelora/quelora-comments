<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Admin\Notices;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Admin\Notices\WhatsNew;

/**
 * "What's new" reads the `== Changelog ==` section of the bundled readme (decision D102).
 */
final class WhatsNewTest extends TestCase
{
    private const README = <<<'TXT'
        === Quelora Comments ===
        Stable tag: 1.2.0

        == Description ==

        = 9.9.9 =
        * Not a release: outside the changelog.

        == Changelog ==

        = 1.2.0 =
        * Quelora Cloud tab, with the guided move.
        * A long item that the readme wraps
          on the next line.

        = 1.1.0 =
        - Fixed the export.

        = 1.0.1 =

        = 1.0.0 =
        * First release.

        == Upgrade Notice ==

        = 1.2.0 =
        Not part of the changelog.
        TXT;

    public function testTheReleasesComeFromTheChangelogNewestFirst(): void
    {
        $this->assertSame(
            [
                [
                    'version' => '1.2.0',
                    'items' => [
                        'Quelora Cloud tab, with the guided move.',
                        'A long item that the readme wraps on the next line.',
                    ],
                ],
                ['version' => '1.1.0', 'items' => ['Fixed the export.']],
                ['version' => '1.0.0', 'items' => ['First release.']],
            ],
            WhatsNew::parse(self::README, 5),
            'Releases without items are left out.'
        );
    }

    public function testTheNumberOfReleasesIsLimited(): void
    {
        $this->assertSame(['1.2.0'], array_column(WhatsNew::parse(self::README, 1), 'version'));
        $this->assertSame([], WhatsNew::parse(self::README, 0));
        $this->assertSame([], WhatsNew::parse("=== Plugin ===\n\n== Description ==\nText.\n"), 'No changelog.');
    }

    public function testAMissingReadmeHasNoReleases(): void
    {
        $this->assertSame([], (new WhatsNew(sys_get_temp_dir() . '/no-such-readme.txt'))->releases());
    }
}
