<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudModeSwitch;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\ConnectionTest;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Cloud\Export\ExportRun;
use Quelora\Comments\Cloud\Export\Manifest;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The move to Quelora Cloud and back (stage 5.7, specs/cloud-mode.md §6.5): a state machine the Cloud tab (5.9) and
 * WP-CLI drive in steps the administrator can leave and resume. Its state is the mode (`quelora_comments_mode`) and
 * the record MigrationStore keeps; every step's status is read again from what the site holds (the export, the
 * connection, the last connection test), so a reload, a second administrator or WP-CLI always see the same thing.
 *
 * Local → cloud needs the cloud's current Terms of Service and Privacy Policy accepted by an administrator
 * (CloudTerms, decision D149): `start`, `export`, `upload`, `handover` and the switch throw CloudTermsRequired without
 * it, and the checklist's first check (`terms`) fails. Cancelling and the way back never need it.
 * 1. `start`: local → `migrating`. Visitors and the admin keep using the local tables (§1.1); only what would change
 *    the package without being in it stops (the native import, Disconnect, the activity purge).
 * 2. `export`: the package (stage 5.6), started by the migration, which first takes the fingerprint of the community
 *    data (CommunityFingerprint), so the switch knows whether the site changed since.
 * 3. `connect`: Connect and Test connection (§4.4); a site key is needed (the upload, the switch's login and CORS
 *    values and the admin adapter sign with it).
 * 4. `upload`: the package goes to Quelora Cloud from the site's job queue and the cloud imports it (PackageUploader,
 *    decision D158); the cloud's import `done` is the hand-over. What the cloud did not import (`notImported`, such
 *    as gamification) and the documents it skipped are warnings of the switch (`cloud_not_imported`,
 *    `cloud_skipped`). On a development site only, WP-CLI may still confirm a package the cloud operator loaded by
 *    hand (handOver()).
 * 5. `switch`: the pre-flight checklist (checks()) has no blocker, and every warning is acknowledged; then
 *    CloudModeSwitch: the login and CORS values, the cloud backfill, a new `configVersion`, mode `cloud`.
 *
 * Cloud → local: bring the data back from Quelora Cloud (CloudFetch) or import a package exported from it (stage
 * 5.8, CloudImport), then switch; the import
 * switches at its end unless told not to. Once an import of a package made after the switch has its data in
 * (recordImport()), the switch needs no acknowledgement. Without one, switching back restores local mode on the
 * frozen local tables (nothing local is lost: cloud mode writes none of the community data, D96), and the warning
 * `cloud_data_not_imported` says that what was written in the cloud since the switch is not on the site; it must be
 * acknowledged. Neither switch happens while an import writes (`import_running`).
 */
final class CloudMigration
{
    public const STEP_START = 'start';

    public const STEP_EXPORT = 'export';

    public const STEP_CONNECT = 'connect';

    public const STEP_UPLOAD = 'upload';

    public const STEP_SWITCH = 'switch';

    /** A step's state. */
    public const DONE = 'done';

    public const TODO = 'todo';

    public const RUNNING = 'running';

    public const FAILED = 'failed';

    /** A check's state: passed, blocks the switch, needs an acknowledgement, not evaluated (an earlier one fails). */
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const WARN = 'warn';

    public const SKIP = 'skip';

    /** Check codes (with ModeSwitchFailure's and MigrationRefused::NOT_MIGRATING). */
    public const OLD_PLUGIN_ACTIVE = 'old_plugin_active';

    public const EXPORT_RUNNING = 'export_running';

    public const EXPORT_FAILED = 'export_failed';

    /** The package was not uploaded to Quelora Cloud yet. */
    public const UPLOAD_NEEDED = 'upload_needed';

    /** The package is being uploaded, or Quelora Cloud is importing it. */
    public const UPLOAD_RUNNING = 'upload_running';

    /** The upload stopped (a refusal of the cloud, or its jobs ran out of attempts): start it again. */
    public const UPLOAD_FAILED = 'upload_failed';

    /** Quelora Cloud refused the package (`upload.problem.code`). */
    public const CLOUD_IMPORT_REFUSED = 'cloud_import_refused';

