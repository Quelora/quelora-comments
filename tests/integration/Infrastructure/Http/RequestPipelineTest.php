<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaRejection;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Covers the checks every public route runs, in the original's order (specs/public-api.md §2.3–§2.5), and the
 * response details of the foundation: shape C for unexpected failures, route precedence, JSON encoding.
 */
final class RequestPipelineTest extends HttpTestCase
{
    /**
     * Requests the captcha check saw.
     */
    private int $captchaCalls = 0;

    public function test_the_tenant_header_accepts_the_site_client_id_and_local_only(): void
    {
        $this->assertSame(200, $this->dispatch('GET', '/health')->get_status());
        $this->assertSame(200, $this->dispatch('GET', '/health', ['X-Client-Id' => ClientId::LOCAL])->get_status());
        $this->assertSame(200, $this->dispatch('GET', '/health', ['x-client-id' => self::CLIENT_ID])->get_status());
        foreach (['QU-OTHER000-00000', strtolower(self::CLIENT_ID), 'LOCAL'] as $other) {
            $response = $this->dispatch('GET', '/health', ['X-Client-Id' => $other]);
            $this->assertSame(403, $response->get_status(), $other);
            $this->assertSame(['error' => 'Invalid client ID'], $response->get_data());
        }
        $response = $this->dispatch('GET', '/health', ['X-Client-Id' => '']);
        $this->assertSame(400, $response->get_status());
        $this->assertSame(['error' => 'Header X-Client-Id is required'], $response->get_data());
    }

    public function test_without_a_configured_client_id_only_local_is_accepted(): void
    {
        delete_option(OptionNames::CLIENT_ID);

        $this->assertSame(403, $this->dispatch('GET', '/health')->get_status());
        $this->assertSame(200, $this->dispatch('GET', '/health', ['X-Client-Id' => ClientId::LOCAL])->get_status());
    }

    public function test_optional_auth_treats_an_invalid_token_as_anonymous(): void
    {
        $member = $this->member();
        $thread = '/posts/' . self::ENTITY . '/thread';

        $anonymous = $this->dispatch('GET', $thread, ['Authorization' => 'Bearer not.a.token']);
        $user = $this->dispatch('GET', $thread, ['Authorization' => 'Bearer ' . $member['token']]);

        $this->assertSame(200, $anonymous->get_status());
        $this->assertArrayNotHasKey('viewer', $this->body($anonymous));
        $this->assertSame(200, $user->get_status());
        $this->assertArrayHasKey('viewer', $this->body($user));
    }

    public function test_required_auth_hands_the_token_user_to_the_controller(): void
    {
        $member = $this->member();

        $response = $this->dispatch(
            'POST',
            '/comments/' . self::ENTITY . '/comment',
            ['Authorization' => 'Bearer ' . $member['token']],
            ['text' => 'Hello']
        );

        $this->assertSame(201, $response->get_status());
        $this->assertSame(['comment' => ['author' => $member['author']]], $response->get_data());
    }

