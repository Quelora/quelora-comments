<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Jobs;

use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_REST_Request;
use WP_User;

/**
 * Who reaches the jobs routes (decision D47, specs/admin-api.md J1–J4): administrators (`manage_options`) only.
 */
final class JobsPermissionsTest extends JobsTestCase
{
    /** Every route, with a valid body. */
    private const ROUTES = [
        ['GET', '/jobs', null],
        ['GET', '/jobs/logs', null],
        ['PATCH', '/jobs/' . ActivityPurgeJob::TYPE, ['enabled' => false]],
        ['POST', '/jobs/' . ActivityPurgeJob::TYPE . '/trigger', null],
    ];

    public function test_an_administrator_reaches_every_route(): void
    {
        $this->logIn('administrator');

        foreach (self::ROUTES as [$method, $path, $body]) {
            $this->assertSame(200, $this->call($method, $path, $body)->get_status(), $method . ' ' . $path);
        }
    }

    public function test_moderators_and_other_roles_are_refused_and_change_nothing(): void
    {
        foreach (['editor', 'moderator', 'author', 'subscriber'] as $role) {
            $user = $this->logIn('moderator' === $role ? 'subscriber' : $role);
            if ('moderator' === $role) {
                // A user given only `moderate_comments`, as the analytics routes allow.
                (new WP_User($user))->add_cap('moderate_comments');
            }
            foreach (self::ROUTES as [$method, $path, $body]) {
                $response = $this->call($method, $path, $body);

                $this->assertSame(403, $response->get_status(), $role . ' ' . $method . ' ' . $path);
                $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $role . ' ' . $path);
            }
        }
        $this->assertFalse(get_option(OptionNames::JOBS));
        $this->assertSame([], $this->queued(ActivityPurgeJob::TYPE));
    }

    public function test_visitors_are_refused(): void
    {
        foreach (self::ROUTES as [$method, $path, $body]) {
            $response = $this->call($method, $path, $body);

            $this->assertSame(401, $response->get_status(), $method . ' ' . $path);
            $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $path);
        }
    }

    public function test_an_administrator_without_the_nonce_is_refused(): void
    {
        $this->logIn('administrator');

        foreach (self::ROUTES as [$method, $path]) {
            $response = rest_do_request(new WP_REST_Request($method, '/quelora/v1/admin' . $path));

            $this->assertSame(403, $response->get_status(), $method . ' ' . $path);
        }
        $this->assertSame([], $this->queued(ActivityPurgeJob::TYPE));
    }
}
