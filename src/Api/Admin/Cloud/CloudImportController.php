<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Import\CloudFetch;
use Quelora\Comments\Cloud\Import\CloudImport;
use Quelora\Comments\Cloud\Import\ImportMessages;
use Quelora\Comments\Cloud\Import\ImportRefused;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The import from Quelora Cloud (stage 5.8, specs/migration-format.md "Import"; specs/cloud-mode.md §3.2 "Routes the
 * Cloud tab adds", §6.5 the way back), `manage_options` and answered by WordPress in every mode (policy local). Each
 * answer that succeeds is `{"success": true, "import": …}`, the import as CloudImport::describe() shows it:
 *
 * - `GET /cloud/import`: the import; once checked, what stays behind in the cloud (`excluded`) and the warnings.
 * - `POST /cloud/import` `{"size", "name"}`: starts an upload (201), discarding the previous import; 400
 *   `invalid_size`, 413 `too_large`; 409 `migrating`, `import_running`.
 * - `POST /cloud/import/chunk?offset=N`, the slice as the raw body (`application/octet-stream`, at most `maxChunk`
 *   bytes): answers only `{"success": true, "received", "size"}`, what the next slice needs; 409 `not_uploading`,
 *   `invalid_offset`; 413 `chunk_too_large`.
 * - `POST /cloud/import/check`: reads the manifest and queues the check of each file (202); a refused package answers
 *   200 with `status: refused` and `problem`. 409 `not_uploading`, `upload_incomplete`, `migrating`.
 * - `POST /cloud/import/confirm` `{"users": "create"|"unlinked", "switch": true|false}`: the import starts (202).
 *   `users` may be left out while visitors may register (accounts are created); 409 `users_choice_needed`
 *   otherwise. 400 `invalid_users`; 409 `not_ready`, `migrating`, `cid_mismatch`.
 * - `POST /cloud/import/fetch`: "Bring the data back from Quelora Cloud" (cloud mode): the cloud makes the site's
 *   package and the site downloads it from its job queue (CloudFetch, 202; `status: fetching`, `fetch` says where),
 *   then checks it as an upload; the confirmation stays the administrator's. 409 `not_cloud`, `not_connected`,
 *   `fetch_running`, `import_running`, `migrating`.
 * - `POST /cloud/import/retry`: queues a stopped download, check or import again (202); 409 `nothing_to_retry`.
 * - `DELETE /cloud/import`: forgets the import and removes its files; 409 `import_running`, 404 `no_import`.
 *
 * Errors are `{"success": false, "code", "error"}`. No answer carries a path or a secret.
 */
final class CloudImportController extends AdminController
{
    /** HTTP status of each refusal. */
    private const STATUS = [
        ImportRefused::INVALID_SIZE => 400,
        ImportRefused::INVALID_USERS => 400,
        ImportRefused::TOO_LARGE => 413,
        ImportRefused::CHUNK_TOO_LARGE => 413,
        ImportRefused::NO_IMPORT => 404,
    ];

    /** @var Closure(): CloudImport */
    private Closure $import;

    /** @var (Closure(): CloudFetch)|null */
    private ?Closure $fetch;

    /** @var Closure(): int */
    private Closure $userId;

    /**
     * @param Closure(): CloudImport        $import The import, built when a route of it answers.
     * @param (Closure(): CloudFetch)|null  $fetch  The download from Quelora Cloud; null where it is not built.
     * @param (Closure(): int)|null         $userId The current user, who brings the data back.
     */
    public function __construct(Closure $import, ?Closure $fetch = null, ?Closure $userId = null)
    {
        $this->import = $import;
        $this->fetch = $fetch;
        $this->userId = $userId ?? static fn (): int => 0;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/cloud/import',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->describe(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->begin($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import/chunk',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->chunk($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import/check',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->attempt(fn () => ($this->import)()->check(), 202),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import/confirm',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->confirm($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import/fetch',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->fetch(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/import/retry',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->retry(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                '/cloud/import',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->attempt(fn () => ($this->import)()->cancel()),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function begin(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $size = $body['size'] ?? null;
        if (!is_int($size)) {
            return $this->refusal(ImportRefused::because(ImportRefused::INVALID_SIZE));
        }
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';

        return $this->attempt(fn () => ($this->import)()->begin($size, $name), 201);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function chunk(WP_REST_Request $request): WP_REST_Response
    {
        $offset = Input::query($request, 'offset');
        if (null === $offset || 1 !== preg_match('/^\d{1,10}$/', $offset)) {
            return $this->refusal(ImportRefused::because(ImportRefused::INVALID_OFFSET));
        }
        $data = $request->get_body();

        try {
            $run = ($this->import)()->append((int) $offset, $data);
        } catch (ImportRefused $refused) {
            return $this->refusal($refused);
        } catch (ExportFailure $failure) {
            return $this->failure(500, 'import_storage', $failure->getMessage());
        }

        // Only what the next slice needs: the whole state is one GET away.
        return $this->json(['success' => true, 'received' => $run->received, 'size' => $run->size]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function confirm(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $users = $body['users'] ?? null;
        if (null !== $users && !is_string($users)) {
            return $this->refusal(ImportRefused::because(ImportRefused::INVALID_USERS));
        }
        $switch = $body['switch'] ?? true;
        if (!is_bool($switch)) {
            return $this->failure(400, 'invalid_switch', 'switch is true or false.');
        }

        return $this->attempt(fn () => ($this->import)()->confirm($users, $switch), 202);
    }

    private function fetch(): WP_REST_Response
    {
        $fetch = $this->fetch;
        if (null === $fetch) {
            return $this->refusal(ImportRefused::because(ImportRefused::NOT_CONNECTED));
        }

        return $this->attempt(fn () => $fetch()->start(($this->userId)()), 202);
    }

    private function retry(): WP_REST_Response
    {
        try {
            $retried = (null !== $this->fetch && ($this->fetch)()->retry()) || ($this->import)()->retry();
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The import cannot be queued.');
        }

        return $retried
            ? $this->describe(202)
            : $this->refusal(ImportRefused::because(ImportRefused::NOTHING_TO_RETRY));
    }

    /**
     * Runs an action and answers the import, or the refusal.
     */
    private function attempt(Closure $action, int $status = 200): WP_REST_Response
    {
        try {
            $action();
        } catch (ImportRefused $refused) {
            return $this->refusal($refused);
        } catch (ExportFailure $failure) {
            return $this->failure(500, 'import_storage', $failure->getMessage());
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The import cannot be queued.');
        }

        return $this->describe($status);
    }

    private function describe(int $status = 200): WP_REST_Response
    {
        try {
            $import = ($this->import)()->describe();
        } catch (DatabaseError) {
            return $this->failure(500, 'database', 'The import state cannot be read.');
        }

        return $this->json(['success' => true, 'import' => $import], $status);
    }

    private function refusal(ImportRefused $refused): WP_REST_Response
    {
        return $this->failure(
            self::STATUS[$refused->reason] ?? 409,
            $refused->reason,
            ImportMessages::text($refused->reason)
        );
    }

    /**
     * An error answer.
     */
    private function failure(int $status, string $code, string $error): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $error], $status);
    }
}