    public function test_the_captcha_check_runs_after_authentication_on_routes_that_declare_it(): void
    {
        $this->captcha = new class (function (): void {
            ++$this->captchaCalls;
        }) implements CaptchaCheck {
            public function __construct(private \Closure $seen)
            {
            }

            public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
            {
                ($this->seen)();

                return CaptchaRejection::failed();
            }
        };
        $this->newRequest();
        $auth = ['Authorization' => 'Bearer ' . $this->member()['token']];
        $comment = '/comments/' . self::ENTITY . '/comment';

        $this->assertSame(401, $this->dispatch('POST', $comment, [], ['text' => 'Hello'])->get_status());
        $this->assertSame(0, $this->captchaCalls, 'Authentication comes first.');
        $refused = $this->dispatch('POST', $comment, $auth, ['text' => 'Hello']);
        $this->assertSame(1, $this->captchaCalls);
        $this->assertSame(200, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', $auth)->get_status());
        $this->assertSame(1, $this->captchaCalls, 'Only routes with captcha run it.');

        // Decision D5: 403 instead of the original 401, with the original body.
        $this->assertSame(403, $refused->get_status());
        $this->assertSame(
            ['message' => 'CAPTCHA verification failed', 'error' => 'Invalid CAPTCHA token'],
            $refused->get_data()
        );
    }

    public function test_the_checks_run_once_when_wordpress_fills_the_allow_header(): void
    {
        $this->captcha = new class (function (): void {
            ++$this->captchaCalls;
        }) implements CaptchaCheck {
            public function __construct(private \Closure $seen)
            {
            }

            public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
            {
                ($this->seen)();

                return CaptchaRejection::failed();
            }
        };
        $this->newRequest();

        $served = $this->serve(
            'POST',
            '/comments/' . self::ENTITY . '/comment',
            ['Authorization' => 'Bearer ' . $this->member()['token'], 'X-Captcha-Token' => 'synthetic-token']
        );

        $this->assertSame(403, $served['status']);
        // After the answer, WordPress asks the permission callbacks again (`rest_send_allow_header`); the token went
        // to the provider once.
        $this->assertSame(1, $this->captchaCalls);
    }

    public function test_the_captcha_answers_keep_the_original_bodies(): void
    {
        $answers = [
            [400, ['message' => 'CAPTCHA token is required'], CaptchaRejection::tokenRequired()],
            [400, ['message' => 'CAPTCHA provider is required'], CaptchaRejection::providerRequired()],
            [403, ['message' => 'CAPTCHA verification failed', 'error' => 'timeout-or-duplicate'],
                CaptchaRejection::failed('timeout-or-duplicate')],
        ];
        foreach ($answers as [$status, $body, $response]) {
            $this->assertSame($status, $response->get_status());
            $this->assertSame($body, $response->get_data());
        }
    }

    public function test_an_unexpected_exception_answers_shape_c_without_its_details(): void
    {
        $served = $this->serve('GET', '/probe/fail');

        $this->assertSame(500, $served['status']);
        $this->assertSame('{"error":{"message":"Internal Server Error","status":500}}', $served['body']);
        $this->assertCount(1, $this->reports);
        $this->assertStringContainsString('RuntimeException', $this->reports[0]);
        $this->assertStringNotContainsString(ProbeController::SECRET, $this->reports[0]);
    }

    public function test_an_exception_in_the_checks_answers_shape_c_without_its_details(): void
    {
        // A check that fails unexpectedly (a limiter's database error, for example) answers as a controller's
        // failure does, instead of reaching WordPress's fatal error handler, which may print the message.
        $this->captcha = new class (function (): void {
            ++$this->captchaCalls;
        }) implements CaptchaCheck {
            public function __construct(private \Closure $seen)
            {
            }

            public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
            {
                ($this->seen)();

                throw new \RuntimeException('Database error: ' . ProbeController::SECRET);
            }
        };
        $this->newRequest();

        $served = $this->serve(
            'POST',
            '/comments/' . self::ENTITY . '/comment',
            ['Authorization' => 'Bearer ' . $this->member()['token'], 'X-Captcha-Token' => 'synthetic-token']
        );

        $this->assertSame(500, $served['status']);
        $this->assertSame('{"error":{"message":"Internal Server Error","status":500}}', $served['body']);
        $this->assertSame(1, $this->captchaCalls, 'The failed check is not run again for the Allow header.');
        $this->assertCount(1, $this->reports);
        $this->assertStringContainsString('RuntimeException', $this->reports[0]);
        $this->assertStringContainsString('checking POST', $this->reports[0]);
        $this->assertStringNotContainsString(ProbeController::SECRET, $this->reports[0]);
    }

    public function test_literal_paths_win_over_patterns_of_the_same_shape(): void
    {
        $this->assertSame(['matched' => 'literal'], $this->dispatch('GET', '/profile/blocked')->get_data());
        $this->assertSame(['matched' => 'pattern'], $this->dispatch('GET', '/profile/someone')->get_data());
    }

    public function test_bodies_are_encoded_as_json_stringify_wrote_them(): void
    {
        $served = $this->serve('GET', '/config');
        $missing = $this->serve('GET', '/health', ['X-Client-Id' => null]);

        $this->assertSame(
            '{"login":{"loginUrl":"https://example.org/wp-login.php"},"description":"Café für alle"}',
            $served['body']
        );
        $this->assertSame('{"error":"Header X-Client-Id is required"}', $missing['body']);
        $this->assertSame(400, $missing['status']);
        $this->assertStringStartsWith('application/json', $missing['headers']['Content-Type']);
    }

    public function test_an_unknown_route_answers_with_the_wordpress_404(): void
    {
        $response = $this->dispatch('GET', '/no/such/route');

        $this->assertSame(404, $response->get_status());
        $this->assertSame('rest_no_route', $this->body($response)['code']);
    }
}
