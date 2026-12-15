<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Closure;
use Quelora\Comments\Frontend\WidgetAssets;

/**
 * What the widget needs from the extension while it is on, in local mode (specs/gamification.md §8.2):
 *
 * - its UI module in `/config` → `plugins.ui`, `{"name": "Gamification", "path": "<URL of the chunk>"}`. The chunk is
 *   `widget/extensions/gamification.js` of the vendored community build (task 7.8). It is listed only while that file
 *   exists, so a build without it makes the widget request nothing (the widget's loader would also skip a module
 *   that fails to load, as it does for absent enterprise modules, but only after a 404);
 * - `assetBaseUrl` in the page's configuration: the extension's upload folder (`<uploads URL>/quelora-comments`), so
 *   the stored frame paths (`/gamification/<file>`) resolve.
 *
 * Both are the same for every visitor (no user data), as the filters they go through require.
 */
final class GamificationWidget
{
    /** The chunk, relative to the plugin's folder. */
    public const CHUNK = WidgetAssets::GAMIFICATION_CHUNK;

    /** The module's name in `plugins.ui`. */
    public const NAME = WidgetAssets::GAMIFICATION_MODULE;

    /** The plugin's folder in the uploads, which holds `gamification/` (§7.5). */
    public const FOLDER = '/quelora-comments';

    private string $chunkFile;

    /** @var Closure(): string */
    private Closure $chunkUrl;

    /** @var Closure(): string */
    private Closure $assetBaseUrl;

    /** @var Closure(): string */
    private Closure $assetDir;

    /**
     * @param string            $chunkFile    The chunk's absolute path.
     * @param Closure(): string $chunkUrl     The chunk's URL, versioned like the build's other files.
     * @param Closure(): string $assetBaseUrl The URL of the plugin's upload folder, without a trailing slash.
     * @param Closure(): string $assetDir     The path of the same folder, without a trailing slash.
     */
    public function __construct(string $chunkFile, Closure $chunkUrl, Closure $assetBaseUrl, Closure $assetDir)
    {
        $this->chunkFile = $chunkFile;
        $this->chunkUrl = $chunkUrl;
        $this->assetBaseUrl = $assetBaseUrl;
        $this->assetDir = $assetDir;
    }

    /**
     * The widget of a plugin installed at this file, with WordPress's URLs and upload folder.
     *
     * @param string            $pluginFile The plugin's main file.
     * @param Closure(): string $version    The version the build's other files carry (`?ver=`).
     */
    public static function ofPlugin(string $pluginFile, Closure $version): self
    {
        return new self(
            dirname($pluginFile) . '/' . self::CHUNK,
            static fn (): string => plugins_url(self::CHUNK, $pluginFile) . '?ver=' . rawurlencode($version()),
            static fn (): string => untrailingslashit((string) wp_upload_dir(null, false)['baseurl']) . self::FOLDER,
            static fn (): string => untrailingslashit((string) wp_upload_dir(null, false)['basedir']) . self::FOLDER
        );
    }

    /**
     * Whether a stored frame path (`/gamification/<file>`, §6.12) names a file of the upload folder.
     */
    public function hasAsset(string $path): bool
    {
        return !str_contains($path, '..') && is_file(($this->assetDir)() . $path);
    }

    /**
     * The `/config` body with the chunk in `plugins.ui` when the build has it; unchanged otherwise.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function config(array $body): array
    {
        if (!is_file($this->chunkFile)) {
            return $body;
        }
        $plugins = is_array($body['plugins'] ?? null) ? $body['plugins'] : [];
        $ui = is_array($plugins['ui'] ?? null) ? $plugins['ui'] : [];
        $ui[] = ['name' => self::NAME, 'path' => ($this->chunkUrl)()];
        $plugins['ui'] = $ui;
        $body['plugins'] = $plugins;

        return $body;
    }

    /**
     * The page's configuration with the upload folder as `assetBaseUrl`.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function page(array $config): array
    {
        $config['assetBaseUrl'] = ($this->assetBaseUrl)();

        return $config;
    }
}
