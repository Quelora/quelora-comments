<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use RuntimeException;

/**
 * An import action that cannot be done now, with its reason (ImportMessages has the text of each).
 */
final class ImportRefused extends RuntimeException
{
    /** The site is moving to Quelora Cloud (mode `migrating`): cancel the migration first. */
    public const MIGRATING = 'migrating';

    /** An import is checking or writing; wait for it, or for its failure. */
    public const RUNNING = 'import_running';

    /** The size given is not a whole number of bytes above zero. */
    public const INVALID_SIZE = 'invalid_size';

    /** The package is larger than a ZIP without ZIP64 can be (4 GiB). */
    public const TOO_LARGE = 'too_large';

    /** A slice is larger than CloudImport::MAX_CHUNK. */
    public const CHUNK_TOO_LARGE = 'chunk_too_large';

    /** No upload is in progress. */
    public const NOT_UPLOADING = 'not_uploading';

    /** The slice does not continue the upload (its offset is past what was received, or it overflows the size). */
    public const INVALID_OFFSET = 'invalid_offset';

    /** The check needs every byte of the package. */
    public const UPLOAD_INCOMPLETE = 'upload_incomplete';

    /** Nothing waits for a confirmation. */
    public const NOT_READY = 'not_ready';

    /** The site does not let visitors register: the administrator says whether the import creates accounts. */
    public const USERS_CHOICE_NEEDED = 'users_choice_needed';

    /** `users` is `create` or `unlinked`. */
    public const INVALID_USERS = 'invalid_users';

    /** The package is another site's, and this site has community data of its own. */
    public const CID_MISMATCH = 'cid_mismatch';

    /** No import is waiting for a retry. */
    public const NOTHING_TO_RETRY = 'nothing_to_retry';

    /** There is no import. */
    public const NO_IMPORT = 'no_import';

    /** The package file given to WP-CLI cannot be read. */
    public const UNREADABLE = 'unreadable';

    /** Bringing the data back from Quelora Cloud needs cloud mode. */
    public const NOT_CLOUD = 'not_cloud';

    /** Bringing the data back needs the connection to Quelora Cloud and its site key. */
    public const NOT_CONNECTED = 'not_connected';

    /** A download of the cloud's package is under way. */
    public const FETCH_RUNNING = 'fetch_running';

    /**
     * @param string $reason One of the constants.
     */
    private function __construct(public string $reason)
    {
        parent::__construct(ImportMessages::text($reason));
    }

    /**
     * A refusal for a reason.
     */
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
