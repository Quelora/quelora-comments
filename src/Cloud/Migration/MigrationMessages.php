<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\ModeSwitchFailure;

/**
 * The English text of every code the migration answers (the routes' `error`, WP-CLI's lines): pre-flight blockers,
 * warnings and refusals. The Cloud tab (stage 5.9) translates by code.
 */
final class MigrationMessages
{
    private const TEXTS = [
        CloudTermsRequired::CODE => CloudTermsRequired::MESSAGE,
        MigrationRefused::NOT_LOCAL => 'Only a site in local mode can start a move to Quelora Cloud.',
        MigrationRefused::NOT_MIGRATING => 'The site is not moving to Quelora Cloud: start the migration first.',
        MigrationRefused::NOT_CLOUD => 'The site is not in cloud mode. A move in progress is cancelled instead.',
        MigrationRefused::EXPORT_MISSING => 'The migration has no finished export package: export the site\'s data.',
        MigrationRefused::PACKAGE_MISMATCH => 'This is not the migration\'s package: confirm the SHA-256 of the'
            . ' package the export made.',
        MigrationRefused::BLOCKED => 'The switch to Quelora Cloud is blocked.',
        MigrationRefused::ACKNOWLEDGEMENT_NEEDED => 'The switch has warnings to acknowledge.',
        CloudMigration::OLD_PLUGIN_ACTIVE => 'The old Quelora plugin (quelora-wp-plugin) is active: deactivate it,'
            . ' or both plugins would serve comments.',
        CloudMigration::EXPORT_RUNNING => 'The export is still running.',
        CloudMigration::EXPORT_FAILED => 'The export stopped: retry it or export again.',
        CloudMigration::UPLOAD_NEEDED => 'Upload the package to Quelora Cloud.',
        CloudMigration::UPLOAD_RUNNING => 'The package is being uploaded to Quelora Cloud, or imported there.',
        CloudMigration::UPLOAD_FAILED => 'The upload to Quelora Cloud stopped: start it again; it continues where'
            . ' it stopped.',
        CloudMigration::CLOUD_IMPORT_REFUSED => 'Quelora Cloud refused the package: export the site\'s data again,'
            . ' then upload it.',
        CloudMigration::CLOUD_IMPORT_FAILED => 'Quelora Cloud could not import the package: upload it again.',
        CloudMigration::CLOUD_NOT_IMPORTED => 'Quelora Cloud did not import part of the package (see the upload\'s'
            . ' report, such as gamification): that data is not in Quelora Cloud after the switch. It stays in the'
            . ' site\'s own tables.',
        CloudMigration::CLOUD_SKIPPED => 'Quelora Cloud skipped documents of the package (see the upload\'s report'
            . ' for the counts and reasons): they are not in Quelora Cloud after the switch. They stay in the site\'s'
            . ' own tables.',
        MigrationRefused::UPLOAD_UNAVAILABLE => 'The upload cannot be queued here.',
        MigrationRefused::DEVELOPMENT_ONLY => 'The manual hand-over is only available on a development site: upload'
            . ' the package instead.',
        CloudMigration::EXPORT_OUTDATED => 'Comments, members or settings changed since the export started. The'
            . ' changes stay in the site\'s own tables and are not in Quelora Cloud: export and upload again to'
            . ' include them.',
        CloudMigration::SITE_KEY_MISSING => 'The connection has no site key: connect with a connection string that'
            . ' carries one (version 2).',
        CloudMigration::CONNECTION_UNTESTED => 'Test the connection to Quelora Cloud.',
        CloudMigration::CONNECTION_TEST_FAILED => 'The last connection test failed: fix the connection and test it'
            . ' again.',
        CloudMigration::CLOUD_DATA_NOT_IMPORTED => 'Comments, members and moderation written in Quelora Cloud since'
            . ' the switch are not on this site: bring the data back from Quelora Cloud first, or the site goes'
            . ' back to its own data as it was at the switch.',
        MigrationRefused::IMPORT_RUNNING => 'An import from Quelora Cloud is writing the site\'s data: wait until it'
            . ' finishes.',
        ModeSwitchFailure::NOT_CONNECTED => 'The site is not connected to Quelora Cloud.',
        ModeSwitchFailure::WIDGET_SECRET_MISSING => 'The connection holds no readable widget secret. Connect again.',
        ModeSwitchFailure::PUBLIC_API_UNKNOWN => 'The connection does not know the Quelora Cloud public API URL.',
        ModeSwitchFailure::CLOUD_SETTINGS => 'Quelora Cloud did not accept the site\'s login and CORS values.',
        ModeSwitchFailure::TENANT_SUSPENDED => 'The site\'s Quelora Cloud account is suspended: pay the outstanding'
            . ' balance in the portal, then test the connection again.',
        ModeSwitchFailure::PRIVACY_UNAVAILABLE => 'Quelora Cloud does not offer the export and erasure of personal'
            . ' data, so WordPress\'s privacy tools could not reach the members\' data held there. A production site'
            . ' cannot switch; a development site may, once this is acknowledged. Test the connection again once'
            . ' the cloud offers them.',
    ];

    /**
     * The text of a code; the code itself when unknown.
     */
    public static function text(string $code): string
    {
        return self::TEXTS[$code] ?? $code;
    }
}
