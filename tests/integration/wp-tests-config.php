<?php

/**
 * WordPress test suite configuration, read by wp-phpunit through WP_PHPUNIT__TESTS_CONFIG.
 *
 * Every value comes from the environment so the file never holds credentials:
 * - WP_CORE_DIR: WordPress core directory. Defaults to /var/www/html when it holds a WordPress install (wp-env
 *   containers), otherwise /tmp/wordpress.
 * - WP_DB_NAME, WP_DB_USER, WP_DB_PASSWORD, WP_DB_HOST: test database. The WORDPRESS_DB_* variables that the
 *   official WordPress images (and wp-env) define are used as fallbacks. Like those images, the host defaults to
 *   `mysql` when they are present without WORDPRESS_DB_HOST (wp-env sets the host only for its tests database).
 *
 * The test suite drops and recreates every table with the `wptests_` prefix: point it at a disposable database.
 */

declare(strict_types=1);

/**
 * Returns the first non-empty environment variable among the given names, or the fallback.
 *
 * A closure rather than a named function keeps this file free of declarations (PSR-1 side effects).
 */
$quelora_env = static function (array $names, string $fallback): string {
    foreach ($names as $name) {
        $value = getenv($name);
        if (false !== $value && '' !== $value) {
            return $value;
        }
    }
    return $fallback;
};

$quelora_core_dir = $quelora_env(
    ['WP_CORE_DIR'],
    is_file('/var/www/html/wp-settings.php') ? '/var/www/html' : '/tmp/wordpress'
);

define('ABSPATH', rtrim($quelora_core_dir, '/') . '/');

define('DB_NAME', $quelora_env(['WP_DB_NAME', 'WORDPRESS_DB_NAME'], 'wordpress_test'));
define('DB_USER', $quelora_env(['WP_DB_USER', 'WORDPRESS_DB_USER'], 'root'));
define('DB_PASSWORD', $quelora_env(['WP_DB_PASSWORD', 'WORDPRESS_DB_PASSWORD'], ''));
define(
    'DB_HOST',
    $quelora_env(['WP_DB_HOST', 'WORDPRESS_DB_HOST'], false === getenv('WORDPRESS_DB_NAME') ? '127.0.0.1' : 'mysql')
);
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

// Test-only salts: the test database is disposable and never reachable from a browser.
define('AUTH_KEY', 'quelora-tests-auth-key');
define('SECURE_AUTH_KEY', 'quelora-tests-secure-auth-key');
define('LOGGED_IN_KEY', 'quelora-tests-logged-in-key');
define('NONCE_KEY', 'quelora-tests-nonce-key');
define('AUTH_SALT', 'quelora-tests-auth-salt');
define('SECURE_AUTH_SALT', 'quelora-tests-secure-auth-salt');
define('LOGGED_IN_SALT', 'quelora-tests-logged-in-salt');
define('NONCE_SALT', 'quelora-tests-nonce-salt');

$table_prefix = 'wptests_'; // Read by the test suite.

define('WP_TESTS_DOMAIN', 'example.org');
define('WP_TESTS_EMAIL', 'admin@example.org');
define('WP_TESTS_TITLE', 'Quelora Comments Tests');
define('WP_PHP_BINARY', PHP_BINARY);
define('WPLANG', '');
define('WP_DEBUG', true);
