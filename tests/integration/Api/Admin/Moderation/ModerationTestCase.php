<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Api\Admin\Cloud\CloudAdminDispatch;
use Quelora\Comments\Api\Admin\ModerationRoutes;
use Quelora\Comments\Api\Admin\StatsRoutes;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use Quelora\Comments\Infrastructure\Http\Admin\AdminApi;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRouteRegistrar;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use Quelora\Comments\Tests\Integration\Api\Public\Comments\CommentsTestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * The moderation routes (specs/admin-api.md P6, M1–M6) next to the public API, on the scenario the fixtures were
 * recorded on (PostsTestCase): both APIs are built for each request on the same clock and object cache, so a test
 * sees what a moderator's change does to readers, with and without a persistent cache (decision D70).
 *
 * The admin routes of the plugin the suite loaded are unhooked, as HttpTestCase does for the public ones, and the
 * moderation and statistics controllers are registered instead, built by ModerationRoutes and StatsRoutes as Plugin
 * builds them.
 */
abstract class ModerationTestCase extends CommentsTestCase
{
    /** The pseudo-cid of the fixtures' `{{CID}}`. */
    protected const CID = 'local';

    /** The recorded e-mail addresses of the two fixture users. */
    protected const FIXTURE_EMAIL = 'fixture-user@example.test';
    protected const FIXTURE_EMAIL_2 = 'fixture-user-2@example.test';

    /** admin()'s `$nonce` to send the request without the REST nonce. */
    protected const NO_NONCE = 'none';

    private ?AdminApi $admin = null;

    /** The registrar of $admin, which the unhooking spares. */
    private ?AdminRouteRegistrar $registrar = null;

    /** The administrator the fixtures' `admin` session is. */
    private int $administrator = 0;