    /** Quelora Cloud's import of the package failed (`upload.problem.code`). */
    public const CLOUD_IMPORT_FAILED = 'cloud_import_failed';

    /**
     * Quelora Cloud did not import part of the package (`report.notImported`: gamification, other extensions): a
     * warning of the switch, acknowledged, since that data is not in the cloud.
     */
    public const CLOUD_NOT_IMPORTED = 'cloud_not_imported';

    /**
     * Quelora Cloud skipped documents of the package (`skipped` counts of its report: a duplicate key, a document of
     * another tenant, a value it refuses): a warning of the switch, acknowledged, since those documents are not in
     * the cloud. Its detail is in the hand-over's report (CloudImportReport::skipped()).
     */
    public const CLOUD_SKIPPED = 'cloud_skipped';

    public const EXPORT_OUTDATED = 'export_outdated';

    public const SITE_KEY_MISSING = 'site_key_missing';

    public const CONNECTION_UNTESTED = 'connection_untested';

    public const CONNECTION_TEST_FAILED = 'connection_test_failed';

    /** The connection test's CORS step failed: the switch sets the site's origin (§3.4 item 4); not a blocker. */
    public const CORS_AT_SWITCH = 'cors_at_switch';

    /** What the cloud holds since the switch is not imported (stage 5.8): switching back must be acknowledged. */
    public const CLOUD_DATA_NOT_IMPORTED = 'cloud_data_not_imported';

    /** @var Closure(int): string */
    private Closure $fingerprint;

    /** @var Closure(): bool */
    private Closure $development;

    /** @var Closure(): bool */
    private Closure $oldPlugin;

    /** @var Closure(): bool */
    private Closure $importing;

    private ?MigrationUpload $upload;

    /**
     * @param CloudMode              $mode        The site's mode.
     * @param OptionStore            $options     Where the mode is written.
     * @param MigrationStore         $store       The migration's record.
     * @param CloudModeSwitch        $switch      Points the widget and the admin at the cloud and back.
     * @param CloudConnectionStore   $connections The saved connection.
     * @param ClientId               $clientId    The site's `cid`.
     * @param CloudStatus            $status      The last connection test and the cloud's capabilities.
     * @param CloudTerms             $terms       The acceptance of the cloud's terms (D149).
     * @param MigrationExport        $export      The export.
     * @param Closure(int): string   $fingerprint The digest of the community data, leaving out the posts created
     *                                            since the time given (CommunityFingerprint::of()).
     * @param Closure(): bool        $development Whether the site is a development site (D98).
     * @param Closure(): bool        $oldPlugin   Whether the old `quelora-wp-plugin` is active.
     * @param ObjectIdGenerator      $ids         The migration's id.
     * @param Clock                  $clock       Times.
     * @param (Closure(): bool)|null $importing   Whether an import from Quelora Cloud is writing the site's data.
     * @param MigrationUpload|null   $upload      The upload's jobs; null where the upload is not offered.
     */
    public function __construct(
        private CloudMode $mode,
        private OptionStore $options,
        private MigrationStore $store,
        private CloudModeSwitch $switch,
        private CloudConnectionStore $connections,
        private ClientId $clientId,
        private CloudStatus $status,
        private CloudTerms $terms,
        private MigrationExport $export,
        Closure $fingerprint,
        Closure $development,
        Closure $oldPlugin,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        ?Closure $importing = null,
        ?MigrationUpload $upload = null
    ) {
        $this->fingerprint = $fingerprint;
        $this->development = $development;
        $this->oldPlugin = $oldPlugin;
        $this->importing = $importing ?? static fn (): bool => false;
        $this->upload = $upload;
    }

