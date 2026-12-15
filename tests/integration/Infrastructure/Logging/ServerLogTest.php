<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Logging;

use Quelora\Comments\Infrastructure\Logging\ServerLog;
use WP_UnitTestCase;

/**
 * The plugin writes to the server's error log only while WP_DEBUG is on, or when the filter says so.
 */
final class ServerLogTest extends WP_UnitTestCase
{
    private string $file = '';

    private string $previous = '';

    public function set_up(): void
    {
        parent::set_up();
        $this->file = (string) wp_tempnam('quelora-log');
        // phpcs:ignore WordPress.PHP.IniSet.Risky -- The test captures the error log in a file of its own.
        $this->previous = (string) ini_set('error_log', $this->file);
    }

    public function tear_down(): void
    {
        // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the test run's error log.
        ini_set('error_log', $this->previous);
        wp_delete_file($this->file);
        parent::tear_down();
    }

    public function test_the_filter_decides_whatever_wp_debug_says(): void
    {
        $write = ServerLog::writer();

        add_filter('quelora_comments_log_errors', '__return_false');
        $write('quelora-test: off');
        $this->assertStringNotContainsString('quelora-test: off', $this->logged());

        remove_filter('quelora_comments_log_errors', '__return_false');
        add_filter('quelora_comments_log_errors', '__return_true');
        $write('quelora-test: on');
        $this->assertStringContainsString('quelora-test: on', $this->logged());
    }

    public function test_without_the_filter_it_follows_wp_debug(): void
    {
        ServerLog::writer()('quelora-test: default');

        $this->assertSame(
            defined('WP_DEBUG') && WP_DEBUG,
            str_contains($this->logged(), 'quelora-test: default')
        );
    }

    private function logged(): string
    {
        clearstatcache();

        return (string) file_get_contents($this->file);
    }
}
