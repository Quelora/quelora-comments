<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\Clock;
use RuntimeException;

/**
 * Avatar and background files uploaded from the widget (decision D32): checked to be a real image of an accepted
 * type, moved into `uploads/quelora/{avatars|backgrounds}/` through WordPress's own upload handling, and deleted
 * when replaced.
 *
 * The original stored any file under a forced `.webp` name and never deleted old ones (specs/public-api.md §6,
 * "Upload hardening"). Here the content decides: the file's bytes must be a JPEG, PNG or WebP image (the widget
 * sends WebP), the stored name gets the real extension, and WordPress checks the type again while moving the file.
 * Files are not added to the media library: they belong to the member's profile, not to the site's content.
 */
final class ImageStore
{
    /**
     * Largest accepted file, in bytes (the original's multer `fileSize` limit, 5 MB).
     */
    public const MAX_BYTES = 5_242_880;

    /** The file is over MAX_BYTES (or over PHP's own upload limit). */
    public const TOO_LARGE = 'too-large';

    /** The file is not a readable image of an accepted type. */
    public const NOT_AN_IMAGE = 'not-an-image';

    /**
     * Accepted types, in the form wp_handle_upload() takes them.
     */
    private const MIMES = [
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    /**
     * Extension stored for each accepted type.
     */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Folder under `uploads/quelora/` of each profile field.
     */
    private const FOLDERS = ['picture' => 'avatars', 'background' => 'backgrounds'];

    /**
     * @param Clock  $clock  Time in the file names (`{author}-{epoch ms}`, as the original named them).
     * @param string $action The upload action wp_handle_upload() runs: `wp_handle_upload`, which only accepts files
     *                       PHP received in this request; the test suite passes WordPress's own
     *                       `wp_handle_mock_upload`, as core's REST tests do.
     */
    public function __construct(private Clock $clock, private string $action = 'wp_handle_upload')
    {
    }

    /**
     * Why the uploaded file cannot be stored (TOO_LARGE, NOT_AN_IMAGE), or null when it can.
     *
     * @param array<string, mixed> $file One entry of `$_FILES`.
     */
    public function refusal(array $file): ?string
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_OK);
        if (UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error) {
            return self::TOO_LARGE;
        }
        $path = $file['tmp_name'] ?? null;
        if (UPLOAD_ERR_OK !== $error || !is_string($path) || '' === $path || !is_file($path)) {
            return self::NOT_AN_IMAGE;
        }
        $size = filesize($path);
        if (false === $size || $size > self::MAX_BYTES) {
            return false === $size ? self::NOT_AN_IMAGE : self::TOO_LARGE;
        }

        return null === self::mime($path) ? self::NOT_AN_IMAGE : null;
    }

    /**
     * Stores a file that passed refusal() for a profile field and returns its public URL.
     *
     * @param array<string, mixed> $file   One entry of `$_FILES`.
     * @param string               $field  `picture` or `background`.
     * @param string               $author The owner's author hash, which starts the file name.
     * @throws RuntimeException When WordPress cannot store the file.
     */
    public function store(array $file, string $field, string $author): string
    {
        $path = (string) ($file['tmp_name'] ?? '');
        $mime = self::mime($path);
        if (null === $mime || !isset(self::FOLDERS[$field])) {
            throw new RuntimeException('Not an accepted image.');
        }
        $file['name'] = sprintf(
            '%s-%d%s.%s',
            $author,
            $this->clock->milliseconds(),
            'background' === $field ? '.background' : '',
            self::EXTENSIONS[$mime]
        );
        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $folder = static fn (array $dirs): array => self::inFolder($dirs, self::FOLDERS[$field]);
        add_filter('upload_dir', $folder);
        try {
            $stored = wp_handle_upload(
                $file,
                ['test_form' => false, 'mimes' => self::MIMES, 'action' => $this->action]
            );
        } finally {
            remove_filter('upload_dir', $folder);
        }
        if (isset($stored['error'])) {
            throw new RuntimeException('WordPress could not store the uploaded image.');
        }

        return $stored['url'];
    }

    /**
     * Deletes the file behind a URL this store returned for the field; any other URL (the WordPress avatar, an
     * image of the cloud, a file elsewhere in uploads) is left alone.
     */
    public function delete(?string $url, string $field): void
    {
        if (null === $url || !isset(self::FOLDERS[$field])) {
            return;
        }
        $uploads = wp_get_upload_dir();
        $relative = '/quelora/' . self::FOLDERS[$field] . '/';
        $base = (string) $uploads['baseurl'] . $relative;
        if (!str_starts_with($url, $base)) {
            return;
        }
        $name = substr($url, strlen($base));
        // Only a plain file name of this folder: nothing that could climb out of it.
        if ('' === $name || 1 !== preg_match('/^[A-Za-z0-9._-]+$/D', $name) || str_contains($name, '..')) {
            return;
        }
        $path = (string) $uploads['basedir'] . $relative . $name;
        if (is_file($path)) {
            wp_delete_file($path);
        }
    }

    /**
     * The image type read from the file's bytes, when it is one of the accepted types.
     */
    private static function mime(string $path): ?string
    {
        if ('' === $path || !is_file($path)) {
            return null;
        }
        $mime = wp_get_image_mime($path);

        return is_string($mime) && isset(self::EXTENSIONS[$mime]) && false !== @getimagesize($path) ? $mime : null;
    }

    /**
     * The `upload_dir` values moved to `uploads/quelora/{folder}` (no year/month subfolders).
     *
     * @param array<string, mixed> $dirs
     * @return array<string, mixed>
     */
    private static function inFolder(array $dirs, string $folder): array
    {
        $subdir = '/quelora/' . $folder;
        $dirs['subdir'] = $subdir;
        $dirs['path'] = $dirs['basedir'] . $subdir;
        $dirs['url'] = $dirs['baseurl'] . $subdir;

        return $dirs;
    }
}
