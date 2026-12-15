<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Package\AssetPaths;
use stdClass;

/**
 * Image paths in a migration package (specs/gamification.md §10.2, §10.3): the site's `/gamification/<file>` is the
 * cloud's `/assets/gamification/<cid>/<file>`, and both forms name the package's file on the way back.
 */
final class AssetPathsTest extends TestCase
{
    private const FILE = '0123456789abcdef0123456789abcdef.png';

    public function testTheCloudsForm(): void
    {
        $this->assertSame(
            '/assets/gamification/QU-ABCDEFGH-12345/' . self::FILE,
            AssetPaths::toCloud('/gamification/' . self::FILE, 'QU-ABCDEFGH-12345')
        );
        $this->assertNull(AssetPaths::toCloud(null, 'local'));
        foreach (['https://example.test/frame.png', '/gamification/frame.png', '#119988'] as $value) {
            $this->assertSame($value, AssetPaths::toCloud($value, 'local'), 'Kept as it is.');
        }
    }

    public function testTheFileAPathNames(): void
    {
        $this->assertSame(self::FILE, AssetPaths::fileOf('/assets/gamification/QU-ABCDEFGH-12345/' . self::FILE));
        $this->assertSame(self::FILE, AssetPaths::fileOf('/gamification/' . self::FILE));
        $this->assertSame('frame-1.webp', AssetPaths::fileOf('/assets/gamification/local/frame-1.webp'));
        foreach ([null, 'https://example.test/x.png', '/assets/gamification/a/../b.png', '/gamification/'] as $path) {
            $this->assertNull(AssetPaths::fileOf($path), (string) $path);
        }
    }

    public function testMetadataIsWalked(): void
    {
        $object = new stdClass();
        $object->assetUrl = 'a';
        $object->nested = ['b', 3, true];

        $walked = AssetPaths::walk($object, static fn (string $value): string => strtoupper($value));

        $this->assertEquals((object) ['assetUrl' => 'A', 'nested' => ['B', 3, true]], $walked);
        $this->assertSame('a', $object->assetUrl, 'The value given is not changed.');
    }
}