    /**
     * Starts a migration: local → `migrating`.
     *
     * @throws CloudTermsRequired Without the accepted terms.
     * @throws MigrationRefused   NOT_LOCAL outside local mode, IMPORT_RUNNING while an import writes.
     */
    public function start(): MigrationState
    {
        $this->terms->require();
        if (CloudMode::LOCAL !== $this->mode->current()) {
            throw new MigrationRefused(MigrationRefused::NOT_LOCAL);
        }
        if (($this->importing)()) {
            throw new MigrationRefused(MigrationRefused::IMPORT_RUNNING);
        }
        $state = new MigrationState($this->ids->generate(), $this->clock->milliseconds());
        $this->store->save($state);
        $this->options->set(OptionNames::MODE, CloudMode::MIGRATING, true);

        return $state;
    }

    /**
     * Starts the migration's export, after taking the fingerprint of the data it starts from; a new export forgets
     * the upload and the hand-over of the previous one.
     *
     * @throws CloudTermsRequired Without the accepted terms.
     * @throws MigrationRefused NOT_MIGRATING outside a migration.
     * @throws ExportRefused    While an export runs.
     * @throws ExportFailure    When the storage folder cannot be created.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function export(): MigrationState
    {
        $this->terms->require();
        $state = $this->migrating();
        $now = $this->clock->milliseconds();
        $baseline = ['at' => $now, 'value' => ($this->fingerprint)($now)];
        $state->exportId = $this->export->start();
        $state->baseline = $baseline;
        $state->handover = null;
        $state->upload = null;
        $this->store->save($state);

        return $state;
    }

    /**
     * Starts the upload of the migration's package to Quelora Cloud (step 4), or starts it again after it stopped:
     * the cloud's import of the same package continues where the cloud is (nothing is sent twice). The jobs do the
     * rest (PackageUploader); the hand-over is recorded when the cloud's import is `done`.
     *
     * @param int         $userId Who starts it (0 for WP-CLI).
     * @param string|null $cancel The id of another package's upload that holds the tenant (`blocking`, after a stop
     *                            with `import_running`), which the administrator asks to cancel.
     * @throws CloudTermsRequired Without the accepted terms.
     * @throws MigrationRefused NOT_MIGRATING, EXPORT_MISSING (no finished package of this migration),
     *                          NOT_CONNECTED, SITE_KEY_MISSING, UPLOAD_RUNNING (a job of it waits or runs),
     *                          UPLOAD_UNAVAILABLE (no job queue here).
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function upload(int $userId, ?string $cancel = null): MigrationState
    {
        $this->terms->require();
        $state = $this->migrating();
        $package = $this->package($state);
        $connection = $this->connections->load($this->clientId->current());
        if (null === $connection) {
            throw new MigrationRefused(MigrationRefused::NOT_CONNECTED);
        }
        if (null === $connection->siteKey) {
            throw new MigrationRefused(MigrationRefused::SITE_KEY_MISSING);
        }
        if (null === $this->upload) {
            throw new MigrationRefused(MigrationRefused::UPLOAD_UNAVAILABLE);
        }
        if ($this->upload->running()) {
            throw new MigrationRefused(MigrationRefused::UPLOAD_RUNNING);
        }
        $state->upload = UploadRecord::start(
            (string) $state->exportId,
            (string) $package['file'],
            (int) $package['size'],
            (string) $package['sha256'],
            $userId,
            $this->clock->milliseconds(),
            null !== $cancel && 1 === preg_match('/^[0-9a-f]{24}$/', $cancel) ? $cancel : null
        );
        $state->handover = null;
        $this->store->save($state);
        $this->upload->queue($state->id);

        return $state;
    }

    /**
     * Records that the cloud operator loaded the migration's package by hand, named by its SHA-256: the development
     * fallback of the upload (WP-CLI only, for a cloud without the migration routes).
     *
     * @param string $sha256 The package's SHA-256, as the export reports it.
     * @param int    $userId Who confirms it.
     * @throws CloudTermsRequired Without the accepted terms.
     * @throws MigrationRefused DEVELOPMENT_ONLY on a site that is not a development site, NOT_MIGRATING,
     *                          EXPORT_MISSING (no finished package of this migration) or PACKAGE_MISMATCH.
     * @throws DatabaseError
     */
    public function handOver(string $sha256, int $userId): MigrationState
    {
        $this->terms->require();
        if (!($this->development)()) {
            throw new MigrationRefused(MigrationRefused::DEVELOPMENT_ONLY);
        }
        $state = $this->migrating();
        $package = $this->package($state);
        if (!hash_equals((string) $package['sha256'], strtolower(trim($sha256)))) {
            throw new MigrationRefused(MigrationRefused::PACKAGE_MISMATCH);
        }
        $state->handover = [
            'at' => $this->clock->milliseconds(),
            'by' => $userId,
            'file' => (string) $package['file'],
            'size' => (int) $package['size'],
            'sha256' => (string) $package['sha256'],
            'importId' => null,
            'report' => null,
        ];
        $this->store->save($state);

        return $state;
    }

