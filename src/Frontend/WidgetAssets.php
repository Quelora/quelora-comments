<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

/**
 * URLs of the vendored widget build in `widget/` (specs/widget-integration.md §3.2). Every asset is served by the
 * site itself (decision D44); nothing names the plugin folder, which may be renamed.
 *
 * The version string is the plugin version followed by the vendored widget build, the first seven characters of the
 * commit `widget/BUILD-INFO.txt` records: `1.0.0-a444f74`. It is added as `?ver=` to the files the page loads (the
 * widget's script and stylesheet, which the loader adds, and the vendored Emoji Mart) and passed to the widget as
 * `buildVersion`, which versions its locale requests and their cache keys in localStorage (widget change W6). The
 * build is part of it because a new widget build may be vendored without a plugin version bump: with the plugin
 * version alone, browsers would keep the previous build's files and translations, and a key the new build added
 * would show raw. Without a readable `BUILD-INFO.txt` the version is the plugin version alone.
 *
 * The widget strips the query from its own URL, so the worker URL carries the version explicitly (§3.2 item 5): a
 * cached old worker entry would import chunks whose hashed names no longer exist after an update.
 */
final class WidgetAssets
{
    /**
     * The vendored build's record (repository, commit, command, time), relative to the plugin folder.
     */
    public const BUILD_INFO = 'widget/BUILD-INFO.txt';

    /**
     * Characters of the build commit in the version string.
     */
    private const COMMIT_LENGTH = 7;

    /** The live mode chunk, relative to the plugin folder. */
    public const LIVE_CHUNK = 'widget/extensions/live.js';

    /** The name the widget logs the live chunk under in `plugins.ui`. */
    public const LIVE_MODULE = 'Live';

    /** The gamification chunk of the vendored build (task 7.8), relative to the plugin's folder. */
    public const GAMIFICATION_CHUNK = 'widget/extensions/gamification.js';

    /** Its name in `plugins.ui`. */
    public const GAMIFICATION_MODULE = 'Gamification';

    /** The post survey chunk of the build (cloud mode only), relative to the plugin's folder. */
    public const SURVEY_CHUNK = 'widget/extensions/survey.js';

    /** Its name in `plugins.ui`: the widget registers it as `Modules.SurveyModule`. */
    public const SURVEY_MODULE = 'Survey';

    /** The chunk of a site's sponsored comments (cloud mode only), relative to the plugin's folder. */
    public const SPOTLIGHT_CHUNK = 'widget/extensions/spotlight.js';

    /** Its name in `plugins.ui`. */
    public const SPOTLIGHT_MODULE = 'Spotlight';

    /** The page side of the real-time notification stream (cloud mode only), relative to the plugin's folder. */
    public const SSE_CHUNK = 'widget/extensions/sse.js';

    /** Its name in `plugins.ui`. */
    public const SSE_MODULE = 'SSEService';

    /** The worker side of the stream, relative to the plugin's folder. */
    public const SSE_WORKER_CHUNK = 'widget/worker/modules/sse/sseWorker.js';

    /** The worker side as an entry of `plugins.worker`: the worker imports it relative to its own folder. */
    private const SSE_WORKER = ['name' => 'SSEWorker', 'path' => './modules/sse/sseWorker.js'];

    /**
     * The version string, once version() has read `BUILD-INFO.txt`.
     */
    private ?string $assetVersion = null;

    /**
     * @param string $pluginFile Absolute path of quelora-comments.php.
     * @param string $version    The plugin version.
     */
    public function __construct(private string $pluginFile, private string $version)
    {
    }

    /**
     * The build folder's URL, with a trailing slash (the widget's `assetPath`, W1).
     */
    public function baseUrl(): string
    {
        return trailingslashit(plugins_url('widget', $this->pluginFile));
    }

    /**
     * The version added to asset URLs and passed as `buildVersion`: the plugin version and the vendored build, or the
     * plugin version alone when `BUILD-INFO.txt` is missing or names no commit. It is read on the first call only;
     * Plugin builds one instance per request, and only for a page that prints the widget.
     */
    public function version(): string
    {
        if (null === $this->assetVersion) {
            $build = self::buildCommit(dirname($this->pluginFile) . '/' . self::BUILD_INFO);
            $this->assetVersion = match (true) {
                null === $build => $this->version,
                '' === $this->version => $build,
                default => $this->version . '-' . $build,
            };
        }

        return $this->assetVersion;
    }

