<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Assets;

use Closure;
use Quelora\Comments\Infrastructure\Http\UploadedFile;
use RuntimeException;

/**
 * The extension's image folder, `uploads/quelora-comments/gamification/` (specs/gamification.md §6.12, §7.5): the
 * images of shop items and level frames, stored as `<32 random hex>.<ext>` and named in the data by their path
 * `/gamification/<file>`, which the widget joins to `assetBaseUrl` (§8.2).
 *
 * Only images get in: PNG, GIF (animated too), WebP or JPEG, decided by the file's bytes and readable as an image, at
 * most 5 MB (10 MB from a pack, §7.2) and 2048×2048 px, never SVG (scripts). The folder holds an `index.php` against
 * listings and an `.htaccess` (Apache, LiteSpeed) and `web.config` (IIS) that refuse every file that is not one of
 * those images, so nothing in it can run as a script even if it got in some other way.
 */
final class AssetFolder
{
    /** A stored image's path, as the data names it (`.jpeg` from data stored before this task, §7.5). */
    public const PATH = '/^\/gamification\/[0-9a-f]{32}\.(?:png|gif|webp|jpe?g)$/D';

    /** Largest accepted file, in bytes (§6.12). */
    public const MAX_BYTES = 5_242_880;

    /** Largest image of a pack, in bytes (§7.2): pack frames are animated and larger than an admin's upload. */
    public const MAX_PACK_BYTES = 10_485_760;

    /** Largest accepted width and height, in pixels (§6.12). */
    public const MAX_PIXELS = 2048;

    /** The folder under the plugin's upload folder. */
    public const FOLDER = '/gamification';

