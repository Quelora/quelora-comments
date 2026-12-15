<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Contract;

use PHPUnit\Framework\ExpectationFailedException;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Proves the contract harness end to end on test-only routes: a matching response passes, a renamed field fails
 * with a diff that names it.
 */
final class HarnessTest extends WP_UnitTestCase
{
    private const COMMENT_ID = '65f0a1b2c3d4e5f6a7b8c9d0';
    private const RUN = '1700000000000';

    private int $userId = 0;

    public function set_up(): void
    {
        parent::set_up();
        $this->userId = self::factory()->user->create(['role' => 'subscriber']);
        add_action('rest_api_init', [$this, 'registerDummyRoutes']);
        // Rebuild the REST server so rest_api_init runs again with the dummy routes.
        $GLOBALS['wp_rest_server'] = null;
    }

    public function tear_down(): void
    {
        remove_action('rest_api_init', [$this, 'registerDummyRoutes']);
        $GLOBALS['wp_rest_server'] = null;
        parent::tear_down();
    }

    /**
     * Test-only routes shaped like Quelora responses (synthetic data).
     */
    public function registerDummyRoutes(): void
    {
        register_rest_route('quelora/v1', '/contract-test/comments/(?P<id>[0-9a-f]{24})', [
            'methods' => WP_REST_Server::READABLE,
            // Test-only route on the test site; real public routes apply rate limiting here.
            'permission_callback' => static fn (): bool => true,
            'callback' => static function (WP_REST_Request $request): WP_REST_Response {
                return new WP_REST_Response([
                    'comment' => [
                        '_id' => $request->get_param('id'),
                        'parent' => null,
                        'author' => hash('sha256', 'synthetic-user'),
                        'text' => 'Synthetic comment',
                        'created_at' => gmdate('Y-m-d\TH:i:s.000\Z'),
                        'likes' => 0,
                        'replies' => [],
                        'meta' => new \stdClass(),
                    ],
                    'lang' => $request->get_param('lang'),
                ], 200);
            },
        ]);
        register_rest_route('quelora/v1', '/contract-test/echo-query', [
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => static fn (): bool => true,
            'callback' => static fn (WP_REST_Request $request): WP_REST_Response
                => new WP_REST_Response(['query' => $request->get_query_params()], 200),
        ]);
        register_rest_route('quelora/v1', '/contract-test/comments/(?P<id>[0-9a-f]{24})/reply', [
            'methods' => WP_REST_Server::CREATABLE,
            'permission_callback' => static fn (): bool => is_user_logged_in(),
            'callback' => static function (WP_REST_Request $request): WP_REST_Response {
                $json = $request->get_json_params();
                return new WP_REST_Response([
                    'message' => 'Reply added.',
                    'reply' => [
                        '_id' => '65f0a1b2c3d4e5f6a7b8c9d1',
                        'parent' => $request->get_param('id'),
                        'text' => is_array($json) ? (string) ($json['text'] ?? '') : '',
                    ],
                ], 201);
            },
        ]);
    }

    public function test_query_values_are_sent_as_the_recorder_sends_them(): void
    {
        $fixture = $this->fixture('dummy-query');

        ContractAssert::matches($fixture, $this->dispatcher()->dispatch($fixture));
    }

    public function test_tokens_go_through_wordpress_authentication_as_over_http(): void
    {
        $userId = $this->userId;
        $determine = static function ($current) use ($userId) {
            return 'Bearer synthetic-valid' === self::authorizationHeader() ? $userId : $current;
        };
        $reject = static function ($result) {
            return 'Bearer synthetic-expired' === self::authorizationHeader()
                ? new WP_Error('quelora_token_expired', 'Synthetic expired token.', ['status' => 401])
                : $result;
        };
        add_filter('determine_current_user', $determine, 30);
        add_filter('rest_authentication_errors', $reject);
        $fixture = $this->fixture('dummy-reply');

        try {
            $valid = $this->tokenDispatcher('synthetic-valid')->dispatch($fixture, $this->variables());
            ContractAssert::matches($fixture, $valid, $this->context());

            $expired = $this->tokenDispatcher('synthetic-expired')->dispatch($fixture, $this->variables());
            $this->assertSame(401, $expired->status);
            $this->assertSame('quelora_token_expired', $expired->body->code ?? null);
            $this->assertSame('', self::authorizationHeader(), 'Request headers do not leak into later tests.');
        } finally {
            remove_filter('determine_current_user', $determine, 30);
            remove_filter('rest_authentication_errors', $reject);
        }
    }

    public function test_matching_responses_pass(): void
    {
        foreach (['dummy-comment', 'dummy-reply'] as $name) {
            $fixture = $this->fixture($name);
            $response = $this->dispatcher()->dispatch($fixture, $this->variables());
            ContractAssert::matches($fixture, $response, $this->context());
        }
    }

    public function test_missing_authentication_changes_the_status(): void
    {
        $fixture = $this->fixture('dummy-reply');
        $response = (new RestDispatcher(['user' => static function (): void {
        }]))->dispatch($fixture, $this->variables());

        $this->assertContains('status: expected 201, got 401', ContractAssert::differences($fixture, $response));
    }

    public function test_a_renamed_field_fails_with_a_diff_naming_it(): void
    {
        add_filter('rest_post_dispatch', [$this, 'renameAuthorField']);
        $fixture = $this->fixture('dummy-comment');

        try {
            ContractAssert::matches($fixture, $this->dispatcher()->dispatch($fixture, $this->variables()));
            $this->fail('The renamed field was not detected.');
        } catch (ExpectationFailedException $failure) {
            $message = $failure->getMessage();
            $this->assertStringContainsString('Response does not match fixture harness/dummy-comment', $message);
            $this->assertStringContainsString('body.comment.author: missing (expected "<hex:1>")', $message);
            $this->assertStringContainsString('body.comment.authorId: unexpected (got "<hex:1>")', $message);
        } finally {
            remove_filter('rest_post_dispatch', [$this, 'renameAuthorField']);
        }
    }

    /**
     * Simulates a regression: the plugin renames `author` to `authorId`.
     */
    public function renameAuthorField(WP_REST_Response $response): WP_REST_Response
    {
        $data = $response->get_data();
        if (is_array($data) && isset($data['comment']['author'])) {
            $data['comment']['authorId'] = $data['comment']['author'];
            unset($data['comment']['author']);
            $response->set_data($data);
        }
        return $response;
    }

    private function dispatcher(): RestDispatcher
    {
        return new RestDispatcher([
            'user' => function (): void {
                wp_set_current_user($this->userId);
            },
        ]);
    }

    /**
     * The Authorization header of the request being served, as an authentication filter reads it.
     */
    private static function authorizationHeader(): string
    {
        return isset($_SERVER['HTTP_AUTHORIZATION'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']))
            : '';
    }

    /**
     * Authenticates "user" fixtures with a bearer token, as the widget does, instead of logging a user in.
     */
    private function tokenDispatcher(string $token): RestDispatcher
    {
        return new RestDispatcher([
            'user' => static function (WP_REST_Request $request) use ($token): void {
                $request->set_header('Authorization', "Bearer {$token}");
            },
        ]);
    }

    private function fixture(string $name): Fixture
    {
        return Fixture::fromFile(__DIR__ . "/fixtures/{$name}.json");
    }

    /**
     * @return array<string, string>
     */
    private function variables(): array
    {
        return ['COMMENT_ID' => self::COMMENT_ID, 'RUN' => self::RUN];
    }

    /**
     * @return array<string, string>
     */
    private function context(): array
    {
        return ['RUN' => self::RUN];
    }
}
