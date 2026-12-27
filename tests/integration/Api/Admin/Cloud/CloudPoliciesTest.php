<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Every admin route of the loaded plugin has a cloud policy (specs/cloud-mode.md §3.1 item 2, §3.2): in cloud mode
 * none answers "Not available in cloud mode", and in local mode none calls the cloud, even with a saved connection.
 * A route added without a policy fails here; AdminApiTest shows what such a route answers.
 */
final class CloudPoliciesTest extends CloudModeTestCase
{
    /**
     * The admin routes of specs/admin-api.md §1, the cloud connection (with the acceptance of the cloud's terms,
     * decision D149, and the check of its availability an administrator asks for, decision D165), export, migration
     * (with the upload to the cloud, decision D158) and import routes (with the download from the cloud), and
     * gamification's settings routes, which exist while it is off (specs/gamification.md §6.2), and the notices
     * routes of the app shell ("What's new", dismissals), the uninstall switch (GET and PUT, local), the access
     * settings (read limits and block list, four local routes), the Usage tab (measures and top readers, two local
     * routes), the Push section (GET, PUT, rotate, test, and the key file's export and import, local; decisions D141,
     * D153), clearing a member's profile links (local; decision D145), the comments held for approval (approve, queue
     * and recording, local; stage 11.3), the E-mail notifications section (GET, PUT, preview and test, local;
     * decision D155), the site verification token (GET, PUT and DELETE, local; decision D156), the setup wizard's
     * import of native comments (GET and POST, local; task 4.8) and whether WordPress's AI Client can answer the AI
     * moderation (GET, local; WordPress.org review of 2026-12-27).
     */
    private const ROUTE_COUNT = 84;

    public function test_every_admin_route_has_a_cloud_policy(): void
    {
        $this->logIn('administrator');
        $routes = self::adminRoutes();

        $this->assertCount(self::ROUTE_COUNT, $routes);
        foreach ($routes as [$method, $path]) {
            $response = $this->call($method, $path, 'GET' === $method ? null : [], ['cid' => 'local']);
            $this->assertNotSame(501, $response->get_status(), "{$method} {$path} has no cloud policy.");
            $this->assertNotSame(
                CloudAdminProxy::NOT_AVAILABLE,
                $response->get_data()['error'] ?? null,
                "{$method} {$path} has no cloud policy."
            );
            $this->assertNoSecret($response);
        }
        $this->assertNotSame([], $this->cloud->requests, 'Cloud mode calls the cloud.');
    }

    public function test_local_mode_never_calls_the_cloud(): void
    {
        update_option(OptionNames::MODE, 'local');
        $this->logIn('administrator');

        foreach (self::adminRoutes() as [$method, $path]) {
            // The connection routes call the cloud on an administrator's request (stage 5.1), in any mode.
            if (str_starts_with($path, '/cloud/')) {
                continue;
            }
            $response = $this->call($method, $path, 'GET' === $method ? null : [], ['cid' => 'local']);
            $this->assertNotContains($response->get_status(), [501, 502, 503], "{$method} {$path}");
        }
        $this->assertSame([], $this->cloud->requests, 'Local mode sends nothing to the cloud.');
    }

    public function test_migrating_mode_answers_locally(): void
    {
        update_option(OptionNames::MODE, 'migrating');
        $this->logIn('administrator');

        $clients = $this->call('GET', '/user/clients');

        $this->assertSame(200, $clients->get_status());
        $this->assertSame([], $this->cloud->requests);
    }
}
