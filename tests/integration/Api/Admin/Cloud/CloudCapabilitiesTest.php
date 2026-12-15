<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Who reaches each admin route (decision D47), in both modes: the same roles are refused with the same answer, and in
 * cloud mode a refused request never reaches the cloud (specs/cloud-mode.md §3.1 item 1).
 */
final class CloudCapabilitiesTest extends CloudModeTestCase
{
    private const ROLES = ['administrator', 'editor', 'author', 'contributor', 'subscriber'];

    public function test_the_capabilities_are_the_same_in_cloud_mode(): void
    {
        $this->assertTheCapabilities('cloud');
    }

    public function test_the_capabilities_are_the_same_in_local_mode(): void
    {
        $this->assertTheCapabilities('local');
    }

    public function test_visitors_are_refused_in_both_modes(): void
    {
        foreach (['cloud', 'local'] as $mode) {
            update_option(OptionNames::MODE, $mode);
            foreach (self::adminRoutes() as [$method, $path]) {
                $this->assertSame(401, $this->call($method, $path)->get_status(), "{$mode}: {$method} {$path}");
            }
        }
        $this->assertSame([], $this->cloud->requests);
    }

    private function assertTheCapabilities(string $mode): void
    {
        update_option(OptionNames::MODE, $mode);
        $routes = self::adminRoutes();
        foreach (self::ROLES as $role) {
            $this->logIn($role);
            foreach ($routes as [$method, $path]) {
                // Disconnecting is covered by CloudConnectionRoutesTest, and would end the test's connection.
                if ('DELETE' === $method && current_user_can(self::capability($path))) {
                    continue;
                }
                $before = count($this->cloud->requests);
                $response = $this->call($method, $path, 'GET' === $method ? null : [], ['cid' => 'local']);
                $label = "{$mode}, {$role}: {$method} {$path}";
                if (current_user_can(self::capability($path))) {
                    $this->assertNotSame('rest_forbidden', $response->get_data()['code'] ?? null, $label);
                    $this->assertNotSame(401, $response->get_status(), $label);
                    continue;
                }
                $this->assertSame([403, 'rest_forbidden'], [
                    $response->get_status(),
                    $response->get_data()['code'] ?? null,
                ], $label);
                $this->assertSame($before, count($this->cloud->requests), "{$label} reaches no cloud.");
            }
        }
    }

    /**
     * The capability of a route by its path (AdminCapability, decision D47).
     */
    private static function capability(string $path): string
    {
        if (str_starts_with($path, '/client/post/') || '/client/upsert-post' === $path) {
            return AdminCapability::POST_SETTINGS;
        }
        // Gamification's routes are site settings (specs/gamification.md §6.1).
        if (str_starts_with($path, '/gamification/')) {
            return AdminCapability::SETTINGS;
        }
        if (str_starts_with($path, '/jobs') || str_starts_with($path, '/cloud/')) {
            return AdminCapability::JOBS;
        }
        // The Usage tab: its measures and the top readers' addresses (stage 10).
        if (str_starts_with($path, '/usage')) {
            return AdminCapability::USAGE;
        }
        $settings = [
            '/client/update-cid',
            '/client/moderation',
            '/client/local/test-toxicity',
            '/client/local/quick-setup',
        ];
        // The Settings tab's own routes: uninstall (task 6.6), access protection (task 6.9),
        // push notifications (task 9.2).
        if (str_starts_with($path, '/settings/')) {
            return AdminCapability::SETTINGS;
        }
        // The setup wizard's import of native comments, with the status screen's capability (task 4.8).
        if ('/native-import' === $path) {
            return AdminCapability::SETTINGS;
        }

        return in_array($path, $settings, true) ? AdminCapability::SETTINGS : AdminCapability::CONTENT;
    }
}
