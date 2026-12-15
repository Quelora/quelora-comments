<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Closure;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use WP_REST_Response;

/**
 * The export of the Cloud tab (stage 5.6, specs/migration-format.md "Export"; specs/cloud-mode.md §3.2 "Routes the
 * Cloud tab adds"), `manage_options` and answered by WordPress in every mode:
 *
 * - `GET /cloud/export`: the export (CloudExport::describe()) and, when a package is ready, `package.downloadUrl`,
 *   the administrators-only download (ExportDownload, with a nonce).
 * - `POST /cloud/export`: starts an export (202), replacing the previous package; 409 `not_local` in cloud mode, 409
 *   `export_running` while one runs, 409 `migrating` while the site moves to Quelora Cloud (the migration starts its
 *   own export, CloudMigrationController).
 * - `POST /cloud/export/retry`: queues a failed export again from where it stopped (202); 409 `not_failed` otherwise.
 * - `DELETE /cloud/export`: cancels the running export or deletes the package; 404 `no_export` when there is none.
 *
 * The package is made for Quelora Cloud, so starting or continuing an export needs the cloud's current Terms of
 * Service and Privacy Policy accepted by an administrator: 409 `quelora_cloud_terms_required` otherwise (CloudTerms,
 * decision D149). Reading, downloading and deleting a package do not.
 *
 * Errors are `{"success": false, "code", "error"}`. No answer carries a path or a secret.
 */
final class CloudExportController extends AdminController
{
    /** @var Closure(): CloudExport */
    private Closure $export;

    /** @var Closure(): string */
    private Closure $downloadUrl;

    /**
     * @param Closure(): CloudExport $export      The export, built when a route of it answers (registering the
     *                                            routes builds nothing, so other REST requests pay nothing for it).
     * @param Closure(): string      $downloadUrl The download's URL, with the current user's nonce.
     * @param CloudTerms             $terms       The acceptance of the cloud's terms.
     */
    public function __construct(Closure $export, Closure $downloadUrl, private CloudTerms $terms)
    {
        $this->export = $export;
        $this->downloadUrl = $downloadUrl;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/cloud/export',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->describe(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/export',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->start(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/export/retry',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->retry(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                '/cloud/export',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->cancel(),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    private function describe(int $status = 200): WP_REST_Response
    {
        try {
            $export = ($this->export)()->describe();
        } catch (DatabaseError) {
            return $this->failure(500, 'database', 'The export state cannot be read.');
        }
        if (is_array($export['package'] ?? null)) {
            $export['package']['downloadUrl'] = ($this->downloadUrl)();
        }

        return $this->json(['success' => true, 'export' => $export], $status);
    }

    private function start(): WP_REST_Response
    {
        if (!$this->terms->current()) {
            return $this->failure(409, CloudTermsRequired::CODE, CloudTermsRequired::MESSAGE);
        }
        try {
            ($this->export)()->start();
        } catch (ExportRefused $refused) {
            $error = [
                ExportRefused::NOT_LOCAL => 'The site is in cloud mode: its community data is in the cloud.',
                ExportRefused::RUNNING => 'An export is already running.',
                ExportRefused::MIGRATING => 'The site is moving to Quelora Cloud: export from the migration'
                    . ' (POST /cloud/migration/export).',
            ][$refused->reason] ?? 'The export cannot start now.';

            return $this->failure(409, $refused->reason, $error);
        } catch (ExportFailure $failure) {
            return $this->failure(500, 'export_storage', $failure->getMessage());
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The export cannot be queued.');
        }

        return $this->describe(202);
    }

    private function retry(): WP_REST_Response
    {
        if (!$this->terms->current()) {
            return $this->failure(409, CloudTermsRequired::CODE, CloudTermsRequired::MESSAGE);
        }
        try {
            $retried = ($this->export)()->retry();
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The export cannot be queued.');
        }

        return $retried ? $this->describe(202) : $this->failure(409, 'not_failed', 'No export is waiting for a retry.');
    }

    private function cancel(): WP_REST_Response
    {
        return ($this->export)()->cancel()
            ? $this->describe()
            : $this->failure(404, 'no_export', 'There is no export to cancel or delete.');
    }

    /**
     * An error answer.
     */
    private function failure(int $status, string $code, string $error): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $error], $status);
    }
}
