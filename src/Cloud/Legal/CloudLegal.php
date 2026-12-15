<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Legal;

/**
 * Quelora Cloud's Terms of Service and Privacy Policy (decision D149): where they are published and the versions this
 * plugin release asks an administrator to accept before any site data is sent to the cloud (CloudTerms).
 *
 * The one place to change them. The plugin never fetches these addresses: the Cloud tab shows them as links the
 * administrator opens, and a new version reaches a site only with a plugin release that changes the constants here.
 * A version newer than the one a site accepted asks for acceptance again (CloudTerms::current()).
 */
final class CloudLegal
{
    /** The Terms of Service. */
    public const TERMS_URL = 'https://quelora.org/comments/terms';

    /** The Privacy Policy. */
    public const PRIVACY_URL = 'https://quelora.org/comments/privacy';

    /** The version of the Terms of Service an administrator accepts: the date they were published, `YYYY-MM-DD`. */
    public const TERMS_VERSION = '2026-12-11';

    /** The version of the Privacy Policy an administrator accepts: the date it was published, `YYYY-MM-DD`. */
    public const PRIVACY_VERSION = '2026-12-11';
}