    /**
     * Gives up the migration: `migrating` → local. The export's package stays until it expires or is deleted.
     *
     * @throws MigrationRefused NOT_MIGRATING outside a migration.
     */
    public function cancel(): void
    {
        if (CloudMode::MIGRATING !== $this->mode->current()) {
            throw new MigrationRefused(MigrationRefused::NOT_MIGRATING);
        }
        $this->options->set(OptionNames::MODE, CloudMode::LOCAL, true);
        $this->store->clear();
    }

    /**
     * Switches to cloud mode once the pre-flight has no blocker and its warnings are acknowledged; returns them.
     *
     * @param list<string> $acknowledged The warnings the administrator accepted.
     * @return list<string>
     * @throws CloudTermsRequired Without the accepted terms; nothing was sent.
     * @throws MigrationRefused  BLOCKED or ACKNOWLEDGEMENT_NEEDED, with the codes.
     * @throws ModeSwitchFailure When the cloud did not take the site's login and CORS values; the mode is unchanged.
     * @throws DatabaseError
     */
    public function toCloud(array $acknowledged): array
    {
        $this->terms->require();
        $check = $this->switchToCloud();
        if ([] !== $check['blockers']) {
            throw new MigrationRefused(MigrationRefused::BLOCKED, $check['blockers']);
        }
        $missing = array_values(array_diff($check['warnings'], $acknowledged));
        if ([] !== $missing) {
            throw new MigrationRefused(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $missing);
        }
        $this->switch->toCloud();
        $state = $this->store->load() ?? new MigrationState($this->ids->generate(), $this->clock->milliseconds());
        $state->switchedAt = $this->clock->milliseconds();
        $state->returnedAt = null;
        $this->store->save($state);

        return $check['warnings'];
    }

    /**
     * Switches back to local mode once its warnings are acknowledged.
     *
     * @param list<string> $acknowledged The warnings the administrator accepted.
     * @throws MigrationRefused NOT_CLOUD outside cloud mode, BLOCKED while an import writes, or
     *                          ACKNOWLEDGEMENT_NEEDED.
     */
    public function toLocal(array $acknowledged): void
    {
        $check = $this->switchToLocal();
        if (in_array(MigrationRefused::NOT_CLOUD, $check['blockers'], true)) {
            throw new MigrationRefused(MigrationRefused::NOT_CLOUD);
        }
        if ([] !== $check['blockers']) {
            throw new MigrationRefused(MigrationRefused::BLOCKED, $check['blockers']);
        }
        $missing = array_values(array_diff($check['warnings'], $acknowledged));
        if ([] !== $missing) {
            throw new MigrationRefused(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $missing);
        }
        $this->switch->toLocal();
        $state = $this->store->load();
        if (null !== $state) {
            $state->returnedAt = $this->clock->milliseconds();
            $this->store->save($state);
        }
    }

    /**
     * Records that an import from Quelora Cloud has its data in (CloudImport, before its own switch): a package made
     * after the switch to cloud mode brings back what the cloud holds, so the way back needs no acknowledgement.
     *
     * @param string $importId         The import's run.
     * @param int    $packageCreatedAt When its package was made (`manifest.created_at`), epoch milliseconds.
     */
    public function recordImport(string $importId, int $packageCreatedAt): void
    {
        $state = $this->store->load();
        if (null === $state) {
            if (CloudMode::CLOUD !== $this->mode->current()) {
                return;
            }
            $state = new MigrationState($this->ids->generate(), $this->clock->milliseconds());
        }
        $state->imported = [
            'id' => $importId,
            'at' => $this->clock->milliseconds(),
            'packageCreatedAt' => $packageCreatedAt,
        ];
        $this->store->save($state);
    }

