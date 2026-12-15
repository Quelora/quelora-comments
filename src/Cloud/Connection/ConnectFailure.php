<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use Quelora\Comments\Cloud\Http\CloudFailure;
use RuntimeException;

/**
 * Connect did not save a connection. The reason is a code the Cloud tab turns into a message; nothing here quotes
 * the connection string or a secret.
 */
final class ConnectFailure extends RuntimeException
{
    /** The connection string is malformed; `$detail` is InvalidConnectionString's reason. */
    public const INVALID_STRING = 'invalid_string';

    /** The string names another `cid` and the site already has community data (D99). */
    public const CID_MISMATCH = 'cid_mismatch';

    /** The cloud refused the key or the secret (401, 403). */
    public const CREDENTIALS_REFUSED = 'credentials_refused';

    /** The dashboard API knows no client with this `cid`. */
    public const CID_UNKNOWN = 'cid_unknown';

    /** The cloud answered for another `cid`. */
    public const CLOUD_CID_MISMATCH = 'cloud_cid_mismatch';

    /**
     * An older string's URL is not a dashboard API (the cloud dashboard prints the public API URL there): the
     * dashboard API URL must be given in the advanced field. `$detail` is that URL, taken as the public API.
     */
    public const DASHBOARD_URL_NEEDED = 'dashboard_url_needed';

    /** The advanced dashboard API URL is not one the plugin may call. */
    public const INVALID_DASHBOARD_URL = 'invalid_dashboard_url';

    /** The integration config named no public API URL. */
    public const PUBLIC_API_UNKNOWN = 'public_api_unknown';

    /** The widget secret could not be fetched with the site key (C1). */
    public const WIDGET_SECRET_UNAVAILABLE = 'widget_secret_unavailable';

    /** The cloud could not be reached, or failed (5xx, 429, timeout, TLS, DNS). */
    public const UNAVAILABLE = 'unavailable';

    /** The cloud refused the request for another reason (4xx). */
    public const REFUSED = 'refused';

    /** The secrets cannot be encrypted on this server (OpenSSL missing, malformed encryption key). */
    public const CRYPTO = 'crypto';

    /**
     * @param string            $reason One of this class's constants.
     * @param string            $detail A non-secret detail (InvalidConnectionString's reason, a public URL).
     * @param CloudFailure|null $cloud  The cloud failure behind it.
     */
    public function __construct(public string $reason, public string $detail = '', public ?CloudFailure $cloud = null)
    {
        parent::__construct('Cloud connection failed: ' . $reason . '.', 0, $cloud);
    }
}
