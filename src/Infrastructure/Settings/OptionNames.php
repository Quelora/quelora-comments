<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * Names of every option the plugin owns.
 *
 * `quelora_settings` and `quelora_post_config` mirror the cloud client's `config` and `postConfig` trees
 * (specs/data-model.md §11). Options that exist only in the plugin use the `quelora_comments_` prefix so they
 * never mix with those trees or with the options of the older cloud-only plugin (`quelora_client_id`, …). The cloud
 * connection keeps the older plugin's names where it stores the same value (specs/cloud-mode.md §2,
 * specs/widget-integration.md §6.5), so a site that ran that plugin keeps its values.
 */
final class OptionNames
{
    /** Site configuration, the cloud client's `config` tree (JSON). */
    public const SETTINGS = 'quelora_settings';

    /** Site defaults for posts, the cloud client's `postConfig` tree (JSON). Decision D10. */
    public const POST_CONFIG = 'quelora_post_config';

    /**
     * Post types whose posts take comments (list of post type names). Missing: posts and pages (decision D40).
     */
    public const POST_TYPES = 'quelora_comments_post_types';

    /** Last database migration applied (integer; 0 when none exists yet). */
    public const SCHEMA_VERSION = 'quelora_comments_schema_version';

    /** Message of the last failed migration, shown to administrators until a migration succeeds. */
    public const MIGRATION_ERROR = 'quelora_comments_migration_error';

    /** Unix time before which `plugins_loaded` does not retry a failed migration (integer). */
    public const MIGRATION_RETRY_AFTER = 'quelora_comments_migration_retry_after';

    /** Mutex held while migrations run (see OptionLock). */
    public const MIGRATION_LOCK = 'quelora_comments_migration_lock';

    /** Plugin version that last ran its upgrade routines (string; PostBackfill). */
    public const PLUGIN_VERSION = 'quelora_comments_version';

    /**
     * Signing secret of user tokens in local mode, encrypted (SecretCipher). Named with the plugin prefix rather than
     * the `quelora_local_jwt_secret` of specs/widget-integration.md §7.2, like every option only the plugin uses.
     */
    public const JWT_SECRET = 'quelora_comments_jwt_secret';

    /**
     * The site's tenant id (`QU-XXXXXXXX-XXXXX`), which the widget sends as `X-Client-Id` (ClientId, decision D72).
     * Named as in specs/widget-integration.md §5.4, where the older cloud-only plugin also stores it; not deleted on
     * uninstall for that reason: the site keeps one identity across the two plugins and the cloud.
     */
    public const CLIENT_ID = 'quelora_client_id';

    /**
     * The site's label in the settings screens, the cloud client's `description` (SiteDescription). Missing: the
     * WordPress site title.
     */
    public const DESCRIPTION = 'quelora_comments_description';

    /**
     * Tokens the language model providers used, per UTC day, provider, model and task (TokenUsage), for the
     * moderation analytics. Not autoloaded.
     */
    public const TOKEN_USAGE = 'quelora_comments_token_usage';

    /**
     * Which background jobs of the jobs screen are switched off (JobSwitches): `{"<job key>": {"enabled": false}}`.
     * Autoloaded: the schedule check on `init` reads it (JobScheduler::schedule()).
     */
    public const JOBS = 'quelora_comments_jobs';

    /**
     * Present while the site waits for its first run of the setup wizard (SetupState): added when the plugin creates
     * the schema of a site that never had it, deleted when the wizard saves. Not autoloaded: only the admin app's
     * page reads it.
     */
    public const SETUP_PENDING = 'quelora_comments_setup_pending';

    /**
     * The site's mode (specs/cloud-mode.md §1.1): `local`, `migrating` or `cloud`; missing means `local`. Autoloaded:
     * every request reads it.
     */
    public const MODE = 'quelora_comments_mode';

    /** Quelora Cloud's dashboard API base URL (the older cloud-only plugin's name). Not autoloaded. */
    public const CLOUD_DASHBOARD_API_URL = 'quelora_dashboard_api_url';

