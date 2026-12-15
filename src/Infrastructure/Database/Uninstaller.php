<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Cloud\Sync\CloudPostVisibility;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Site\SecretFields;
use wpdb;

/**
 * Removes the plugin's credentials from one site on every uninstall, and its data only when the administrator opted
 * in.
 *
 * Uninstalling without the opt-in keeps every table and option, so reinstalling restores the comments
 * (docs/conventions.md: "uninstall.php deletes tables and options only if the admin enabled it"), except the
 * credentials (forgetCredentials()): the cloud connection's site key and widget secret, the token signing secret and
 * the encrypted service keys of the settings. A deleted plugin should leave no key behind; after reinstalling, the
 * site connects again with its connection string and the keys are entered again (a site in cloud mode stays in it,
 * its data being in the cloud).
 * `quelora_client_id` is never touched: the site keeps one identity across reinstalls, the older cloud-only plugin and
 * the cloud. The cloud connection's options are deleted, the older plugin's names among them, since they hold the
 * same values (specs/cloud-mode.md §2). The extensions remove their own data first (ExtensionRegistry::uninstall()).
 */
final class Uninstaller
{
    /**
     * The options deleted on every uninstall: the cloud site key, the widget secret, the token signing secret, and
     * Web Push's VAPID keys with its switch (the subscriptions made with them go too: forgetCredentials()).
     */
    public const CREDENTIALS = [
        OptionNames::CLOUD_KEY,
        OptionNames::CLOUD_WIDGET_SECRET,
        OptionNames::JWT_SECRET,
        OptionNames::PUSH_PRIVATE_KEY,
        OptionNames::PUSH,
    ];

    /**
     * @param OptionStore   $options The current site's options.
     * @param wpdb          $db      Database access, for dropping tables.
     * @param TableRegistry $tables  The plugin's tables for the current site.
     * @param ExtensionRegistry|null $extensions The extensions, whose data goes too; null for none.
     */
    public function __construct(
        private OptionStore $options,
        private wpdb $db,
        private TableRegistry $tables,
        private ?ExtensionRegistry $extensions = null
    ) {
    }

    /**
     * Whether the administrator enabled "Delete all data on uninstall".
     */
    public function optedIn(): bool
    {
        return self::optedInBy($this->options->get(OptionNames::DELETE_DATA_ON_UNINSTALL, false));
    }

    /**
     * Whether a stored value of the opt-in option turns it on (`1`, `true`, `on`, `yes`; the Settings tab stores
     * `1` or `0`).
     */
    public static function optedInBy(mixed $value): bool
    {
        return is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Deletes the credentials of the current site, then its tables and options when opted in.
     *
     * @return bool True when data was deleted, false when the opt-in is off and only the credentials went.
     */
    public function uninstall(): bool
    {
        $this->forgetCredentials();
        if (!$this->optedIn()) {
            return false;
        }

        // Before the plugin's tables and options: an extension's data may refer to them, and the registry reads its
        // switches from them.
        $this->extensions?->uninstall();

        $wpdb = $this->db;
        foreach ($this->tables->all() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- dropping the plugin's own tables on opted-in uninstall.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        }

        // The cloud profile sync state of every user (users are shared on a network: another site in cloud mode then
        // syncs its users once more, which the cloud's upsert absorbs).
        delete_metadata('user', 0, CloudProfileSync::META, '', true);
        // Members' social accounts and website on this site (a user option, stage 11.4).
        delete_metadata('user', 0, $wpdb->get_blog_prefix() . SocialAccountStore::OPTION, '', true);
        // What each user dismissed or saw in the admin app's notice slot on this site (task 5.9).
        UserNotices::forgetAll($wpdb->get_blog_prefix());
        // The posts WordPress sent to the cloud's trash (cloud mode).
        delete_metadata('post', 0, CloudPostVisibility::META, '', true);
        // The SEO snapshots of cloud mode kept in the options table; with a persistent object cache they expire there.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- deleting the plugin's own transients on opted-in uninstall.
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
            $wpdb->options,
            $wpdb->esc_like('_transient_' . CloudThreadSnapshots::PREFIX) . '%',
            $wpdb->esc_like('_transient_timeout_' . CloudThreadSnapshots::PREFIX) . '%'
        ));

        // The opt-in itself is deleted last, so an interrupted run can be repeated.
        foreach (OptionNames::all() as $name) {
            if (OptionNames::DELETE_DATA_ON_UNINSTALL !== $name) {
                $this->options->delete($name);
            }
        }
        $this->options->delete(OptionNames::DELETE_DATA_ON_UNINSTALL);

        return true;
    }

    /**
     * Deletes the options that hold secrets and every `<key>Cipher` of the site settings, whatever the opt-in.
     */
    public function forgetCredentials(): void
    {
        foreach (self::CREDENTIALS as $name) {
            $this->options->delete($name);
        }
        // Browsers' push subscriptions work only with the VAPID keys just deleted, as after a rotation: after a
        // reinstall push starts off, new keys are made when it is turned on and members subscribe again.
        $wpdb = $this->db;
        $subscriptions = $this->tables->name(TableRegistry::PUSH_SUBSCRIPTIONS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- whether the plugin's own table exists, at uninstall.
        if ($subscriptions === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($subscriptions)))) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- emptying the plugin's own table at uninstall.
            $wpdb->query($wpdb->prepare('DELETE FROM %i', $subscriptions));
        }
        $settings = new JsonOption($this->options, OptionNames::SETTINGS);
        $tree = $settings->read();
        $without = self::withoutCiphers($tree);
        if ($without !== $tree) {
            $settings->write($without);
        }
    }

    /**
     * A settings tree without its ciphers, at any depth (SecretFields).
     *
     * @param array<mixed> $tree
     * @return array<mixed>
     */
    private static function withoutCiphers(array $tree): array
    {
        foreach ($tree as $key => $value) {
            if (is_string($key) && str_ends_with($key, SecretFields::CIPHER_SUFFIX)) {
                unset($tree[$key]);
            } elseif (is_array($value)) {
                $tree[$key] = self::withoutCiphers($value);
            }
        }

        return $tree;
    }
}
