<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

/**
 * Stores a file of a request's upload at a path the caller chose, through WordPress's own uploader
 * (wp_handle_upload()), so its upload checks and filters apply as they do to the media library.
 *
 * The callers have already read the file's bytes and decided what it is; this only puts it in place.
 */
final class UploadedFile
{
    /** The upload action of a file PHP received in this request. */
    public const UPLOAD = 'wp_handle_upload';

    /** WordPress's action for a file that is not one, as core's REST tests use; the file is copied, then deleted. */
    public const MOCK = 'wp_handle_mock_upload';

    /**
     * Moves an uploaded file to `$target` and answers whether it is there.
     *
     * @param array<string, mixed>       $file   One entry of `$_FILES`.
     * @param string                     $target The path the file must have; its folder exists and the name is free.
     * @param array<string, string>|null $mimes  The accepted types, in the form wp_handle_upload() takes them, checked
     *                                           against the file's bytes; null when the caller checks the content
     *                                           itself (an archive WordPress has no type for).
     * @param string                     $action UPLOAD, or MOCK in the tests.
     */
    public static function moveTo(array $file, string $target, ?array $mimes, string $action = self::UPLOAD): bool
    {
        $folder = dirname($target);
        $name = basename($target);
        $file['name'] = $name;
        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        /**
         * @param array<string, mixed> $dirs
         * @return array<string, mixed>
         */
        $into = static function (array $dirs) use ($folder): array {
            $base = untrailingslashit((string) ($dirs['basedir'] ?? ''));
            $url = '' !== $base && str_starts_with($folder, $base . '/')
                ? untrailingslashit((string) ($dirs['baseurl'] ?? '')) . substr($folder, strlen($base))
                : '';

            return ['path' => $folder, 'url' => $url, 'subdir' => '', 'error' => false] + $dirs;
        };
        $overrides = ['test_form' => false, 'action' => $action];
        if (null === $mimes) {
            $overrides['test_type'] = false;
        } else {
            $overrides['mimes'] = $mimes;
        }
        add_filter('upload_dir', $into);
        try {
            $stored = wp_handle_upload($file, $overrides);
        } finally {
            remove_filter('upload_dir', $into);
        }
        if (isset($stored['error'])) {
            return false;
        }
        if ($stored['file'] !== $target) {
            // Another plugin renamed it on the way (wp_handle_upload_prefilter): the caller needs its own name.
            wp_delete_file($stored['file']);

            return false;
        }

        return true;
    }
}
