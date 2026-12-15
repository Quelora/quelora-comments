<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration;

use WP_UnitTestCase;

/**
 * Proves the integration suite boots WordPress against a working database, and keeps every request on the machine.
 */
final class ToolingSmokeTest extends WP_UnitTestCase
{
    /**
     * WordPress is loaded and can read and write through $wpdb.
     */
    public function test_wordpress_and_database_are_available(): void
    {
        global $wpdb;

        $this->assertTrue(function_exists('add_action'));
        $this->assertTrue(update_option('quelora_tooling_smoke', 'ok'));
        $this->assertSame('ok', get_option('quelora_tooling_smoke'));
        $this->assertNotEmpty($wpdb->db_version());
    }

    /**
     * A request no test answered fails as a transport error, and the test case is told (the bootstrap's guard): a test
     * that does not expect it fails.
     */
    public function test_a_request_no_test_answered_never_leaves_the_machine(): void
    {
        $this->setExpectedIncorrectUsage('pre_http_request');

        $response = wp_remote_post('https://provider.example.test/v1/check', ['body' => 'text=synthetic']);

        $this->assertWPError($response);
        $this->assertSame('http_request_failed', $response->get_error_code());
    }
}
