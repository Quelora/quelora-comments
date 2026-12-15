<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Closure;
use Quelora\Comments\Cloud\Sync\CloudSyncHooks;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\Cloud\CloudModeTestCase;
use ReflectionFunction;

/**
 * The plugin loaded in cloud mode (stage 5.4), connected to the mock cloud: the callbacks of the plugin the suite
 * loaded in local mode are taken off every hook (WP_UnitTestCase restores the hooks after each test), and a plugin
 * built in cloud mode registers its own, as a request of a site in cloud mode does.
 */
abstract class CloudSyncTestCase extends CloudModeTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        self::loadPlugin();
        $this->cloud->requests = [];
    }

    /**
     * Replaces the loaded plugin's callbacks with those of a plugin built in the current mode.
     */
    protected static function loadPlugin(): void
    {
        global $wp_filter, $wpdb;
        foreach ($wp_filter as $hook => $callbacks) {
            foreach ($callbacks->callbacks as $priority => $registered) {
                foreach ($registered as $callback) {
                    if (self::isPlugins($callback['function'])) {
                        remove_filter((string) $hook, $callback['function'], (int) $priority);
                    }
                }
            }
        }
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->register();
        // The admin routes are registered again, by the new plugin, on the next request.
        $GLOBALS['wp_rest_server'] = null;
    }

    /**
     * Ends the request: the `shutdown` callback of the cloud hooks queues what the request collected.
     */
    protected static function endRequest(): void
    {
        $hooks = self::cloudHooks();
        if (null !== $hooks) {
            $hooks->flush();
        }
    }

    /**
     * Runs the job queue, as WP-Cron does every minute.
     */
    protected static function runQueue(): void
    {
        do_action(JobScheduler::RUN_HOOK);
    }

    /**
     * The registered cloud hooks, or null when none are.
     */
    protected static function cloudHooks(): ?CloudSyncHooks
    {
        global $wp_filter;
        foreach ($wp_filter['shutdown']->callbacks ?? [] as $registered) {
            foreach ($registered as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof CloudSyncHooks) {
                    return $function[0];
                }
            }
        }

        return null;
    }

    /**
     * Jobs of a type and status, with their payloads and attempts.
     *
     * @return list<array{payload: array<mixed>, attempts: int, run_after: string, last_error: string|null}>
     */
    protected static function jobsOf(string $type, string $status = 'pending'): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's read of the plugin's own queue.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT payload, attempts, run_after, last_error FROM %i WHERE type = %s AND status = %s ORDER BY _id',
            $wpdb->prefix . 'quelora_jobs',
            $type,
            $status
        ), ARRAY_A);

        return array_map(static fn (array $row): array => [
            'payload' => (array) json_decode((string) $row['payload'], true),
            'attempts' => (int) $row['attempts'],
            'run_after' => (string) $row['run_after'],
            'last_error' => null === $row['last_error'] ? null : (string) $row['last_error'],
        ], $rows);
    }

    /**
     * The entity of a WordPress post.
     */
    protected static function entity(int $postId): string
    {
        return substr(hash('sha256', 'post-' . $postId), 0, 24);
    }

    /**
     * Deletes a WordPress account: on multisite `wp_delete_user()` only removes the member from the site.
     */
    protected static function deleteAccount(int $userId): void
    {
        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($userId);

            return;
        }
        wp_delete_user($userId);
    }

    /**
     * Whether a callback belongs to the plugin (not to the tests' doubles).
     */
    private static function isPlugins(mixed $function): bool
    {
        $class = null;
        if (is_array($function) && is_object($function[0])) {
            $class = get_class($function[0]);
        } elseif ($function instanceof Closure) {
            $class = (new ReflectionFunction($function))->getClosureScopeClass()?->getName();
        }

        return null !== $class && str_starts_with($class, 'Quelora\\Comments\\')
            && !str_starts_with($class, 'Quelora\\Comments\\Tests\\');
    }
}
