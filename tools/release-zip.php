<?php

/**
 * Zips a release copy (tools/build-release.sh): every file and folder under <base>/<folder>, stored as
 * <folder>/<path> in sorted order, each dated <timestamp> (HEAD's commit time), so one commit always gives the same
 * zip. Folders get their own entries, as WordPress's own plugin zips have.
 *
 * Usage: php tools/release-zip.php <base> <folder> <zip> <timestamp>
 *
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

[, $base, $folder, $target, $time] = array_pad($argv, 5, '');
if ($base === '' || $folder === '' || $target === '' || !ctype_digit($time) || !is_dir($base . '/' . $folder)) {
    fwrite(STDERR, "Usage: php tools/release-zip.php <base> <folder> <zip> <timestamp>\n");
    exit(64);
}

$paths = [$folder . '/'];
$entries = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($base . '/' . $folder, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
$prefix = strlen($base) + 1;
foreach ($entries as $entry) {
    $paths[] = substr($entry->getPathname(), $prefix) . ($entry->isDir() ? '/' : '');
}
sort($paths, SORT_STRING);

$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "Cannot create {$target}.\n");
    exit(1);
}
foreach ($paths as $path) {
    $isDir = substr($path, -1) === '/';
    // addEmptyDir stores the folder's name with its trailing slash, as $path has it.
    $added = $isDir ? $zip->addEmptyDir(rtrim($path, '/')) : $zip->addFile($base . '/' . $path, $path);
    if (
        !$added
        || !$zip->setMtimeName($path, (int) $time)
        || !$zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, ($isDir ? 040755 : 0100644) << 16)
    ) {
        fwrite(STDERR, "Cannot add {$path} to {$target}.\n");
        exit(1);
    }
}
if (!$zip->close()) {
    fwrite(STDERR, "Cannot write {$target}.\n");
    exit(1);
}
