<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

/**
 * The English text of each refusal of the import (ImportRefused) and of each reason a package is refused
 * (InvalidPackage), for the routes and WP-CLI. The Cloud tab (stage 5.9) translates by code.
 */
final class ImportMessages
{
    private const TEXT = [
        ImportRefused::MIGRATING => 'The site is moving to Quelora Cloud: cancel the migration before importing.',
        ImportRefused::RUNNING => 'An import is under way: wait for it to finish.',
        ImportRefused::INVALID_SIZE => 'Give the package\'s size in bytes.',
        ImportRefused::TOO_LARGE => 'The package is larger than 4 GB, which a migration package cannot be.',
        ImportRefused::CHUNK_TOO_LARGE => 'The slice is too large: send at most 8 MB at a time.',
        ImportRefused::NOT_UPLOADING => 'No upload is in progress: start one first.',
        ImportRefused::INVALID_OFFSET => 'The slice does not continue the upload: send it from the offset received.',
        ImportRefused::UPLOAD_INCOMPLETE => 'The package has not been received in full.',
        ImportRefused::NOT_READY => 'No checked package waits for a confirmation.',
        ImportRefused::USERS_CHOICE_NEEDED => 'The site does not let visitors register: say whether the import'
            . ' creates WordPress accounts for the members it cannot link (users: create or unlinked).',
        ImportRefused::INVALID_USERS => 'users is create or unlinked.',
        ImportRefused::CID_MISMATCH => 'The package belongs to another Quelora site (site.cid), and this site has'
            . ' community data of its own.',
        ImportRefused::NOTHING_TO_RETRY => 'No import is waiting for a retry.',
        ImportRefused::NO_IMPORT => 'There is no import.',
        ImportRefused::UNREADABLE => 'The package file cannot be read.',
        ImportRefused::NOT_CLOUD => 'The site is not in cloud mode: there is nothing to bring back from Quelora'
            . ' Cloud.',
        ImportRefused::NOT_CONNECTED => 'The connection to Quelora Cloud holds no site key: connect with a'
            . ' connection string that carries one (version 2).',
        ImportRefused::FETCH_RUNNING => 'The package of Quelora Cloud is being downloaded: wait for it to finish.',
    ];

    /**
     * The text of a code; a generic one for a code it does not know.
     */
    public static function text(string $code): string
    {
        return self::TEXT[$code] ?? 'The import cannot do this now.';
    }
}