    /**
     * The finished package's path on the server, for WP-CLI (the cloud operator's loader); null when none is ready.
     */
    public function packagePath(): ?string
    {
        return $this->export->path();
    }

    /**
     * The pre-flight checklist of the switch to cloud mode, in order, each `{id, status, code}`. Reads what the site
     * holds and calls nothing remote. `export_current` reads every exported table (CommunityFingerprint), so it is
     * evaluated only once the migration's package is ready, never while the export runs.
     *
     * @param array<string, mixed>|null $export The export's description, when the caller has it.
     * @return list<array{id: string, status: string, code: string|null}>
     * @throws DatabaseError
     */
    public function checks(?array $export = null): array
    {
        $state = $this->store->load();
        $mode = $this->mode->current();
        $checks = [];
        $checks[] = self::check('terms', $this->terms->current() ? null : CloudTermsRequired::CODE);
        $checks[] = self::check(
            'migration',
            CloudMode::MIGRATING === $mode ? null : MigrationRefused::NOT_MIGRATING
        );
        $checks[] = self::check('old_plugin', ($this->oldPlugin)() ? self::OLD_PLUGIN_ACTIVE : null);

        $exportCode = $this->exportCode($state, $export);
        $checks[] = self::check('export', $exportCode);
        // Only while migrating: the fingerprint reads every community table, and outside the move it answers nothing.
        if (null !== $exportCode || null === $state?->baseline || CloudMode::MIGRATING !== $mode) {
            $checks[] = self::skipped('export_current');
        } else {
            $current = ($this->fingerprint)($state->baseline['at']);
            $checks[] = hash_equals($state->baseline['value'], $current)
                ? self::check('export_current', null)
                : ['id' => 'export_current', 'status' => self::WARN, 'code' => self::EXPORT_OUTDATED];
        }

        $connection = $this->connections->load($this->clientId->current());
        if (null === $connection) {
            $checks[] = self::check('connection', ModeSwitchFailure::NOT_CONNECTED);
            foreach (['widget_secret', 'public_api', 'site_key', 'connection_test'] as $id) {
                $checks[] = self::skipped($id);
            }
        } else {
            // A suspended tenant (D150) fails the connection's check: the cloud would serve the site nothing.
            $checks[] = self::check(
                'connection',
                $this->status->tenantSuspended() ? ModeSwitchFailure::TENANT_SUSPENDED : null
            );
            $checks[] = self::check(
                'widget_secret',
                $connection->widgetSecret->hasValue() ? null : ModeSwitchFailure::WIDGET_SECRET_MISSING
            );
            $checks[] = self::check(
                'public_api',
                '' === $connection->publicApiUrl ? ModeSwitchFailure::PUBLIC_API_UNKNOWN : null
            );
            $checks[] = self::check('site_key', null === $connection->siteKey ? self::SITE_KEY_MISSING : null);
            $checks[] = $this->testCheck();
        }
        $checks[] = null !== $exportCode
            ? self::skipped('handover')
            : self::check('handover', $this->uploadCode($state));
        // What the cloud did not import (gamification, other extensions) is lost with the switch: never a surprise.
        $notImported = $state?->handover['report']['notImported'] ?? [];
        $checks[] = match (true) {
            null !== $exportCode || null === $state?->handover => self::skipped('cloud_report'),
            [] !== $notImported => ['id' => 'cloud_report', 'status' => self::WARN, 'code' => self::CLOUD_NOT_IMPORTED],
            default => self::check('cloud_report', null),
        };
        // Nor what it skipped (4,000 comments went unnoticed in the first round trip).
        $skipped = null === $state?->handover ? 0 : CloudImportReport::skipped(
            is_array($state->handover['report'] ?? null) ? $state->handover['report'] : []
        )['total'];
        $checks[] = match (true) {
            null !== $exportCode || null === $state?->handover => self::skipped('cloud_skipped'),
            $skipped > 0 => ['id' => 'cloud_skipped', 'status' => self::WARN, 'code' => self::CLOUD_SKIPPED],
            default => self::check('cloud_skipped', null),
        };

        if ($this->status->offersPrivacy()) {
            $checks[] = self::check('privacy', null);
        } else {
            $checks[] = [
                'id' => 'privacy',
                'status' => ($this->development)() ? self::WARN : self::FAIL,
                'code' => ModeSwitchFailure::PRIVACY_UNAVAILABLE,
            ];
        }

        return $checks;
    }

