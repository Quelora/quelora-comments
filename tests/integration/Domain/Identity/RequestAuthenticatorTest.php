<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Identity;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Identity\AuthenticationFailure;
use Quelora\Comments\Domain\Identity\TokenIssuer;

/**
 * Covers the request authentication of decision D4: required auth answers 401 for missing and invalid tokens,
 * optional auth treats them as anonymous, and only the bearer token counts, never the WordPress session.
 */
final class RequestAuthenticatorTest extends IdentityTestCase
{
    public function test_a_token_authenticates_its_own_user_only(): void
    {
        $alice = self::factory()->user->create();
        $bob = self::factory()->user->create();
        $aliceToken = $this->mint($alice);
        $bobToken = $this->mint($bob);
        wp_set_current_user(0);

        $required = $this->authenticator()->required($this->request('Bearer ' . $aliceToken));
        $optional = $this->authenticator()->optional($this->request('Bearer ' . $aliceToken));

        $this->assertInstanceOf(AuthenticatedUser::class, $required);
        $this->assertSame($alice, $required->userId);
        $this->assertEquals($required, $optional);
        $byBob = $this->authenticator()->optional($this->request('Bearer ' . $bobToken));
        $this->assertNotNull($byBob);
        $this->assertSame($bob, $byBob->userId);
    }

    public function test_a_missing_token_is_401_on_required_routes_and_anonymous_on_optional_ones(): void
    {
        $userId = self::factory()->user->create();
        // A logged-in WordPress session does not stand in for the token.
        wp_set_current_user($userId);

        foreach ([null, 'Basic dXNlcjpwYXNz', 'bearer x'] as $header) {
            $failure = $this->authenticator()->required($this->request($header));
            $this->assertEquals(AuthenticationFailure::missing(), $failure);
            $this->assertNull($this->authenticator()->optional($this->request($header)));
        }
        $response = AuthenticationFailure::missing()->response();
        $this->assertSame(401, $response->get_status());
        $this->assertSame(['message' => 'Authorization token missing or malformed.'], $response->get_data());
    }

    public function test_an_invalid_or_expired_token_is_401_on_required_routes_and_anonymous_on_optional_ones(): void
    {
        $token = $this->mint(self::factory()->user->create());
        [$header, $payload] = explode('.', $token);
        $invalid = ['Bearer ', 'Bearer null', 'Bearer ' . $header . '.' . $payload . '.AAAA', 'Bearer x.y.z'];

        $this->now += TokenIssuer::TTL_SECONDS + 60;
        $invalid[] = 'Bearer ' . $token;

        foreach ($invalid as $value) {
            $failure = $this->authenticator()->required($this->request($value));
            $this->assertEquals(AuthenticationFailure::invalid(), $failure);
            $this->assertNull($this->authenticator()->optional($this->request($value)));
        }
        $this->assertSame(
            ['message' => 'Invalid or expired token.'],
            AuthenticationFailure::invalid()->response()->get_data()
        );
    }

    public function test_a_deleted_account_loses_access_at_once(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);

        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($userId);
        } else {
            wp_delete_user($userId);
        }

        $failure = $this->authenticator()->required($this->request('Bearer ' . $token));
        $this->assertEquals(AuthenticationFailure::invalid(), $failure);
    }

    public function test_a_spam_account_on_a_network_loses_access(): void
    {
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);

        if (is_multisite()) {
            wp_update_user(['ID' => $userId, 'spam' => '1']);
            $this->assertEquals(
                AuthenticationFailure::invalid(),
                $this->authenticator()->required($this->request('Bearer ' . $token))
            );
            $this->assertSame(401, $this->endpoint()->respond('POST', null, null, null)->status, 'No new token.');
        } else {
            $this->assertInstanceOf(
                AuthenticatedUser::class,
                $this->authenticator()->required($this->request('Bearer ' . $token)),
                'Single sites have no spam flag.'
            );
        }
    }

    public function test_the_header_may_arrive_through_the_redirect_variable(): void
    {
        $token = $this->mint(self::factory()->user->create());
        $server = ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $request = $this->request(null);
        $request->set_headers(rest_get_server()->get_headers($server));

        $this->assertInstanceOf(AuthenticatedUser::class, $this->authenticator()->required($request));
    }
}
