<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Settings;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionPrimer;
use WP_UnitTestCase;

/**
 * Covers the priming of the options a request reads that are not autoloaded until saved (docs/performance.md): on a
 * site that never saved them, one query instead of one per option.
 */
final class OptionPrimerTest extends WP_UnitTestCase
{
    public function test_missing_options_are_read_in_one_query_and_remembered(): void
    {
        foreach (OptionPrimer::OPTIONS as $name) {
            delete_option($name);
        }
        $this->forgetOptionCaches();

        $this->assertSame(1, $this->queriesOf(static fn () => (new OptionPrimer())->prime()));
        $this->assertSame(0, $this->queriesOf(static function (): void {
            foreach (OptionPrimer::OPTIONS as $name) {
                get_option($name);
            }
        }), 'Every option read after priming comes from the cache.');
    }

    public function test_saved_options_are_read_as_they_are_stored(): void
    {
        foreach (OptionPrimer::OPTIONS as $name) {
            delete_option($name);
        }
        // Saved without autoloading (as by an older version or another tool): priming loads the value.
        add_option(OptionNames::POST_CONFIG, '{"visibility":"public"}', '', false);
        $this->forgetOptionCaches();

        (new OptionPrimer())->prime();

        $this->assertSame(0, $this->queriesOf(function (): void {
            $this->assertSame('{"visibility":"public"}', get_option(OptionNames::POST_CONFIG));
            $this->assertFalse(get_option(OptionNames::SETTINGS));
        }));
    }

    public function test_nothing_is_read_when_the_job_switches_are_autoloaded(): void
    {
        update_option(OptionNames::JOBS, [], true);
        delete_option(OptionNames::SETTINGS);
        $this->forgetOptionCaches();

        $this->assertSame(0, $this->queriesOf(static fn () => (new OptionPrimer())->prime()));
    }

    /**
     * Forgets what the options cache knows, as at the start of a request without a persistent object cache, and
     * loads the autoloaded options as WordPress does before it loads plugins.
     */
    private function forgetOptionCaches(): void
    {
        foreach (OptionPrimer::OPTIONS as $name) {
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_load_alloptions();
    }

    /**
     * The number of database queries a callback made.
     *
     * @param callable(): mixed $callback
     */
    private function queriesOf(callable $callback): int
    {
        global $wpdb;
        $before = $wpdb->num_queries;
        $callback();

        return $wpdb->num_queries - $before;
    }
}