    public function set_up(): void
    {
        parent::set_up();
        $this->withoutTheLoadedPluginsAdminRoutes();
        $this->administrator = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user(0);
        // As recorded: the post's description, and the names and e-mail addresses of the two members.
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['description' => 'Synthetic post for contract fixtures.'],
            ['_id' => $this->post->id]
        );
        $profiles = $this->table(TableRegistry::PROFILES);
        $this->db()->update(
            $profiles,
            ['family_name' => 'Renamed', 'email' => self::FIXTURE_EMAIL],
            ['_id' => $this->user1['profile']->id]
        );
        $this->db()->update($profiles, ['email' => self::FIXTURE_EMAIL_2], ['_id' => $this->user2['profile']->id]);
        $this->vars += [
            'CID' => self::CID,
            'POST_ID' => $this->post->id,
            'AUTHOR' => $this->user1['profile']->author,
            'AUTHOR_2' => $this->user2['profile']->author,
        ];
    }

    public function tear_down(): void
    {
        $this->admin?->unregister();
        $this->admin = null;
        parent::tear_down();
    }

    /**
     * Builds both APIs again, as the next HTTP request does.
     */
    protected function newRequest(): void
    {
        parent::newRequest();
        $this->admin?->unregister();
        $access = new AdminAccess();
        // Unexpected exceptions are reported where the public pipeline's are, for the failure messages.
        $this->registrar = new AdminRouteRegistrar(
            $access,
            function (string $line): void {
                $this->reports[] = $line;
            },
            // The plugin's dispatch, with an adapter that must never be built: the tests never reach the cloud.
            fn (AdminRoute $route, WP_REST_Request $request): ?WP_REST_Response => (new CloudAdminDispatch(
                new CloudMode(new WordPressOptionStore()),
                function (): CloudAdminProxy {
                    $this->fail('No test reaches the cloud adapter.');
                }
            ))->answer($route, $request)
        );
        $this->admin = new AdminApi($this->registrar, $access);
        // The test suite runs each test in a transaction it rolls back: never commit it.
        $transaction = new Transaction($this->db(), true);
        $tables = new TableRegistry($this->db()->prefix);
        $routes = new ModerationRoutes(
            $this->db(),
            $tables,
            new WordPressOptionStore(),
            $this->clock,
            $this->backend,
            $transaction,
            ObjectIdGenerator::fromSystem(),
            $this->extensions,
            // As Plugin builds them: the public writes on the same transaction (held comments, stage 11.3).
            $this->publicRoutes($tables, $transaction)
        );
        $stats = new StatsRoutes(
            $this->db(),
            new TableRegistry($this->db()->prefix),
            new WordPressOptionStore(),
            $this->clock
        );
        $extensions = [...$this->settingsControllers(), ...($this->extensions?->adminControllers() ?? [])];
        foreach ([...$routes->controllers(), ...$stats->controllers(), ...$extensions] as $controller) {
            $this->admin->add($controller);
        }
        $this->admin->register();
        $GLOBALS['wp_rest_server'] = null;
    }

    /**
     * The settings controllers of the extensions a test knows, registered on or off (ExtensionRegistry); none here.
     *
     * @return list<AdminController>
     */
    protected function settingsControllers(): array
    {
        return [];
    }

    /**
     * Sends a request to the admin namespace as a user of the role (the administrator by default), with the REST
     * nonce, as the next HTTP request; the user is logged out afterwards. `moderator` is a subscriber given
     * `moderate_comments` alone; `guest` sends the request logged out.
     *
     * @param array<string, string>     $query Query parameters.
     * @param array<string, mixed>|null $body  JSON body.
     * @param string                    $nonce self::NO_NONCE to leave the nonce out.
     */
    protected function admin(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        ?string $role = null,
        string $nonce = ''
    ): WP_REST_Response {
        $this->newRequest();
        wp_set_current_user(null === $role ? $this->administrator : $this->userOf($role));
        $request = new WP_REST_Request($method, AdminAccess::BASE . $path);
        if (self::NO_NONCE !== $nonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        $request->set_query_params($query);
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        try {
            return rest_do_request($request);
        } finally {
            wp_set_current_user(0);
        }
    }

    /**
     * The reports the moderation fixtures were recorded with, made through the public API one second apart: the
     * first member reports COMMENT_ID_2, the second REPLY_ID, the first the second's profile, the second the first's
     * profile. Sets REPORT_ID (the report of COMMENT_ID_2) and PROFILE_REPORT_ID (the first profile report).
     */
    protected function reportScenario(): void
    {
        $user1 = ['Authorization' => 'Bearer ' . $this->user1['token']];
        $user2 = ['Authorization' => 'Bearer ' . $this->user2['token']];
        $comment = '/comments/' . $this->post->entity . '/comment/';
        $reports = [
            [$comment . $this->vars['COMMENT_ID_2'] . '/report', $user1, [
                'reason' => 'spam',
                'observation' => 'Synthetic report observation.',
                'source' => 'community',
            ]],
            [$comment . $this->vars['REPLY_ID'] . '/report', $user2, [
                'reason' => 'other',
                'observation' => '',
                'blockUser' => false,
                'source' => 'community',
            ]],
            ['/profile/' . $this->vars['AUTHOR_2'] . '/report', $user1, [
                'reason' => 'spam',
                'observation' => 'Synthetic member report.',
                'source' => 'chat',
            ]],
            ['/profile/' . $this->vars['AUTHOR'] . '/report', $user2, [
                'reason' => 'offensive',
                'observation' => '',
                'source' => 'chat',
            ]],
        ];
        // One request cycle, so one id generator: its counter orders the ids as the reports were made.
        $this->newRequest();
        foreach ($reports as [$path, $headers, $body]) {
            $this->clock->advance(1000);
            $response = $this->dispatch('POST', $path, $headers, $body);
            $this->assertSame(200, $response->get_status(), $path);
        }
        $this->vars += [
            'REPORT_ID' => $this->reportOf($this->vars['COMMENT_ID_2']),
            'PROFILE_REPORT_ID' => $this->reportOf($this->user2['profile']->id),
        ];
    }

    /**
     * The `_id` of the report about a comment or a profile.
     */
    protected function reportOf(string $targetId): string
    {
        $id = $this->db()->get_var(
            $this->db()->prepare(
                'SELECT _id FROM %i WHERE target_id = %s',
                $this->table(TableRegistry::REPORTS),
                $targetId
            )
        );
        $this->assertIsString($id, 'Report of ' . $targetId);

        return $id;
    }

    /**
     * Whether a profile is banned, as stored.
     */
    protected function isBanned(string $profileId): bool
    {
        return (bool) (int) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT isBanned FROM %i WHERE _id = %s',
                $this->table(TableRegistry::PROFILES),
                $profileId
            )
        );
    }

    /**
     * A new user of the role, or 0 for `guest`.
     */
    private function userOf(string $role): int
    {
        if ('guest' === $role) {
            return 0;
        }
        $user = self::factory()->user->create(['role' => 'moderator' === $role ? 'subscriber' : $role]);
        if ('moderator' === $role) {
            (new WP_User($user))->add_cap('moderate_comments');
        }

        return $user;
    }

    /**
     * Dispatches an admin fixture's request as the recorded `admin` session.
     */
    protected function sendAdmin(string $case): ContractResponse
    {
        $this->newRequest();
        $administrator = $this->administrator;
        $dispatcher = new RestDispatcher([
            'admin' => static function (WP_REST_Request $request) use ($administrator): void {
                wp_set_current_user($administrator);
                $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
            },
        ]);
        try {
            return $dispatcher->dispatch($this->adminFixture($case), $this->vars);
        } finally {
            wp_set_current_user(0);
        }
    }

    /**
     * Asserts that an admin case answers as recorded, after the expected differences were applied to the fixture.
     *
     * @param (callable(Fixture): void)|null $adjust Applies the documented differences to the expected body.
     */
    protected function assertAdminRecorded(string $case, ?callable $adjust = null): ContractResponse
    {
        $fixture = $this->adminFixture($case);
        if (null !== $adjust) {
            $adjust($fixture);
        }
        $response = $this->sendAdmin($case);
        ContractAssert::matches($fixture, $response, self::context());

        return $response;
    }

    /**
     * The literals the normalizer masks in admin bodies.
     *
     * @return array<string, string>
     */
    protected static function context(): array
    {
        return ['CID' => self::CID, 'FIXTURE_EMAIL' => self::FIXTURE_EMAIL, 'FIXTURE_EMAIL_2' => self::FIXTURE_EMAIL_2];
    }

    /**
     * A golden fixture of the admin API, by case name (`client/comments-hide`).
     */
    protected function adminFixture(string $case): Fixture
    {
        return Fixture::fromFile(dirname(__DIR__, 4) . '/contract/fixtures/admin/' . $case . '.json');
    }

    /**
     * Unhooks the admin routes of the plugin the suite loaded: a route registered first answers in place of the one
     * under test. WP_UnitTestCase restores the hooks after the test.
     */
    private function withoutTheLoadedPluginsAdminRoutes(): void
    {
        global $wp_filter;
        if (!isset($wp_filter['rest_api_init'])) {
            return;
        }
        foreach ($wp_filter['rest_api_init']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (
                    is_array($function)
                    && $function[0] instanceof AdminRouteRegistrar
                    && $function[0] !== $this->registrar
                ) {
                    remove_action('rest_api_init', $function, $priority);
                }
            }
        }
    }
}