    /**
     * Quelora Cloud's public API base URL (the older cloud-only plugin's name), the widget's `apiUrl` in cloud mode.
     * Autoloaded: page views read it in cloud mode.
     */
    public const CLOUD_API_URL = 'quelora_api_url';

    /**
     * The cloud widget secret (`Client.config.login.jwtSecret`), encrypted with SecretCipher (the older cloud-only
     * plugin's name; that plugin stored it in plain text, which is encrypted on first read). Not autoloaded.
     */
    public const CLOUD_WIDGET_SECRET = 'quelora_sso_secret_key';

    /** The cloud site key, `{"keyId": "...", "secret": "<cipher>"}` (JSON). Not autoloaded. */
    public const CLOUD_KEY = 'quelora_comments_cloud_key';

    /**
     * The last cloud call, the last connection test and the cloud's capabilities (JSON; no body, no secret). Not
     * autoloaded.
     */
    public const CLOUD_STATUS = 'quelora_comments_cloud_status';

    /**
     * Development overrides of the cloud connection, `{dashboardApiUrl, publicApiUrl, allowIntegrationJwt}` (JSON),
     * honoured only on a `local` or `development` environment. Not autoloaded.
     */
    public const CLOUD_DEV = 'quelora_comments_cloud_dev';

    /**
     * Eight hexadecimal characters, replaced at each mode switch and each save of the cloud settings: the last part of
     * the widget's `configVersion` in cloud mode (CloudConfigVersion). Autoloaded: page views read it in cloud mode.
     */
    public const CLOUD_CONFIG_VERSION = 'quelora_comments_cloud_config_version';

    /**
     * The extensions an administrator turned on or off (ExtensionRegistry): `{"<extension id>": {"enabled": bool}}`.
     * An extension that was never turned on has no entry. Autoloaded: every request reads it once an extension is
     * known.
     */
    public const EXTENSIONS = 'quelora_comments_extensions';

    /**
     * Why the cloud sync jobs are paused, `{"at": <unix time>, "code": "...", "cloudCode": "..."|null}` (JSON): the
     * cloud refused the site's credentials (CloudSyncPause). Missing while the jobs run. Not autoloaded.
     */
    public const CLOUD_SYNC_PAUSED = 'quelora_comments_cloud_sync_paused';

    /**
     * The acceptance of Quelora Cloud's Terms of Service and Privacy Policy (CloudTerms, decision D149),
     * `{"termsVersion", "privacyVersion", "acceptedAt": <unix time>, "userId"}` (JSON). Missing until an
     * administrator accepts them. Not autoloaded: the Cloud tab's routes, WP-CLI and the cloud jobs read it.
     */
    public const CLOUD_TERMS = 'quelora_comments_cloud_terms';

    /**
     * Eight hexadecimal characters in the names of the SEO snapshots of cloud mode (CloudThreadSnapshots): a new value
     * forgets every snapshot. Created with the first snapshot. Autoloaded: page views read it in cloud mode.
     */
    public const CLOUD_SEO_GENERATION = 'quelora_comments_cloud_seo_generation';

    /**
     * The current export to Quelora Cloud (ExportRunStore, specs/migration-format.md "Export"): its step, what each
     * collection's file holds so far and the finished package. Not autoloaded: only the export's routes and jobs read
     * it.
     */
    public const EXPORT = 'quelora_comments_export';

    /**
     * The move to Quelora Cloud and back (MigrationStore, specs/cloud-mode.md §6.5): when it started, its export and
     * the fingerprint of the community data when the export started, the hand-over, the switch and the return. Not
     * autoloaded: only the Cloud tab's routes and WP-CLI read it.
     */
    public const CLOUD_MIGRATION = 'quelora_comments_cloud_migration';

