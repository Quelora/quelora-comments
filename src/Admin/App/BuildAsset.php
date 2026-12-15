<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\App;

/**
 * The plugin's `build/` folder, made by `npm run build` from `admin-app/`: its entries (`admin-app`,
 * `editor-panel`, `editor-metabox`), each with an `<entry>.asset.php` that lists the WordPress scripts the entry uses
 * instead of bundling them (React, the JSX runtime, `wp-element`, …) and a hash of the build for cache busting.
 * Lazily loaded chunks are fetched from the same folder by the entries themselves.
 */
final class BuildAsset
{
    /**
     * @param string $pluginDir Absolute path of the plugin folder, with a trailing slash.
     * @param string $pluginUrl URL of the plugin folder, with a trailing slash.
     */
    public function __construct(private string $pluginDir, private string $pluginUrl)
    {
    }

    /**
     * Whether the entry is built (a development checkout may not be).
     */
    public function exists(string $entry): bool
    {
        return is_readable($this->assetFile($entry));
    }

    /**
     * The entry's dependencies and version, or null when it is not built.
     *
     * @return array{dependencies: list<string>, version: string}|null
     */
    public function asset(string $entry): ?array
    {
        if (!$this->exists($entry)) {
            return null;
        }
        $asset = include $this->assetFile($entry);
        $dependencies = is_array($asset) && is_array($asset['dependencies'] ?? null) ? $asset['dependencies'] : [];
        $version = is_array($asset) && is_string($asset['version'] ?? null) ? $asset['version'] : '';

        return [
            'dependencies' => array_values(array_filter($dependencies, 'is_string')),
            'version' => $version,
        ];
    }

    /**
     * URL of a file of the build.
     */
    public function url(string $file): string
    {
        return $this->pluginUrl . 'build/' . $file;
    }

    /**
     * The plugin's translations folder.
     */
    public function languagesDir(): string
    {
        return $this->pluginDir . 'languages';
    }

    private function assetFile(string $entry): string
    {
        return $this->pluginDir . 'build/' . $entry . '.asset.php';
    }
}
