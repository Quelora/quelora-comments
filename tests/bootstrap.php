<?php

/**
 * PHPUnit bootstrap shared by both suites.
 *
 * Unit tests run without WordPress. Integration tests need the WordPress test suite, which is loaded only when
 * QUELORA_TESTS_SUITE=integration (set by `composer test:integration`), so that a plain `phpunit` run never tries
 * to reach a database.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

if ('integration' === getenv('QUELORA_TESTS_SUITE')) {
    require __DIR__ . '/integration/bootstrap.php';
} else {
    require __DIR__ . '/unit-support/wordpress-functions.php';
}
