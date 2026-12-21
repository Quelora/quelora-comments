<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin;

use Quelora\Comments\Api\Admin\Cloud\CloudAdminDispatch;
use Closure;
use Quelora\Comments\Api\Admin\Cloud\CloudConnectionController;
use Quelora\Comments\Api\Admin\Cloud\CloudExportController;
use Quelora\Comments\Api\Admin\Cloud\CloudImportController;
use Quelora\Comments\Api\Admin\Cloud\CloudMigrationController;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\Admin\CloudSettings;
use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\Connection\ConnectionTest;
use Quelora\Comments\Cloud\Connection\Connector;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportDownload;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Import\CloudFetch;
use Quelora\Comments\Cloud\Import\CloudImport;
use Quelora\Comments\Cloud\Import\ImportServices;
use Quelora\Comments\Cloud\Migration\CloudExportPort;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\CommunityFingerprint;
use Quelora\Comments\Cloud\Migration\MigrationUpload;
use Quelora\Comments\Cloud\SiteVerification\SiteClaimRelay;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

/**
 * The admin controllers of the cloud connection (stage 5.1, specs/cloud-mode.md §4.4), of the export (stage 5.6), of
 * the migration and mode switch (stage 5.7, §6.5) and of the import from the cloud (stage 5.8), and the cloud adapter
 * that answers the admin routes in cloud mode (stage 5.2, §3). Built when the REST API starts; building them calls
 * nothing remote. Connecting also sets the cloud client's login and CORS values (stage 5.3, §3.4
 * item 4).
 */
final class CloudRoutes
{
    /**
     * @param wpdb          $db       WordPress database access (whether the site has community data).
     * @param TableRegistry $tables   Table names of the current site.
     * @param CloudServices $cloud    The cloud connection's objects.
     * @param ClientId        $clientId The site's `cid`.
     * @param CloudSyncStatus $sync     The cloud sync jobs' status and pause.
     * @param (Closure(): CloudExport)|null $export The export; null where it is not under test.
     * @param (Closure(): CloudImport)|null $import The import from the cloud; null where it is not under test.
     * @param (Closure(): CloudFetch)|null  $fetch  The download of the cloud's package; null where it is not built.
     * @param MigrationUpload|null          $upload The upload of the migration's package; null where it is not built.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private CloudServices $cloud,
        private ClientId $clientId,
        private CloudSyncStatus $sync,
        private ?Closure $export = null,
        private ?Closure $import = null,
        private ?Closure $fetch = null,
        private ?MigrationUpload $upload = null
    ) {
    }

    /**
     * The controllers.
     *
     * @return list<AdminController>
     */
    public function controllers(): array
    {
        $clients = $this->cloud->clients();
        $status = $this->cloud->status();
        $export = [];
        // What a switch to cloud mode would meet: the migration's pre-flight (the bare switch's checks where the
        // export is not under test).
        $switchToCloud = fn (): array => $this->cloud->modeSwitch()->check();
        if (null !== $this->export) {
            $migration = fn (): CloudMigration => $this->migration();
            $download = static fn (): string => ExportDownload::url();
            $export = [
                new CloudExportController($this->export, $download, $this->cloud->terms()),
                new CloudMigrationController($migration, $download, static fn (): int => get_current_user_id()),
            ];
            $switchToCloud = fn (): array => $this->migration()->switchToCloud();
        }
        if (null !== $this->import) {
            $export[] = new CloudImportController(
                $this->import,
                $this->fetch,
                static fn (): int => get_current_user_id()
            );
        }

        return [
            ...$export,
            new CloudConnectionController(
                $this->cloud->store(),
                $status,
                $this->cloud->mode(),
                $this->cloud->dev(),
                $this->clientId,
                new Connector(
                    $this->cloud->store(),
                    $clients,
                    $status,
                    $this->cloud->dev(),
                    $this->clientId,
                    fn (): bool => $this->hasCommunityData(),
                    $this->cloud->terms(),
                    $this->cloud->loginSetup(),
                    $this->cloud->availability()
                ),
                new ConnectionTest(
                    $clients,
                    $status,
                    static fn (): string => self::origin(home_url()),
                    static fn (): int => time(),
                    $this->cloud->terms(),
                    new SiteClaimRelay($this->cloud->siteVerification())
                ),
                $this->sync,
                $switchToCloud,
                $this->cloud->terms(),
                static fn (): int => get_current_user_id(),
                static function (int $userId): ?string {
                    $user = get_userdata($userId);

                    return false === $user ? null : $user->display_name;
                },
                static fn (): array => [
                    'outsideWebRoot' => ExportStorage::forSite()->outsideWebRoot(),
                    'webServer' => ExportStorage::webServer(),
                ],
                $this->cloud->availability()
            ),
        ];
    }

    /**
     * The migration to Quelora Cloud, for one request.
     */
    private function migration(): CloudMigration
    {
        $export = $this->export;
        assert(null !== $export);

        return $this->cloud->migration(
            new CloudExportPort($export),
            new CommunityFingerprint($this->db, $this->tables, new WordPressOptionStore()),
            ImportServices::importing(new WordPressOptionStore()),
            $this->upload
        );
    }

    /**
     * The cloud mode's answer of an admin route, or null when the local controller answers
     * (AdminRouteRegistrar). Reads the mode only; in cloud mode it builds the adapter for this request.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function answer(AdminRoute $route, WP_REST_Request $request): ?WP_REST_Response
    {
        return (new CloudAdminDispatch($this->cloud->mode(), fn (): CloudAdminProxy => $this->proxy()))
            ->answer($route, $request);
    }

    /**
     * The adapter for one request, over the saved connection.
     */
    private function proxy(): CloudAdminProxy
    {
        return new CloudAdminProxy($this->cloud->client(), $this->cloud->site());
    }

    /**
     * Whether the site has a comment or a profile (a fresh install has neither).
     */
    private function hasCommunityData(): bool
    {
        foreach ([TableRegistry::COMMENTS, TableRegistry::PROFILES] as $table) {
            $wpdb = $this->db;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an uncached existence probe of the plugin's own table.
            $found = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $this->tables->name($table)));
            if (null !== $found) {
                return true;
            }
        }

        return false;
    }

    /**
     * The origin of a URL: scheme, host and port when it is not the scheme's default, as a browser sends it.
     */
    public static function origin(string $url): string
    {
        return CloudSettings::origin($url);
    }
}
