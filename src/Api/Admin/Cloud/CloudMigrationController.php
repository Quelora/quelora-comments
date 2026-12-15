<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationMessages;
use Quelora\Comments\Cloud\Migration\MigrationRefused;
use Quelora\Comments\Cloud\ModeSwitchFailure;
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
 * The move to Quelora Cloud and back (stage 5.7, specs/cloud-mode.md §6.5), the routes the Cloud tab's guided flow
 * (stage 5.9) drives, all `manage_options` and answered by WordPress in every mode (policy local). Each answer
 * that succeeds is the migration as CloudMigration::describe() shows it (`mode`, `migration`, `step`, `steps`,
 * `export` with `package.downloadUrl`, `checks`, `switchToCloud`, `switchToLocal`), so a screen reloads into the same
 * place:
 *
 * - `GET /cloud/migration`: the migration. Calls nothing remote.
 * - `POST /cloud/migration`: starts it (local → `migrating`); 409 `not_local`.
 * - `POST /cloud/migration/export`: the fingerprint of the community data, then the export (202); 409
 *   `not_migrating`, `export_running`.
 * - `POST /cloud/migration/upload` `{"cancel": "<import id>"}`: the package goes to Quelora Cloud from the site's job
 *   queue and the cloud imports it (202; decision D158); started again after it stopped, it goes on from what the
 *   cloud holds. `cancel` names another package's upload that holds the cloud (the `upload.blocking` of a stop with
 *   `import_running`), which the administrator asks to cancel first. 409
 *   `not_migrating`, `export_missing`, `not_connected`, `site_key_missing`, `upload_running`. The migration's
 *   `upload` follows it; the cloud's import `done` is the hand-over. (The manual hand-over by SHA-256 is WP-CLI's,
 *   on a development site only.)
 * - `DELETE /cloud/migration`: cancels it (`migrating` → local); 409 `not_migrating`.
 * - `POST /cloud/mode` `{"mode": "cloud"|"local", "acknowledge": ["<warning>", …]}`: the switch. 409 `blocked`
 *   (`blockers`), `acknowledgement_needed` (`warnings`), `not_cloud`; 502 `cloud_settings` (`cloudCode`,
 *   the cloud refused the login and CORS values; the mode is unchanged); 400 `invalid_mode`.
 *
 * Starting the move, its export, the upload and the switch to cloud mode need the cloud's current Terms of Service
 * and Privacy Policy accepted by an administrator (CloudTerms, decision D149): 409 `quelora_cloud_terms_required`
 * otherwise, and nothing changes. Cancelling and the switch back to local mode never need them.
 *
 * Errors are `{"success": false, "code", "error"}` plus the members named. No answer carries a path or a secret.
 */
final class CloudMigrationController extends AdminController
{
    /** @var Closure(): CloudMigration */
    private Closure $migration;

    /** @var Closure(): string */
    private Closure $downloadUrl;

    /** @var Closure(): int */
    private Closure $userId;

