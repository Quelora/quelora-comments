<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use InvalidArgumentException;

/**
 * A connection string that cannot be used. The code names the part at fault; the message never quotes the string,
 * which carries a secret.
 */
final class InvalidConnectionString extends InvalidArgumentException
{
    /** Nothing was given. */
    public const EMPTY = 'empty';

    /** Neither a version 2 string nor `URL:CID:SECRET`. */
    public const FORMAT = 'format';

    /** The `cid` is not `QU-XXXXXXXX-XXXXX`. */
    public const CID = 'cid';

    /** The host or URL is not one the plugin may call. */
    public const URL = 'url';

    /** The site key or the secret is malformed. */
    public const KEY = 'key';

    private function __construct(public string $reason)
    {
        parent::__construct('Invalid connection string: ' . $reason . '.');
    }

    /**
     * The failure, by its code (one of this class's constants).
     */
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