    /**
     * What a switch to cloud mode would meet: `blockers` (the codes of the failed checks, in order) and `warnings`
     * (to acknowledge).
     *
     * @return array{allowed: bool, blockers: list<string>, warnings: list<string>}
     * @throws DatabaseError
     */
    public function switchToCloud(): array
    {
        return self::summary($this->checks());
    }

    /**
     * What a switch back to local mode would meet: outside cloud mode it is blocked (`not_cloud`; a migration in
     * progress is cancelled instead), and so it is while an import writes (`import_running`); in cloud mode the
     * warning that the cloud's data is not imported, unless an import of a package made after the switch has its
     * data in (stage 5.8).
     *
     * @return array{allowed: bool, blockers: list<string>, warnings: list<string>}
     */
    public function switchToLocal(): array
    {
        if (CloudMode::CLOUD !== $this->mode->current()) {
            return ['allowed' => false, 'blockers' => [MigrationRefused::NOT_CLOUD], 'warnings' => []];
        }
        if (($this->importing)()) {
            return ['allowed' => false, 'blockers' => [MigrationRefused::IMPORT_RUNNING], 'warnings' => []];
        }
        $state = $this->store->load();
        $imported = $state?->imported;
        if (null !== $imported && $imported['packageCreatedAt'] >= (int) $state->switchedAt) {
            return ['allowed' => true, 'blockers' => [], 'warnings' => []];
        }

        return ['allowed' => true, 'blockers' => [], 'warnings' => [self::CLOUD_DATA_NOT_IMPORTED]];
    }

    /**
     * The migration as the Cloud tab shows it: the mode, the record, the steps and the current one, the export, the
     * checklist and both switches. No secret, no path.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function describe(): array
    {
        $mode = $this->mode->current();
        $state = $this->store->load();
        $export = $this->export->describe();
        $checks = $this->checks($export);
        $byId = [];
        foreach ($checks as $check) {
            $byId[$check['id']] = $check;
        }
        $passed = static fn (string ...$ids): bool => [] === array_filter(
            $ids,
            static fn (string $id): bool => self::PASS !== ($byId[$id]['status'] ?? null)
        );
        $exportStep = match ($byId['export']['code']) {
            null => self::DONE,
            self::EXPORT_RUNNING => self::RUNNING,
            self::EXPORT_FAILED => self::FAILED,
            default => self::TODO,
        };
        $steps = [
            self::STEP_START => CloudMode::LOCAL === $mode ? self::TODO : self::DONE,
            self::STEP_EXPORT => $exportStep,
            self::STEP_CONNECT => $passed('connection', 'widget_secret', 'public_api', 'site_key', 'connection_test')
                ? self::DONE
                : self::TODO,
            self::STEP_UPLOAD => match (true) {
                $passed('handover') => self::DONE,
                self::UPLOAD_RUNNING === $byId['handover']['code'] => self::RUNNING,
                in_array(
                    $byId['handover']['code'],
                    [self::UPLOAD_FAILED, self::CLOUD_IMPORT_REFUSED, self::CLOUD_IMPORT_FAILED],
                    true
                ) => self::FAILED,
                default => self::TODO,
            },
            self::STEP_SWITCH => CloudMode::CLOUD === $mode ? self::DONE : self::TODO,
        ];
        if (CloudMode::CLOUD === $mode) {
            // Done: what remains of the record is history; the switch needed every step.
            $steps = array_fill_keys(array_keys($steps), self::DONE);
        }
        $current = null;
        foreach ($steps as $id => $status) {
            if (self::DONE !== $status) {
                $current = $id;
                break;
            }
        }
        $list = [];
        foreach ($steps as $id => $status) {
            $list[] = ['id' => $id, 'status' => $status];
        }

        return [
            'mode' => $mode,
            'migration' => null === $state ? null : self::describeState($state),
            'step' => $current,
            'steps' => $list,
            'export' => $export,
            'upload' => $this->describeUpload($state),
            'checks' => $checks,
            'switchToCloud' => self::summary($checks),
            'switchToLocal' => $this->switchToLocal(),
        ];
    }

    /**
     * The record of a migration in progress.
     *
     * @throws MigrationRefused NOT_MIGRATING.
     */
    private function migrating(): MigrationState
    {
        if (CloudMode::MIGRATING !== $this->mode->current()) {
            throw new MigrationRefused(MigrationRefused::NOT_MIGRATING);
        }
        $state = $this->store->load();
        if (null === $state) {
            // `migrating` without a record (the option was removed by hand): the migration starts over.
            $state = new MigrationState($this->ids->generate(), $this->clock->milliseconds());
            $this->store->save($state);
        }

        return $state;
    }

