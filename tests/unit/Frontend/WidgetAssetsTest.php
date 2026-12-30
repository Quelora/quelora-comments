<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Frontend\WidgetAssets;

/**
 * The asset version: the plugin version and the vendored widget build recorded in `widget/BUILD-INFO.txt`, so a new
 * build changes the `?ver=` of the widget's files and the `buildVersion` of its cached translations even when the
 * plugin version stays the same. Without a readable record it is the plugin version alone.
 */
final class WidgetAssetsTest extends TestCase
{
    private const COMMIT = 'ff947f27fc89d9024e5f7e4a4b06a1ef5b81b514';

    /**
     * A plugin folder of the test's own, with `widget/`.
     */
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/quelora-assets-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/widget', 0777, true);
    }

    protected function tearDown(): void
    {
        $info = $this->folder . '/' . WidgetAssets::BUILD_INFO;
        if (is_dir($info)) {
            rmdir($info);
        } elseif (is_file($info)) {
            unlink($info);
        }
        rmdir($this->folder . '/widget');
        rmdir($this->folder);
    }

    public function testTheVersionIsThePluginVersionAndTheBuildCommit(): void
    {
        $this->writeBuildInfo(self::buildInfo(self::COMMIT));

        self::assertSame('1.0.0-ff947f2', $this->assets('1.0.0')->version());
    }

    public function testWithoutBuildInfoTheVersionIsThePluginVersion(): void
    {
        self::assertSame('1.0.0', $this->assets('1.0.0')->version());
    }

    public function testBuildInfoWithoutACommitLeavesThePluginVersion(): void
    {
        $this->writeBuildInfo(
            "repository: https://github.com/Quelora/quelora-comments-widget\ntag: v1.0.0\nbuilt: 2026-12-08\n"
        );

        self::assertSame('1.0.0', $this->assets('1.0.0')->version());
    }

    public function testACommitThatIsNotHexadecimalLeavesThePluginVersion(): void
    {
        $this->writeBuildInfo(self::buildInfo('main'));

        self::assertSame('1.0.0', $this->assets('1.0.0')->version());
    }

    public function testAnUnreadableBuildInfoLeavesThePluginVersion(): void
    {
        mkdir($this->folder . '/' . WidgetAssets::BUILD_INFO);

        self::assertSame('1.0.0', $this->assets('1.0.0')->version());
    }

    public function testWindowsLineEndingsAndUpperCaseAreRead(): void
    {
        $this->writeBuildInfo(str_replace("\n", "\r\n", self::buildInfo(strtoupper(self::COMMIT))));

        self::assertSame('1.0.0-ff947f2', $this->assets('1.0.0')->version());
    }

    public function testWithoutAPluginVersionTheVersionIsTheBuild(): void
    {
        $this->writeBuildInfo(self::buildInfo(self::COMMIT));

        self::assertSame('ff947f2', $this->assets('')->version());
    }

    public function testBuildInfoIsReadOnce(): void
    {
        $this->writeBuildInfo(self::buildInfo(self::COMMIT));
        $assets = $this->assets('1.0.0');
        self::assertSame('1.0.0-ff947f2', $assets->version());

        unlink($this->folder . '/' . WidgetAssets::BUILD_INFO);

        self::assertSame('1.0.0-ff947f2', $assets->version(), 'The first read serves the rest of the request.');
    }

    public function testTheVendoredBuildInfoNamesItsCommit(): void
    {
        $root = dirname(__DIR__, 3);
        $info = (string) file_get_contents($root . '/' . WidgetAssets::BUILD_INFO);
        self::assertSame(1, preg_match('/^commit: ([0-9a-f]{40})$/m', $info, $match));

        $assets = new WidgetAssets($root . '/quelora-comments.php', '1.0.0');

        self::assertSame('1.0.0-' . substr($match[1], 0, 7), $assets->version());
    }

    private function assets(string $version): WidgetAssets
    {
        return new WidgetAssets($this->folder . '/quelora-comments.php', $version);
    }

    private function writeBuildInfo(string $contents): void
    {
        file_put_contents($this->folder . '/' . WidgetAssets::BUILD_INFO, $contents);
    }

    private static function buildInfo(string $commit): string
    {
        return "repository: https://github.com/Quelora/quelora-comments-widget\n"
            . "tag: v1.0.0\n"
            . "commit: {$commit}\n"
            . "build: npm ci && npm run build:community (Node v22.23.5)\n"
            . "built: 2026-12-08T20:07:43Z\n";
    }
}