    /**
     * @param Closure(): CloudMigration $migration   The migration, built when a route of it answers.
     * @param Closure(): string         $downloadUrl The package's download URL, with the user's nonce.
     * @param Closure(): int            $userId      The current user, who starts the upload.
     */
    public function __construct(Closure $migration, Closure $downloadUrl, Closure $userId)
    {
        $this->migration = $migration;
        $this->downloadUrl = $downloadUrl;
        $this->userId = $userId;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/cloud/migration',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->describe(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/migration',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->attempt(fn () => ($this->migration)()->start()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/migration/export',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->export(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/migration/upload',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->upload($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                '/cloud/migration',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->attempt(fn () => ($this->migration)()->cancel()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/mode',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->switchMode($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    private function export(): WP_REST_Response
    {
        try {
            ($this->migration)()->export();
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        } catch (MigrationRefused $refused) {
            return $this->refused($refused);
        } catch (ExportRefused $refused) {
            return $this->failure(409, $refused->reason, MigrationMessages::text($refused->reason));
        } catch (ExportFailure $failure) {
            return $this->failure(500, 'export_storage', $failure->getMessage());
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The export cannot be queued.');
        }

        return $this->describe(202);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function upload(WP_REST_Request $request): WP_REST_Response
    {
        $cancel = Input::body($request)['cancel'] ?? null;
        try {
            ($this->migration)()->upload(($this->userId)(), is_string($cancel) ? $cancel : null);
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        } catch (MigrationRefused $refused) {
            return $this->refused($refused);
        } catch (DatabaseError | UnknownJobType) {
            return $this->failure(500, 'database', 'The upload cannot be queued.');
        }

        return $this->describe(202);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function switchMode(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $mode = $body['mode'] ?? null;
        $acknowledge = $body['acknowledge'] ?? [];
        if (!in_array($mode, ['cloud', 'local'], true)) {
            return $this->failure(400, 'invalid_mode', 'The mode is cloud or local.');
        }
        if (!is_array($acknowledge) || [] !== array_filter($acknowledge, static fn ($code) => !is_string($code))) {
            return $this->failure(400, 'invalid_acknowledge', 'acknowledge is a list of warning codes.');
        }
        $acknowledge = array_values($acknowledge);
        try {
            if ('cloud' === $mode) {
                ($this->migration)()->toCloud($acknowledge);
            } else {
                ($this->migration)()->toLocal($acknowledge);
            }
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        } catch (MigrationRefused $refused) {
            return $this->refused($refused);
        } catch (ModeSwitchFailure $failure) {
            $status = ModeSwitchFailure::CLOUD_SETTINGS === $failure->reason ? 502 : 409;

            return $this->failure(
                $status,
                $failure->reason,
                MigrationMessages::text($failure->reason),
                null === $failure->cloud ? [] : ['cloudCode' => $failure->cloud->errorCode]
            );
        } catch (DatabaseError) {
            return $this->failure(500, 'database', 'The site\'s data cannot be read.');
        }

        return $this->describe();
    }

    /**
     * Runs an action and answers the migration, or the refusal.
     */
    private function attempt(Closure $action): WP_REST_Response
    {
        try {
            $action();
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        } catch (MigrationRefused $refused) {
            return $this->refused($refused);
        } catch (DatabaseError) {
            return $this->failure(500, 'database', 'The site\'s data cannot be read.');
        }

        return $this->describe();
    }

    private function describe(int $status = 200): WP_REST_Response
    {
        try {
            $migration = ($this->migration)()->describe();
        } catch (DatabaseError) {
            return $this->failure(500, 'database', 'The migration state cannot be read.');
        }
        if (is_array($migration['export']['package'] ?? null)) {
            $migration['export']['package']['downloadUrl'] = ($this->downloadUrl)();
        }

        return $this->json(['success' => true] + $migration, $status);
    }

    /**
     * The answer of a refusal: 409, the codes it lists, and for a blocked switch its warnings too.
     */
    private function refused(MigrationRefused $refused): WP_REST_Response
    {
        $extra = [];
        if (MigrationRefused::BLOCKED === $refused->reason) {
            $extra['blockers'] = $refused->codes;
            $extra['messages'] = array_map([MigrationMessages::class, 'text'], $refused->codes);
        } elseif (MigrationRefused::ACKNOWLEDGEMENT_NEEDED === $refused->reason) {
            $extra['warnings'] = $refused->codes;
            $extra['messages'] = array_map([MigrationMessages::class, 'text'], $refused->codes);
        }

        return $this->failure(409, $refused->reason, MigrationMessages::text($refused->reason), $extra);
    }

    /**
     * The answer of an action that needs the accepted terms.
     */
    private function termsRequired(): WP_REST_Response
    {
        return $this->failure(409, CloudTermsRequired::CODE, CloudTermsRequired::MESSAGE);
    }

    /**
     * An error answer.
     *
     * @param array<string, mixed> $extra More members.
     */
    private function failure(int $status, string $code, string $error, array $extra = []): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $error] + $extra, $status);
    }
}
