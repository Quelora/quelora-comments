<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON, never as HTML.

/**
 * A pack refused as a whole (specs/gamification.md §7.2, "any archive-level failure refuses the whole pack"), or a
 * request about an import refused: the reason is a code the admin screen translates, the message the English text
 * of the admin API and WP-CLI. Nothing of a refused pack is written outside its temporary folder.
 */
final class PackRefused extends RuntimeException
{
    // The archive (TarReader).
    public const NOT_A_PACK = 'not_a_pack';
    public const UNSUPPORTED_COMPRESSION = 'unsupported_compression';
    public const DAMAGED = 'damaged';
    public const PACK_TOO_LARGE = 'pack_too_large';
    public const UNPACKED_TOO_LARGE = 'unpacked_too_large';
    public const COMPRESSION_RATIO = 'compression_ratio';
    public const TOO_MANY_ENTRIES = 'too_many_entries';
    public const LINK_ENTRY = 'link_entry';
    public const SPECIAL_ENTRY = 'special_entry';
    public const UNSUPPORTED_ENTRY = 'unsupported_entry';
    public const UNSAFE_NAME = 'unsafe_name';
    public const DUPLICATE_NAME = 'duplicate_name';

    // The manifest (PackManifest).
    public const NO_MANIFEST = 'no_manifest';
    public const MANIFEST_TOO_LARGE = 'manifest_too_large';
    public const INVALID_MANIFEST = 'invalid_manifest';
    public const UNSUPPORTED_VERSION = 'unsupported_version';
    public const TOO_MANY_ITEMS = 'too_many_items';

    // Where the pack comes from (PackImport, PackDownload).
    public const INVALID_URL = 'invalid_url';
    public const DOWNLOAD_FAILED = 'download_failed';
    public const STORAGE = 'storage';
    public const STOPPED = 'stopped';

    // Requests about the import (the admin routes and WP-CLI).
    public const IMPORT_RUNNING = 'import_running';
    public const NOT_UPLOADING = 'not_uploading';
    public const INVALID_SIZE = 'invalid_size';
    public const INVALID_OFFSET = 'invalid_offset';
    public const CHUNK_TOO_LARGE = 'chunk_too_large';
    public const UPLOAD_INCOMPLETE = 'upload_incomplete';
    public const NO_FILE = 'no_file';
    public const NO_IMPORT = 'no_import';
    public const NOT_IN_REVIEW = 'not_in_review';

    /** The English text of each reason. */
    private const MESSAGES = [
        self::NOT_A_PACK => 'The file is not a pack: a .gpack is a tar archive, optionally gzip-compressed.',
        self::UNSUPPORTED_COMPRESSION => 'The pack is compressed in a way this site cannot read (only gzip is read).',
        self::DAMAGED => 'The pack is damaged or cut short.',
        self::PACK_TOO_LARGE => 'The pack is larger than 1 GB.',
        self::UNPACKED_TOO_LARGE => 'The pack holds more than 1 GB once unpacked.',
        self::COMPRESSION_RATIO => 'The pack unpacks to far more than its size, as an archive bomb does.',
        self::TOO_MANY_ENTRIES => 'The pack holds more than 10,000 files.',
        self::LINK_ENTRY => 'The pack holds a symbolic or hard link; packs hold files and folders only.',
        self::SPECIAL_ENTRY => 'The pack holds a device or a pipe; packs hold files and folders only.',
        self::UNSUPPORTED_ENTRY => 'The pack holds an entry of a kind this site does not read.',
        self::UNSAFE_NAME => 'The pack holds a file name that is absolute, leaves its folder or is not valid text.',
        self::DUPLICATE_NAME => 'The pack holds two files with the same name.',
        self::NO_MANIFEST => 'The pack has no manifest.json at its root.',
        self::MANIFEST_TOO_LARGE => 'The pack\'s manifest.json is larger than 4 MB.',
        self::INVALID_MANIFEST => 'The pack\'s manifest.json is not valid: it needs a version and a list of items.',
        self::UNSUPPORTED_VERSION => 'The pack\'s format version is not supported (version 1 is read).',
        self::TOO_MANY_ITEMS => 'The pack lists more than 5,000 items.',
        self::INVALID_URL => 'The address must be a public https:// address.',
        self::DOWNLOAD_FAILED => 'The pack could not be downloaded from that address.',
        self::STORAGE => 'The pack could not be stored on this site.',
        self::STOPPED => 'The import stopped before its end. Start it again.',
        self::IMPORT_RUNNING => 'A pack import is already running.',
        self::NOT_UPLOADING => 'No pack upload is in progress.',
        self::INVALID_SIZE => 'Invalid pack size.',
        self::INVALID_OFFSET => 'Unexpected offset',
        self::CHUNK_TOO_LARGE => 'The slice is larger than the site accepts.',
        self::UPLOAD_INCOMPLETE => 'The upload is not complete.',
        self::NO_FILE => 'No pack file was sent.',
        self::NO_IMPORT => 'There is no pack import.',
        self::NOT_IN_REVIEW => 'The pack import is not waiting for a confirmation.',
    ];

    /**
     * @param string $reason One of the constants.
     */
    public function __construct(public string $reason, ?string $message = null)
    {
        parent::__construct($message ?? self::messageOf($reason));
    }

    /**
     * The refusal of a reason, with its English text.
     */
    public static function because(string $reason): self
    {
        return new self($reason);
    }

    /**
     * The English text of a reason.
     */
    public static function messageOf(string $reason): string
    {
        return self::MESSAGES[$reason] ?? 'The pack cannot be imported.';
    }
}
