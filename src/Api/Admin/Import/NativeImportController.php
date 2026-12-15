<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Import;

use Closure;
use Quelora\Comments\Admin\NativeImportAction;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Integrations\NativeComments\NativeImport;
use Quelora\Comments\Integrations\NativeComments\NativeImportUnavailable;
use WP_REST_Response;

/**
 * The import of native WordPress comments in the setup wizard's last step (task 4.8): the routes of the status
 * screen's button (NativeImportAction), for the same administrators (`manage_options`), answered by WordPress in every
 * mode (policy local):
 *
 * - `GET /native-import`: `{"success": true, "available", "state", "importable", "imported", "skipped", "remaining",
 *   "statusUrl"}`, NativeImport::status(); `available` is false outside local mode.
 * - `POST /native-import`: queues the import as the button does; 202 `result: "queued"` or 200 `result: "already"`
 *   (an import is queued or running), with the status; 409 `unavailable` outside local mode (specs/cloud-mode.md
 *   §3.6); 500 `failed` when the job cannot be queued.
 */
final class NativeImportController extends AdminController
{
    /** @var Closure(): string */
    private Closure $statusUrl;

    /**
     * @param NativeImport             $import    The import.
     * @param (Closure(): string)|null $statusUrl The status screen's URL; by default from admin_url().
     */
    public function __construct(private NativeImport $import, ?Closure $statusUrl = null)
    {
        $this->statusUrl = $statusUrl ?? static fn (): string
            => admin_url('admin.php?page=' . StatusPage::SLUG);
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/native-import',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json(['success' => true] + $this->status()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/native-import',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->start(),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * Queues the import, with the outcomes of the status screen's button.
     */
    private function start(): WP_REST_Response
    {
        try {
            $queued = null !== $this->import->start();
        } catch (NativeImportUnavailable) {
            return $this->refused(409, NativeImportAction::UNAVAILABLE, 'The import works in local mode only.');
        } catch (DatabaseError | UnknownJobType) {
            return $this->refused(500, NativeImportAction::FAILED, 'The import could not be queued.');
        }

        return $this->json(
            ['success' => true, 'result' => $queued ? NativeImportAction::QUEUED : NativeImportAction::ALREADY]
                + $this->status(),
            $queued ? 202 : 200
        );
    }

    /**
     * The import's state and progress.
     *
     * @return array{available: bool, state: string, importable: int, imported: int, skipped: int, remaining: int,
     *               statusUrl: string}
     * @throws DatabaseError
     */
    private function status(): array
    {
        $status = $this->import->status();
        $progress = $status->progress;

        return [
            'available' => $status->available,
            'state' => $status->state,
            'importable' => $progress->importable,
            'imported' => $progress->imported,
            'skipped' => $progress->skipped,
            'remaining' => $progress->remaining(),
            'statusUrl' => ($this->statusUrl)(),
        ];
    }

    private function refused(int $status, string $code, string $error): WP_REST_Response
    {
        return $this->json(['success' => false, 'code' => $code, 'error' => $error], $status);
    }
}
