<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output as HTML.

/**
 * A cloud call that did not succeed, classified as specs/cloud-mode.md §3.1 item 6 says:
 *
 * - AUTH: 401, or 403 with a `site_key_*` code (C1); also a call that needs a key the site does not hold;
 * - SUSPENDED: 403 with the code `tenant_suspended` (bridge contract v1 §4, decision D150): the site's account in
 *   Quelora Cloud is suspended; the key is fine, so it never asks to check it;
 * - READ_ONLY: 403 with the code `tenant_read_only` (bridge contract v1 §7 item 18, decision D154): the account's
 *   plan ended and the cloud takes no new comments or replies. Only the creation of a comment meets it, which the
 *   plugin never sends today; a kind of its own, so no caller mistakes it for a refused key or a suspension;
 * - UNAVAILABLE: 429, 5xx, a timeout, a TLS or DNS failure, or a 2xx that is not JSON;
 * - REFUSED: any other 4xx, with the cloud's `error` or `message` text.
 *
 * `$errorCode` is a short code for the status record (`http_401`, `timeout`, `tls`, …); the cloud's body is never kept
 * beyond its `message` and `code` members and, for a refusal of the migration routes, its `received` and `import`
 * members ($details); no URL, header or secret is.
 */
final class CloudFailure extends RuntimeException
{
    public const AUTH = 'quelora_cloud_auth';

    public const UNAVAILABLE = 'quelora_cloud_unavailable';

    public const REFUSED = 'quelora_cloud_refused';

    public const SUSPENDED = 'quelora_cloud_suspended';

    public const READ_ONLY = 'quelora_cloud_read_only';

    /** The cloud's `code` of a refusal because the site's tenant is suspended. */
    public const TENANT_SUSPENDED_CODE = 'tenant_suspended';

    /** The cloud's `code` of a refusal because the site's tenant is read-only. */
    public const TENANT_READ_ONLY_CODE = 'tenant_read_only';

    /**
     * What a refusal of the migration routes adds (`received` of a 409 `offset_mismatch`, the `import` of a 409
     * `import_running`).
     *
     * @var array{received?: int, import?: array<mixed>}
     */
    public array $details = [];

    /**
     * @param string      $kind         AUTH, SUSPENDED, READ_ONLY, UNAVAILABLE or REFUSED.
     * @param string      $errorCode    The short code for the status record.
     * @param int         $status       The cloud's HTTP status; 0 when no answer arrived.
     * @param string      $cloudMessage The cloud's `error` or `message` text (REFUSED, AUTH, SUSPENDED and
     *                                  READ_ONLY), or `""`.
     * @param string|null $cloudCode    The cloud's `code` member, when it sent one.
     * @param int|null    $retryAfter   Seconds of the cloud's `Retry-After`, when it sent one.
     */
    public function __construct(
        public string $kind,
        public string $errorCode,
        public int $status = 0,
        public string $cloudMessage = '',
        public ?string $cloudCode = null,
        public ?int $retryAfter = null
    ) {
        parent::__construct($kind . ': ' . $errorCode);
    }

    /**
     * The code a refused step of the migration (the upload of the package, the download of the cloud's export) stops
     * with: `tenant_suspended`, `tenant_read_only`, the cloud's `code` (a refused key's `site_key_*`, `too_large`,
     * `tenant_not_found`, …), `migration_unavailable` for a dashboard API without the migration routes (Express's
     * 404 page, without a code), otherwise the short code (`http_409`, …).
     */
    public function refusalCode(): string
    {
        return match ($this->kind) {
            self::SUSPENDED => self::TENANT_SUSPENDED_CODE,
            self::READ_ONLY => self::TENANT_READ_ONLY_CODE,
            self::AUTH => $this->cloudCode ?? 'credentials_refused',
            default => $this->cloudCode ?? (404 === $this->status ? 'migration_unavailable' : $this->errorCode),
        };
    }
}
