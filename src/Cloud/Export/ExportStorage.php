<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * Where export packages are written (specs/migration-format.md "Export", step 1): never a place the web server
 * serves to anyone.
 *
 * By default `wp-content/uploads/quelora-comments/exports/`, protected three ways: an `index.php` against listings, a
 * deny-all `.htaccess` (Apache, LiteSpeed) and `web.config` (IIS), and one folder per export named with 128 random
 * bits, so a server that ignores those files (nginx) still has nothing to guess from. A site that can keep files
 * outside its web root defines `QUELORA_COMMENTS_EXPORT_DIR` (an absolute path PHP can write to) in `wp-config.php`.
 * The package itself leaves the site only through the administrators' download (ExportDownload).
 */
final class ExportStorage
{
    /** The constant that moves the storage, for example outside the web root. */
    public const CONSTANT = 'QUELORA_COMMENTS_EXPORT_DIR';

    private const DIRECTORY = '/^[0-9a-f]{32}$/D';

    private const FILE = '/^[a-z0-9][a-z0-9._-]{0,190}$/iD';

    private const HTACCESS = "# Quelora Comments: export packages are only served through wp-admin.\n"
        . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

    private const WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
        . "    <security>\n      <requestFiltering>\n        <fileExtensions allowUnlisted=\"false\" />\n"
        . "      </requestFiltering>\n    </security>\n  </system.webServer>\n</configuration>\n";

    private const INDEX = "<?php\n// Silence is golden.\n";

    /**
     * @param string $base           The folder that holds one folder per export.
     * @param bool   $outsideWebRoot Whether the folder was moved out of WordPress's folders by the constant.
     */
    public function __construct(private string $base, private bool $outsideWebRoot = false)
    {
        $this->base = rtrim($base, '/\\');
    }

    /**
     * The site's storage of export packages: the constant's folder when it is defined, otherwise the uploads one.
     */
    public static function forSite(): self
    {
        return self::folder('exports', '');
    }

    /**
     * The site's storage of packages uploaded for an import from Quelora Cloud (stage 5.8), with the same protections
     * (specs/migration-format.md "Import"): `imports` next to `exports`, or `<constant>/imports`.
     */
    public static function forImports(): self
    {
        return self::folder('imports', '/imports');
    }

    /**
     * The site's storage of gamification packs being imported (specs/gamification.md §7.3), with the same
     * protections: `packs` next to `exports`, or `<constant>/packs`. A pack's folder goes once its import ends.
     */
    public static function forPacks(): self
    {
        return self::folder('packs', '/packs');
    }

    /**
     * The folder `quelora-comments/<name>` under uploads, or the constant's folder with `$custom` appended.
     */
    private static function folder(string $name, string $custom): self
    {
        $moved = defined(self::CONSTANT) ? constant(self::CONSTANT) : null;
        if (is_string($moved) && '' !== trim($moved)) {
            $moved = rtrim(wp_normalize_path($moved), '/');
            $root = rtrim(wp_normalize_path(ABSPATH), '/');
            $content = rtrim(wp_normalize_path(WP_CONTENT_DIR), '/');
            $inside = str_starts_with($moved . '/', $root . '/') || str_starts_with($moved . '/', $content . '/');

            return new self($moved . $custom, !$inside);
        }
        $uploads = wp_upload_dir(null, false);

        return new self(wp_normalize_path((string) $uploads['basedir']) . '/quelora-comments/' . $name);
    }

    /**
     * The web server, as WordPress detects it from `SERVER_SOFTWARE` (`$is_apache`, which LiteSpeed sets too,
     * `$is_IIS`, `$is_nginx`): `apache` and `iis` read the deny rules of the folder, `nginx` and `other` do not, and
     * then only the folder's random name protects a package (the Cloud tab recommends the constant, task 5.9). A proxy
     * in front of Apache can hide nginx, so the tab recommends the constant on every server, more firmly on these.
     */
    public static function webServer(): string
    {
        global $is_apache, $is_IIS, $is_iis7, $is_nginx;
        if (!empty($is_apache)) {
            return 'apache';
        }
        if (!empty($is_IIS) || !empty($is_iis7)) {
            return 'iis';
        }

        return empty($is_nginx) ? 'other' : 'nginx';
    }

    /**
     * Whether the folder is outside WordPress's folders (the constant moved it there).
     */
    public function outsideWebRoot(): bool
    {
        return $this->outsideWebRoot;
    }

    /**
     * Creates the folder of a new export, with the protections of the storage; returns its name.
     *
     * @throws ExportFailure When a folder or a protection file cannot be written.
     */
    public function newDirectory(): string
    {
        $this->protect();
        $name = bin2hex(random_bytes(16));
        if (!wp_mkdir_p($this->base . '/' . $name)) {
            throw ExportFailure::because('The package folder cannot be created.');
        }
        $this->put($this->base . '/' . $name . '/index.php', self::INDEX);

        return $name;
    }