    /**
     * The migration's finished package (`file`, `size`, `sha256`, …).
     *
     * @return array<string, mixed>
     * @throws MigrationRefused EXPORT_MISSING when the migration's export is not done.
     * @throws DatabaseError
     */
    private function package(MigrationState $state): array
    {
        $export = $this->export->describe();
        $package = is_array($export['package'] ?? null) ? $export['package'] : null;
        if (
            null === $state->exportId || ($export['id'] ?? null) !== $state->exportId
            || ExportRun::DONE !== ($export['status'] ?? null) || null === $package
        ) {
            throw new MigrationRefused(MigrationRefused::EXPORT_MISSING);
        }

        return $package;
    }

    /**
     * Why the hand-over is not done (null when it is): the package's upload and the cloud's import of it.
     *
     * @throws DatabaseError
     */
    private function uploadCode(?MigrationState $state): ?string
    {
        if (null !== $state?->handover) {
            return null;
        }
        $upload = $state?->upload;

        return match ($upload['status'] ?? null) {
            UploadRecord::RUNNING => null !== $this->upload && $this->upload->running()
                ? self::UPLOAD_RUNNING
                : self::UPLOAD_FAILED,
            UploadRecord::REFUSED => self::CLOUD_IMPORT_REFUSED,
            UploadRecord::FAILED => 'failed' === ($upload['cloud']['status'] ?? null)
                ? self::CLOUD_IMPORT_FAILED
                : self::UPLOAD_FAILED,
            default => self::UPLOAD_NEEDED,
        };
    }

    /**
     * The upload as the Cloud tab and WP-CLI show it: its state, the bytes the cloud holds, the cloud's import
     * (status, progress, `duplicate`), the problem, the report, and whether it stopped (`stopped`, with the last
     * job's `error`). Null before the first upload.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    private function describeUpload(?MigrationState $state): ?array
    {
        $upload = $state?->upload;
        if (null === $upload) {
            return null;
        }
        $time = static fn (mixed $at): ?string => is_int($at) ? Manifest::time($at) : null;
        $running = UploadRecord::RUNNING === $upload['status'];
        $stopped = $running && (null === $this->upload || !$this->upload->running());

        return [
            'status' => $stopped ? 'stopped' : $upload['status'],
            'phase' => $running ? $upload['phase'] : null,
            'file' => $upload['file'],
            'size' => $upload['size'],
            'sha256' => $upload['sha256'],
            'received' => $upload['received'],
            'importId' => $upload['importId'],
            'startedAt' => $time($upload['startedAt']),
            'finishedAt' => $time($upload['finishedAt']),
            'cloud' => $upload['cloud'],
            'problem' => $upload['problem'],
            'blocking' => $upload['blocking'] ?? null,
            'error' => $stopped ? ($this->upload?->lastError() ?? 'The upload stopped before it finished.') : null,
            'report' => $upload['report'],
        ];
    }

    /**
     * Why the migration's package is not ready (null when it is): none started by the migration, replaced, running,
     * stopped. A package handed over stays ready after its file expires.
     *
     * @param array<string, mixed>|null $export The export's description, read here when null.
     * @throws DatabaseError
     */
    private function exportCode(?MigrationState $state, ?array $export): ?string
    {
        if (null === $state || null === $state->exportId) {
            return MigrationRefused::EXPORT_MISSING;
        }
        if (null !== $state->handover) {
            return null;
        }
        $export ??= $this->export->describe();
        if (($export['id'] ?? null) !== $state->exportId) {
            return MigrationRefused::EXPORT_MISSING;
        }

        return match ($export['status'] ?? null) {
            ExportRun::DONE => null,
            ExportRun::RUNNING => self::EXPORT_RUNNING,
            'failed' => self::EXPORT_FAILED,
            default => MigrationRefused::EXPORT_MISSING,
        };
    }