    /**
     * The live mode chunk of the build (`extensions/live.js`, D159), versioned, as an entry of `plugins.ui`; null
     * when the build lacks it. The page lists it in cloud mode only, where the cloud runs the live WebSocket.
     *
     * @return array{name: string, path: string}|null
     */
    public function liveModule(): ?array
    {
        return $this->extensionModule(self::LIVE_CHUNK, self::LIVE_MODULE);
    }

    /**
     * The gamification chunk of the build (`extensions/gamification.js`), versioned, as an entry of `plugins.ui`;
     * null when the build lacks it. In cloud mode the page lists it when the cloud reports the gamification module
     * (specs/gamification.md §10.1); in local mode the extension lists it in `/config` (GamificationWidget).
     *
     * @return array{name: string, path: string}|null
     */
    public function gamificationModule(): ?array
    {
        return $this->extensionModule(self::GAMIFICATION_CHUNK, self::GAMIFICATION_MODULE);
    }

    /**
     * The post survey chunk of the build (`extensions/survey.js`), versioned, as an entry of `plugins.ui`; null when
     * the build lacks it. The page lists it in cloud mode when the cloud reports the surveys module: surveys are a
     * cloud feature, with no local counterpart.
     *
     * @return array{name: string, path: string}|null
     */
    public function surveyModule(): ?array
    {
        return $this->extensionModule(self::SURVEY_CHUNK, self::SURVEY_MODULE);
    }

    /**
     * The chunk of a site's sponsored comments (`extensions/spotlight.js`), versioned, as an entry of `plugins.ui`;
     * null when the build lacks it. The page lists it in cloud mode when the cloud reports the advertising module:
     * the site's sponsored content is a cloud feature, with no local counterpart.
     *
     * @return array{name: string, path: string}|null
     */
    public function spotlightModule(): ?array
    {
        return $this->extensionModule(self::SPOTLIGHT_CHUNK, self::SPOTLIGHT_MODULE);
    }

    /**
     * The real-time notification stream (`extensions/sse.js` and the worker's `modules/sse/sseWorker.js`) as entries
     * of `plugins.ui` and `plugins.worker`; null when the build lacks either. The page lists them in cloud mode when
     * the cloud streams notifications to the tenant: the stream server is a cloud feature, with no local counterpart.
     *
     * @return array{ui: array{name: string, path: string}, worker: array{name: string, path: string}}|null
     */
    public function sseModules(): ?array
    {
        $ui = $this->extensionModule(self::SSE_CHUNK, self::SSE_MODULE);
        if (null === $ui || !is_file(dirname($this->pluginFile) . '/' . self::SSE_WORKER_CHUNK)) {
            return null;
        }

        return ['ui' => $ui, 'worker' => self::SSE_WORKER];
    }

    /**
     * A chunk of the build's `extensions/` folder as an entry of `plugins.ui`, versioned; null when the file is
     * missing.
     *
     * @param string $chunk The chunk's path relative to the plugin's folder (`widget/extensions/<name>.js`).
     * @param string $name  The entry's name.
     * @return array{name: string, path: string}|null
     */
    private function extensionModule(string $chunk, string $name): ?array
    {
        if (!is_file(dirname($this->pluginFile) . '/' . $chunk)) {
            return null;
        }

        return [
            'name' => $name,
            'path' => $this->baseUrl() . substr($chunk, strlen('widget/')) . '?ver=' . rawurlencode($this->version()),
        ];
    }

    /**
     * The module worker's URL, versioned.
     */
    public function workerUrl(): string
    {
        return $this->baseUrl() . 'worker/queloraWorker.js?ver=' . rawurlencode($this->version());
    }

    /**
     * The first characters of the commit a `BUILD-INFO.txt` file records on its `commit:` line, in lower case, or null
     * when the file is missing or unreadable or has no such line with a hexadecimal commit.
     *
     * @param string $file The file's absolute path.
     */
    private static function buildCommit(string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local plugin file.
        $info = file_get_contents($file);
        if (false === $info || 1 !== preg_match('/^commit:[ \t]*([0-9a-f]{7,40})[ \t]*\r?$/mi', $info, $match)) {
            return null;
        }

        return strtolower(substr($match[1], 0, self::COMMIT_LENGTH));
    }
}
