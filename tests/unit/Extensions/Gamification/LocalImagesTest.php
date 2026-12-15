<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;

/**
 * The extension's data names only images of its own folder (security review S-26): an imported package, a pack or an
 * administrator's item cannot make browsers load an image from another host.
 */
final class LocalImagesTest extends TestCase
{
    private const LOCAL = '/gamification/0123456789abcdef0123456789abcdef.png';

    public function testAPathIsOneOfTheFolder(): void
    {
        self::assertTrue(AssetFolder::isPath(self::LOCAL));
        self::assertFalse(AssetFolder::isPath('https://tracker.example/pixel.png'));
        self::assertFalse(AssetFolder::isPath('//tracker.example/pixel.png'));
        self::assertFalse(AssetFolder::isPath('/assets/gamification/cid/0123456789abcdef0123456789abcdef.png'));
        self::assertFalse(AssetFolder::isPath('/gamification/../../wp-config.php'));
        self::assertFalse(AssetFolder::isPath(null));
        self::assertFalse(AssetFolder::isPath(''));
    }

    public function testMetadataKeepsOnlyLocalImages(): void
    {
        self::assertSame(
            ['assetUrl' => self::LOCAL, 'shape' => 'SQUARED'],
            AssetFolder::localImagesOnly([
                'assetUrl' => self::LOCAL,
                'thumbnailUrl' => 'https://tracker.example/t.png',
                'shape' => 'SQUARED',
            ])
        );
        self::assertSame(
            ['value' => '#FFAA00', 'nested' => ['label' => 'Gold'], 'list' => [1, 2]],
            AssetFolder::localImagesOnly([
                'value' => '#FFAA00',
                'icon' => 'HTTPS://tracker.example/i.png',
                'banner' => '//tracker.example/b.png',
                'inline' => 'data:image/png;base64,AAAA',
                'unc' => '\\\\tracker.example\\b.png',
                'nested' => ['label' => 'Gold', 'image' => ' http://tracker.example/n.png'],
                'list' => [1, 2],
            ])
        );
    }
}