    /**
     * The last connection test: run after the connection was saved (Connect forgets the previous one), and without
     * a failed step but CORS, which the switch sets.
     *
     * @return array{id: string, status: string, code: string|null}
     */
    private function testCheck(): array
    {
        $test = $this->status->read()['lastTest'] ?? null;
        if (!is_array($test) || !is_array($test['steps'] ?? null)) {
            return self::check('connection_test', self::CONNECTION_UNTESTED);
        }
        $failed = [];
        foreach ($test['steps'] as $step) {
            if (is_array($step) && ConnectionTest::FAIL === ($step['status'] ?? null)) {
                $failed[] = (string) ($step['id'] ?? '');
            }
        }
        if ([] === $failed) {
            return self::check('connection_test', null);
        }
        if (['cors'] === $failed) {
            return ['id' => 'connection_test', 'status' => self::PASS, 'code' => self::CORS_AT_SWITCH];
        }

        return self::check('connection_test', self::CONNECTION_TEST_FAILED);
    }

    /**
     * A check that passes (no code) or fails with the code.
     *
     * @return array{id: string, status: string, code: string|null}
     */
    private static function check(string $id, ?string $failure): array
    {
        return ['id' => $id, 'status' => null === $failure ? self::PASS : self::FAIL, 'code' => $failure];
    }

    /**
     * A check not evaluated: an earlier one fails.
     *
     * @return array{id: string, status: string, code: null}
     */
    private static function skipped(string $id): array
    {
        return ['id' => $id, 'status' => self::SKIP, 'code' => null];
    }

    /**
     * The blockers and warnings of a checklist.
     *
     * @param list<array{id: string, status: string, code: string|null}> $checks
     * @return array{allowed: bool, blockers: list<string>, warnings: list<string>}
     */
    private static function summary(array $checks): array
    {
        $blockers = [];
        $warnings = [];
        foreach ($checks as $check) {
            if (self::FAIL === $check['status']) {
                $blockers[] = (string) $check['code'];
            } elseif (self::WARN === $check['status']) {
                $warnings[] = (string) $check['code'];
            }
        }

        return ['allowed' => [] === $blockers, 'blockers' => $blockers, 'warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    private static function describeState(MigrationState $state): array
    {
        $time = static fn (?int $at): ?string => null === $at ? null : Manifest::time($at);
        $handover = $state->handover;

        return [
            'id' => $state->id,
            'startedAt' => Manifest::time($state->startedAt),
            'exportId' => $state->exportId,
            'exportStartedAt' => $time($state->baseline['at'] ?? null),
            'handover' => null === $handover ? null : [
                'confirmedAt' => Manifest::time($handover['at']),
                'file' => $handover['file'],
                'size' => $handover['size'],
                'sha256' => $handover['sha256'],
                'importId' => $handover['importId'] ?? null,
                'report' => $handover['report'] ?? null,
            ],
            'switchedAt' => $time($state->switchedAt),
            'returnedAt' => $time($state->returnedAt),
            'imported' => null === $state->imported ? null : [
                'id' => $state->imported['id'],
                'at' => Manifest::time($state->imported['at']),
                'packageCreatedAt' => Manifest::time($state->imported['packageCreatedAt']),
            ],
        ];
    }
}
