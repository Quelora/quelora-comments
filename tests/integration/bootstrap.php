<?php

/**
 * Loads the WordPress test suite for integration tests.
 *
 * The suite comes from the wp-phpunit/wp-phpunit Composer package (WP_PHPUNIT__DIR is set by its autoloaded
 * __loaded.php). WordPress core and the database are described by wp-tests-config.php, which reads them from the
 * environment so the same files work in CI and inside wp-env.
 */

declare(strict_types=1);

$quelora_tests_dir = getenv('WP_PHPUNIT__DIR');
if (false === $quelora_tests_dir || '' === $quelora_tests_dir) {
    fwrite(STDERR, "WP_PHPUNIT__DIR is not set: run `composer install` first.\n");
    exit(1);
}

if (false === getenv('WP_PHPUNIT__TESTS_CONFIG')) {
    putenv('WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php');
}

define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname(__DIR__, 2) . '/vendor/yoast/phpunit-polyfills');

require $quelora_tests_dir . '/includes/functions.php';

// Load the plugin the way WordPress does, early enough for its plugins_loaded callback to run.
tests_add_filter(
    'muplugins_loaded',
    static function (): void {
        require dirname(__DIR__, 2) . '/quelora-comments.php';
    }
);

// WordPress's own update checks (`admin_init`, which the Ajax tests run) are not the plugin's requests and would
// reach WordPress.org: they do not run.
tests_add_filter(
    'muplugins_loaded',
    static function (): void {
        remove_action('admin_init', '_maybe_update_core');
        remove_action('admin_init', '_maybe_update_plugins');
        remove_action('admin_init', '_maybe_update_themes');
    }
);

// No test reaches the network. A request that no test answered with `pre_http_request` (tests answer at the default
// priority, before this one) fails as a transport error instead of leaving the machine, and fails the test: the
// WordPress test case reports an "incorrect usage" notice it did not expect. A test that wants the transport error
// answers the request with a WP_Error itself.
tests_add_filter(
    'pre_http_request',
    static function ($preempt, $args, $url) {
        if (false !== $preempt) {
            return $preempt;
        }
        $target = wp_parse_url((string) $url);
        $target = is_array($target) ? $target : [];
        _doing_it_wrong(
            'pre_http_request',
            esc_html(sprintf(
                'Quelora tests: no test answered the request to %s%s; requests never leave the machine.',
                (string) ($target['host'] ?? ''),
                (string) ($target['path'] ?? '')
            )),
            '0.1.0'
        );

        return new WP_Error('http_request_failed', 'Quelora tests: requests are not sent.');
    },
    PHP_INT_MAX,
    3
);

// Quelora Cloud's availability switch (decision D165), open unless a test says otherwise (CloudSwitchHttp).
tests_add_filter(
    'pre_http_request',
    [\Quelora\Comments\Tests\Integration\Cloud\CloudSwitchHttp::class, 'answer'],
    20,
    3
);

// The Akismet plugin as the spam filter sees it, in Akismet's test mode, which adds `is_test` to every check.
require __DIR__ . '/akismet.php';
define('AKISMET_TEST_MODE', true);

require $quelora_tests_dir . '/includes/bootstrap.php';
