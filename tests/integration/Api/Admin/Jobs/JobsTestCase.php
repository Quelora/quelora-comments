<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Jobs;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * The jobs routes (specs/admin-api.md J1–J4) of the loaded plugin, on an empty queue with every job switched on and
 * the plugin's WP-Cron events in place.
 */
abstract class JobsTestCase extends AdminRoutesTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i', (new TableRegistry($wpdb->prefix))->name(TableRegistry::JOBS)));
        delete_option(OptionNames::JOBS);
        wp_clear_scheduled_hook(JobScheduler::RUN_HOOK);
        wp_clear_scheduled_hook(JobScheduler::PURGE_HOOK);
        wp_schedule_event(time(), JobScheduler::EVERY_MINUTE, JobScheduler::RUN_HOOK);
        wp_schedule_event(time(), 'daily', JobScheduler::PURGE_HOOK);
    }

    /**
     * The stored jobs of a type, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function queued(string $type): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE type = %s ORDER BY _id',
                (new TableRegistry($wpdb->prefix))->name(TableRegistry::JOBS),
                $type
            ),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }
}