    /**
     * Appends to a file of an export, first cutting it back to `$offset` bytes (what the last finished batch left),
     * so a batch retried after a failure part-way does not leave the same documents twice; returns the new length.
     *
     * @throws ExportFailure When the file cannot be written.
     */
    public function append(string $directory, string $file, int $offset, string $data): int
    {
        $path = $this->path($directory, $file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a large file; WP_Filesystem has no append.
        $handle = @fopen($path, 'c');
        if (false === $handle) {
            throw ExportFailure::because('A package file cannot be opened.');
        }
        try {
            $written = ftruncate($handle, max(0, $offset)) && 0 === fseek($handle, max(0, $offset))
                // phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
                && ('' === $data || false !== fwrite($handle, $data)) && fflush($handle);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- see above.
            fclose($handle);
        }
        clearstatcache(true, $path);
        if (!$written || filesize($path) !== $offset + strlen($data)) {
            throw ExportFailure::because('A package file cannot be written.');
        }

        return $offset + strlen($data);
    }

    /**
     * Writes a whole file of an export.
     *
     * @throws ExportFailure When the file cannot be written.
     */
    public function write(string $directory, string $file, string $data): void
    {
        $this->put($this->path($directory, $file), $data);
    }

    /**
     * Reads a whole file of an export; null when it is missing.
     */
    public function read(string $directory, string $file): ?string
    {
        $path = $this->path($directory, $file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local file the export wrote.
        $data = is_file($path) ? file_get_contents($path) : false;

        return false === $data ? null : $data;
    }

    /**
     * The SHA-256 hex digest of a file of an export.
     *
     * @throws ExportFailure When the file cannot be read.
     */
    public function sha256(string $directory, string $file): string
    {
        $path = $this->path($directory, $file);
        $digest = is_file($path) ? hash_file('sha256', $path) : false;
        if (false === $digest) {
            throw ExportFailure::because('A package file cannot be read.');
        }

        return $digest;
    }

    /**
     * The size of a file of an export, or null when it is missing.
     */
    public function size(string $directory, string $file): ?int
    {
        $path = $this->path($directory, $file);
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;

        return false === $size ? null : $size;
    }

    /**
     * Renames a file of an export.
     *
     * @throws ExportFailure When it cannot be renamed.
     */
    public function rename(string $directory, string $from, string $to): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- a rename within the export's own folder.
        if (!@rename($this->path($directory, $from), $this->path($directory, $to))) {
            throw ExportFailure::because('The export package cannot be finished.');
        }
    }

    /**
     * Deletes a file of an export, if it exists.
     */
    public function delete(string $directory, string $file): void
    {
        $path = $this->path($directory, $file);
        if (is_file($path)) {
            wp_delete_file($path);
        }
    }

    /**
     * Deletes the folder of an export with everything in it; nothing when it does not exist or the name is not one
     * this storage makes.
     */
    public function remove(string $directory): void
    {
        if (1 !== preg_match(self::DIRECTORY, $directory)) {
            return;
        }
        $folder = $this->base . '/' . $directory;
        if (!is_dir($folder)) {
            return;
        }
        foreach (scandir($folder) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry && is_file($folder . '/' . $entry)) {
                wp_delete_file($folder . '/' . $entry);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the export's own, now empty, folder.
        @rmdir($folder);
    }

    /**
     * Deletes every export folder (uninstall): packages hold the site's provider keys in plain text.
     */
    public function removeAll(): void
    {
        if (!is_dir($this->base)) {
            return;
        }
        foreach (scandir($this->base) ?: [] as $entry) {
            if (1 === preg_match(self::DIRECTORY, $entry)) {
                $this->remove($entry);
            }
        }
    }

    /**
     * The absolute path of a file of an export.
     *
     * @throws ExportFailure When a name is not one this storage makes (never from user input).
     */
    public function path(string $directory, string $file): string
    {
        if (1 !== preg_match(self::DIRECTORY, $directory) || 1 !== preg_match(self::FILE, $file)) {
            throw ExportFailure::because('Unexpected package file name.');
        }

        return $this->base . '/' . $directory . '/' . $file;
    }

    /**
     * Creates the storage folder and its protection files when missing.
     *
     * @throws ExportFailure When it cannot.
     */
    private function protect(): void
    {
        if (!wp_mkdir_p($this->base)) {
            throw ExportFailure::because('The package folder cannot be created.');
        }
        $files = ['index.php' => self::INDEX, '.htaccess' => self::HTACCESS, 'web.config' => self::WEB_CONFIG];
        foreach ($files as $name => $content) {
            if (!is_file($this->base . '/' . $name)) {
                $this->put($this->base . '/' . $name, $content);
            }
        }
        $parent = dirname($this->base);
        if (!$this->outsideWebRoot && is_dir($parent) && !is_file($parent . '/index.php')) {
            $this->put($parent . '/index.php', self::INDEX);
        }
    }

    /**
     * @throws ExportFailure
     */
    private function put(string $path, string $data): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- the export's own files.
        if (false === @file_put_contents($path, $data)) {
            throw ExportFailure::because('A package file cannot be written.');
        }
    }
}
