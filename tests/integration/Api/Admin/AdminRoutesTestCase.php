<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin;

use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Calls the admin API of the plugin the test suite loaded (Plugin::create() wires its controllers), as a user of a
 * given role with the REST nonce.
 */
abstract class AdminRoutesTestCase extends WP_UnitTestCase
{
    /** Values of the fixtures' `{{NAME}}` placeholders, and of the normalizer's CID. */
    protected const CID = 'local';

    public function set_up(): void
    {
        parent::set_up();
        // Routes are registered again on the next request, by the plugin's own rest_api_init callback.
        $GLOBALS['wp_rest_server'] = null;
    }

    public function tear_down(): void
    {
        $GLOBALS['wp_rest_server'] = null;
        parent::tear_down();
    }

    /**
     * Logs in a new user of the role.
     */
    protected function logIn(string $role): int
    {
        $id = self::factory()->user->create(['role' => $role]);
        wp_set_current_user($id);

        return $id;
    }

    /**
     * Accepts Quelora Cloud's terms (decision D149) through `POST /cloud/terms`, as a new administrator; the current
     * user stays the current user.
     */
    protected function acceptCloudTerms(): void
    {
        $previous = get_current_user_id();
        $this->logIn('administrator');
        $accepted = $this->call('POST', '/cloud/terms', [
            'termsVersion' => CloudLegal::TERMS_VERSION,
            'privacyVersion' => CloudLegal::PRIVACY_VERSION,
        ]);
        $this->assertSame(200, $accepted->get_status(), 'An administrator accepts the cloud\'s terms.');
        wp_set_current_user($previous);
    }

    /**
     * Sends a request to the admin namespace as the current user, with the REST nonce.
     *
     * @param string                    $method HTTP method.
     * @param string                    $path   Path under `/quelora/v1/admin`.
     * @param array<string, mixed>|null $body   JSON body.
     * @param array<string, string>     $query  Query parameters.
     */
    protected function call(string $method, string $path, ?array $body = null, array $query = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/quelora/v1/admin' . $path);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_query_params($query);
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    }

    /**
     * The decoded JSON body of a response, as the browser receives it.
     *
     * @return array<string, mixed>
     */
    protected function body(WP_REST_Response $response): array
    {
        $json = (string) wp_json_encode(rest_get_server()->response_to_data($response, false));

        return (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A golden fixture of the admin API, by case name (`client/update-cid`).
     */
    protected function fixture(string $case): Fixture
    {
        return Fixture::fromFile(dirname(__DIR__, 3) . '/contract/fixtures/admin/' . $case . '.json');
    }

    /**
     * The dispatcher of the fixtures' `admin` session: an administrator with the REST nonce.
     */
    protected function dispatcher(): RestDispatcher
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);

        return new RestDispatcher([
            'admin' => static function (WP_REST_Request $request) use ($admin): void {
                wp_set_current_user($admin);
                $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
            },
        ]);
    }
}