    /**
     * The current import from Quelora Cloud (ImportRunStore, specs/migration-format.md "Import"): the upload, the
     * checked manifest, the step and the import report. Not autoloaded: only the import's routes, jobs and the
     * migration's switch back read it.
     */
    public const IMPORT = 'quelora_comments_import';

    /** Opt-in: when truthy, uninstalling the plugin deletes its tables and options. */
    public const DELETE_DATA_ON_UNINSTALL = 'quelora_comments_delete_data_on_uninstall';

    /**
     * The public API's access controls (decision D140): the block list and the read limits (AccessSettings).
     * Autoloaded once saved: every public request reads it.
     */
    public const ACCESS = 'quelora_comments_access';

    /**
     * Web Push (decision D141): whether it is on, the VAPID public key and when it was made (JSON). Autoloaded: every
     * page and `/config` read it.
     */
    public const PUSH = 'quelora_comments_push';

    /** The VAPID private key, encrypted like every other secret. Not autoloaded: only sending reads it. */
    public const PUSH_PRIVATE_KEY = 'quelora_comments_push_private_key';

    /**
     * The branding of the notification e-mails (EmailBranding, decision D155): the brand color and whether the header
     * shows the site's logo. Missing: the original template. Not autoloaded: only the e-mail job and the settings read
     * it.
     */
    public const EMAIL = 'quelora_comments_email';

    /**
     * The site verification tokens (SiteVerification, decision D156): the one an administrator pasted, with the time it
     * was saved, and the one the cloud relayed, with its expiry. Exists only while it holds a live token, autoloaded
     * then: the front page reads it from the autoloaded options, so a site without a token pays no query for it.
     */
    public const SITE_VERIFICATION = 'quelora_comments_site_verification';

    /**
     * Every option the plugin owns, for uninstall: the cloud connection's options included, `quelora_client_id` not.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::SETTINGS,
            self::POST_CONFIG,
            self::POST_TYPES,
            self::SCHEMA_VERSION,
            self::MIGRATION_ERROR,
            self::MIGRATION_RETRY_AFTER,
            self::MIGRATION_LOCK,
            self::PLUGIN_VERSION,
            self::JWT_SECRET,
            self::DESCRIPTION,
            self::TOKEN_USAGE,
            self::JOBS,
            self::SETUP_PENDING,
            self::MODE,
            self::CLOUD_DASHBOARD_API_URL,
            self::CLOUD_API_URL,
            self::CLOUD_WIDGET_SECRET,
            self::CLOUD_KEY,
            self::EXPORT,
            self::CLOUD_MIGRATION,
            self::IMPORT,
            self::CLOUD_STATUS,
            self::CLOUD_DEV,
            self::CLOUD_CONFIG_VERSION,
            self::EXTENSIONS,
            self::CLOUD_SYNC_PAUSED,
            self::CLOUD_TERMS,
            self::CLOUD_SEO_GENERATION,
            self::DELETE_DATA_ON_UNINSTALL,
            self::ACCESS,
            self::PUSH,
            self::PUSH_PRIVATE_KEY,
            self::EMAIL,
            self::SITE_VERIFICATION,
        ];
    }

    /**
     * The schema version of an extension's own migrations (integer), apart from the plugin's. Autoloaded: read on
     * every request while the extension is on.
     *
     * @param string $extension The extension id.
     */
    public static function extensionSchema(string $extension): string
    {
        return 'quelora_comments_ext_' . $extension . '_schema';
    }

    /**
     * Unix time before which a request does not retry an extension's failed migration (integer); deleted once its
     * migrations pass. Read only while the extension's schema is behind.
     *
     * @param string $extension The extension id.
     */
    public static function extensionRetryAfter(string $extension): string
    {
        return 'quelora_comments_ext_' . $extension . '_retry_after';
    }

    /**
     * The mutex held while an extension's migrations run (see OptionLock).
     *
     * @param string $extension The extension id.
     */
    public static function extensionLock(string $extension): string
    {
        return 'quelora_comments_ext_' . $extension . '_lock';
    }
}