    /** Stored extension of each accepted type. */
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/jpeg' => 'jpg',
    ];

    /** The accepted types, in the form wp_handle_upload() takes them. */
    private const MIMES = [
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'jpg|jpeg|jpe' => 'image/jpeg',
    ];

    private const INDEX = "<?php\n// Silence is golden.\n";

    private const HTACCESS = "# Quelora Comments: gamification images only, never scripts.\n"
        . "<FilesMatch \"^(?!.*\\.(?:png|gif|webp|jpe?g)$)\">\n"
        . "\t<IfModule mod_authz_core.c>\n\t\tRequire all denied\n\t</IfModule>\n"
        . "\t<IfModule !mod_authz_core.c>\n\t\tOrder deny,allow\n\t\tDeny from all\n\t</IfModule>\n"
        . "</FilesMatch>\n";

    private const WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
        . "    <security>\n      <requestFiltering>\n        <fileExtensions allowUnlisted=\"false\">\n"
        . "          <add fileExtension=\".png\" allowed=\"true\" />\n"
        . "          <add fileExtension=\".gif\" allowed=\"true\" />\n"
        . "          <add fileExtension=\".webp\" allowed=\"true\" />\n"
        . "          <add fileExtension=\".jpg\" allowed=\"true\" />\n"
        . "          <add fileExtension=\".jpeg\" allowed=\"true\" />\n"
        . "        </fileExtensions>\n      </requestFiltering>\n    </security>\n  </system.webServer>\n"
        . "</configuration>\n";

    /** @var Closure(): string */
    private Closure $base;

    /**
     * @param Closure(): string $base        The plugin's upload folder (`…/uploads/quelora-comments`), without a
     *                                       trailing slash; read only when a file is touched.
     * @param bool              $uploadsOnly Whether only files PHP received in the request are stored (WordPress's
     *                                       uploader, wp_handle_upload()); the test suite sends its own files.
     */
    public function __construct(Closure $base, private bool $uploadsOnly = true)
    {
        $this->base = $base;
    }

    /**
     * The folder of the site's uploads.
     */
    public static function ofUploads(): self
    {
        return new self(
            static fn (): string => untrailingslashit((string) wp_upload_dir(null, false)['basedir'])
                . '/quelora-comments'
        );
    }

    /**
     * Whether a value has the form of a stored image's path (`/gamification/<32 hex>.<ext>`), whether or not the file
     * exists: the only image address the extension's data may hold, never another host's (security review S-26).
     */
    public static function isPath(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match(self::PATH, $value);
    }

    /**
     * Item metadata with no image from elsewhere: `assetUrl` and `thumbnailUrl` are kept only as paths of this folder,
     * and any other text that addresses another host (an absolute, protocol-relative or `data:` URL) is left out, at
     * any depth, so no imported or submitted value makes browsers load a remote image (security review S-26).
     *
     * @param array<array-key, mixed> $metadata
     * @return array<array-key, mixed>
     */
    public static function localImagesOnly(array $metadata): array
    {
        $kept = [];
        foreach ($metadata as $key => $value) {
            if (('assetUrl' === $key || 'thumbnailUrl' === $key) && !self::isPath($value)) {
                continue;
            }
            if (is_string($value) && 1 === preg_match('#^\s*(?:https?:|data:|//|\\\\)#i', $value)) {
                continue;
            }
            $kept[$key] = is_array($value) ? self::localImagesOnly($value) : $value;
        }

        return $kept;
    }

    /**
     * Whether a path names a stored image of the folder.
     */
    public function exists(string $path): bool
    {
        return 1 === preg_match(self::PATH, $path) && is_file(($this->base)() . $path);
    }

    /**
     * Why an uploaded file cannot be stored, or null when it can.
     *
     * @param array<string, mixed> $file One entry of `$_FILES`.
     */
    public function refusal(array $file): ?string
    {
        $path = $file['tmp_name'] ?? null;
        if (UPLOAD_ERR_OK !== (int) ($file['error'] ?? UPLOAD_ERR_OK) || !is_string($path) || !is_file($path)) {
            return 'Unsupported image';
        }

        return null === self::typeOf($path) ? 'Unsupported image' : null;
    }

    /**
     * Stores a file that passed refusal() under a new random name and returns its path (`/gamification/<file>`).
     *
     * @param array<string, mixed> $file One entry of `$_FILES`.
     * @throws RuntimeException When the file cannot be stored.
     */
    public function store(array $file): string
    {
        $source = (string) ($file['tmp_name'] ?? '');
        $type = self::typeOf($source);
        if (null === $type) {
            throw new RuntimeException('Not an accepted image.');
        }
        $folder = $this->prepare();
        $name = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$type];
        $action = $this->uploadsOnly ? UploadedFile::UPLOAD : UploadedFile::MOCK;
        if (!UploadedFile::moveTo($file, $folder . '/' . $name, self::MIMES, $action)) {
            throw new RuntimeException('The image could not be stored.');
        }

        return self::FOLDER . '/' . $name;
    }

    /**
     * Stores a copy of a local file (an image extracted from a pack, §7.4) under a new random name and returns its
     * path, or null when it is not an accepted image of at most `$maxBytes`.
     *
     * @throws RuntimeException When the file cannot be stored.
     */
    public function storeCopy(string $source, int $maxBytes = self::MAX_PACK_BYTES): ?string
    {
        $type = self::typeOf($source, $maxBytes);
        if (null === $type) {
            return null;
        }
        $folder = $this->prepare();
        $name = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$type];
        $target = $folder . '/' . $name;
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- the failure is reported below.
        if (!@copy($source, $target)) {
            throw new RuntimeException('The image could not be stored.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as WordPress sets uploads.
        @chmod($target, 0644);

        return self::FOLDER . '/' . $name;
    }

    /**
     * Where a stored image is on the server, or null when the path names none.
     */
    public function location(string $path): ?string
    {
        return $this->exists($path) ? ($this->base)() . $path : null;
    }

    /**
     * Stores a copy of a local file (an image of a migration package, specs/gamification.md §10.3) under the given
     * stored name, so the data that names it needs no change, and returns its path; null when it is not an accepted
     * image of at most `$maxBytes`, or the name is not one this folder makes or is taken. The extension follows the
     * file's bytes, as store() names files: a name whose extension does not match is refused too.
     *
     * @throws RuntimeException When the file cannot be stored.
     */
    public function storeAs(string $source, string $name, int $maxBytes = self::MAX_PACK_BYTES): ?string
    {
        $path = self::FOLDER . '/' . $name;
        $type = self::typeOf($source, $maxBytes);
        if (
            null === $type || 1 !== preg_match(self::PATH, $path) || $this->exists($path)
            || pathinfo($name, PATHINFO_EXTENSION) !== self::EXTENSIONS[$type]
        ) {
            return null;
        }
        $target = $this->prepare() . '/' . $name;
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- the failure is reported below.
        if (!@copy($source, $target)) {
            throw new RuntimeException('The image could not be stored.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as WordPress sets uploads.
        @chmod($target, 0644);

        return $path;
    }

    /**
     * The SHA-256 of a stored image, or null when the path names none.
     */
    public function sha256(string $path): ?string
    {
        if (!$this->exists($path)) {
            return null;
        }
        $digest = hash_file('sha256', ($this->base)() . $path);

        return false === $digest ? null : $digest;
    }

    /**
     * The stored images, by path, with the time each was last written (Unix seconds).
     *
     * @return array<string, int>
     */
    public function files(): array
    {
        $folder = ($this->base)() . self::FOLDER;
        $files = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            $path = self::FOLDER . '/' . $name;
            if (1 === preg_match(self::PATH, $path) && is_file($folder . '/' . $name)) {
                $files[$path] = (int) filemtime($folder . '/' . $name);
            }
        }

        return $files;
    }

    /**
     * Deletes the stored images among these paths; anything that is not one is left alone.
     *
     * @param list<string> $paths
     */
    public function delete(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            if ($this->exists($path)) {
                wp_delete_file(($this->base)() . $path);
            }
        }
    }

    /**
     * Removes the folder and everything in it (uninstall with the data opt-in, §11.3).
     */
    public function removeAll(): void
    {
        $folder = ($this->base)() . self::FOLDER;
        if (!is_dir($folder)) {
            return;
        }
        foreach (scandir($folder) ?: [] as $name) {
            if ('.' !== $name && '..' !== $name && is_file($folder . '/' . $name)) {
                wp_delete_file($folder . '/' . $name);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the extension's own folder.
        @rmdir($folder);
    }

    /**
     * The accepted image type of a file, read from its bytes, when it is a readable image within the limits.
     */
    private static function typeOf(string $path, int $maxBytes = self::MAX_BYTES): ?string
    {
        if ('' === $path || !is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if (false === $size || 0 === $size || $size > $maxBytes) {
            return null;
        }
        $mime = wp_get_image_mime($path);
        if (!is_string($mime) || !isset(self::EXTENSIONS[$mime])) {
            return null;
        }
        $dimensions = @getimagesize($path);
        if (false === $dimensions || $dimensions[0] < 1 || $dimensions[1] < 1) {
            return null;
        }

        return $dimensions[0] > self::MAX_PIXELS || $dimensions[1] > self::MAX_PIXELS ? null : $mime;
    }

    /**
     * Creates the folder and its protection files when missing; answers the folder.
     *
     * @throws RuntimeException When it cannot be created.
     */
    private function prepare(): string
    {
        $base = ($this->base)();
        $folder = $base . self::FOLDER;
        if (!is_dir($folder) && !wp_mkdir_p($folder)) {
            throw new RuntimeException('The image folder could not be created.');
        }
        $files = [
            $base . '/index.php' => self::INDEX,
            $folder . '/index.php' => self::INDEX,
            $folder . '/.htaccess' => self::HTACCESS,
            $folder . '/web.config' => self::WEB_CONFIG,
        ];
        foreach ($files as $path => $content) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- own files.
            if (!is_file($path) && false === @file_put_contents($path, $content)) {
                throw new RuntimeException('The image folder could not be protected.');
            }
        }

        return $folder;
    }
}
