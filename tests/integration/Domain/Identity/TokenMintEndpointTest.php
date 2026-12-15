<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Identity;

use Quelora\Comments\Domain\Identity\ApiIssuer;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Identity\LoginDiscriminator;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_Session_Tokens;

/**
 * Covers the mint endpoint of specs/widget-integration.md §7.2: who gets a token, which requests are refused, and
 * that no token ever reaches the HTML of a page.
 */
final class TokenMintEndpointTest extends IdentityTestCase
{
    public function test_an_anonymous_visitor_gets_401_and_no_token(): void
    {
        wp_set_current_user(0);

        $response = $this->endpoint()->respond('POST', null, null, null);

        $this->assertSame(401, $response->status);
        $this->assertSame(['success' => false], $response->body);
    }

    public function test_a_logged_in_user_gets_a_token_for_their_account(): void
    {
        $userId = self::factory()->user->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        wp_set_current_user($userId);
        $_SERVER['HTTP_REFERER'] = home_url('/a-post/?x=1&y=2');

        $response = $this->endpoint()->respond('POST', home_url(), 'same-origin', null);

        $this->assertSame(200, $response->status);
        $this->assertTrue($response->body['success']);
        $data = $response->body['data'];
        $this->assertIsArray($data);
        $this->assertSame(['token', 'expiresAt', 'expiresIn', 'sub', 'logoutUrl', 'hint'], array_keys($data));
        $this->assertSame(($this->now + 900) * 1000, $data['expiresAt']);
        // D143: the lifetime, so the loader computes the expiry from the browser's clock.
        $this->assertSame(900, $data['expiresIn']);
        $this->assertSame('', $data['hint'], 'No logged-in cookie, no login to tell apart.');
        $this->assertSame(hash('sha256', (string) $userId), $data['sub']);
        $this->assertStringContainsString('action=logout', $data['logoutUrl']);
        $back = 'redirect_to=' . rawurlencode(home_url('/a-post/?x=1&y=2'));
        $this->assertStringContainsString($back, $data['logoutUrl']);
        $this->assertStringNotContainsString('&amp;', $data['logoutUrl'], 'Unescaped: it is JSON, not HTML.');

        $verified = $this->authenticator()->required($this->request('Bearer ' . $data['token']));
        $this->assertEquals(new AuthenticatedUser($userId, hash('sha256', (string) $userId)), $verified);
        unset($_SERVER['HTTP_REFERER']);
    }

    /**
     * D143: the answer names the login it was minted for, the value of the hint cookie, so the loader reuses the
     * token only within that login.
     */
    public function test_the_answer_carries_the_login_discriminator(): void
    {
        $userId = self::factory()->user->create();
        wp_set_current_user($userId);
        $first = WP_Session_Tokens::get_instance($userId)->create(time() + HOUR_IN_SECONDS);
        $second = WP_Session_Tokens::get_instance($userId)->create(time() + HOUR_IN_SECONDS);

        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($userId, time() + HOUR_IN_SECONDS, 'logged_in', $first);
        $one = $this->endpoint()->respond('POST', null, 'same-origin', null)->body['data'];
        $again = $this->endpoint()->respond('POST', null, 'same-origin', null)->body['data'];
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($userId, time() + HOUR_IN_SECONDS, 'logged_in', $second);
        $other = $this->endpoint()->respond('POST', null, 'same-origin', null)->body['data'];
        unset($_COOKIE[LOGGED_IN_COOKIE]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $one['hint']);
        $this->assertSame(LoginDiscriminator::forSessionToken($first), $one['hint']);
        $this->assertSame($one['hint'], $again['hint'], 'The same login, the same value.');
        $this->assertNotSame($one['hint'], $other['hint'], 'Another login, another value.');
        $this->assertStringNotContainsString($one['hint'], $first, 'Not a part of the session token.');
    }

    public function test_cross_site_requests_and_bad_nonces_get_403(): void
    {
        wp_set_current_user(self::factory()->user->create());
        $endpoint = $this->endpoint();

        $this->assertSame(403, $endpoint->respond('POST', 'https://attacker.example', null, null)->status);
        $this->assertSame(403, $endpoint->respond('POST', 'null', null, null)->status);
        $this->assertSame(403, $endpoint->respond('POST', null, 'cross-site', null)->status);
        $this->assertSame(403, $endpoint->respond('POST', null, 'same-site', null)->status);
        $this->assertSame(403, $endpoint->respond('POST', null, null, 'not-a-nonce')->status);
        $this->assertSame(403, $endpoint->respond('POST', null, null, wp_create_nonce('another-action'))->status);
        $this->assertSame(['success' => false], $endpoint->respond('POST', null, null, 'bad')->body);

        $nonce = wp_create_nonce('quelora_refresh_token');
        $this->assertSame(200, $endpoint->respond('POST', null, null, $nonce)->status, 'The original nonce.');
        $this->assertSame(200, $endpoint->respond('POST', home_url(), null, null)->status);
        $this->assertSame(200, $endpoint->respond('POST', site_url(), 'same-origin', null)->status);
    }

    /**
     * WordPress's list of allowed origins drops the port, so a site on `http://localhost:8889` refused its own
     * pages (found by the end-to-end suite).
     */
    public function test_the_site_origin_is_accepted_with_its_port(): void
    {
        wp_set_current_user(self::factory()->user->create());
        $endpoint = $this->endpoint();
        $home = static fn (): string => 'http://localhost:8889';
        add_filter('home_url', $home);
        add_filter('site_url', $home);

        try {
            $this->assertSame(200, $endpoint->respond('POST', 'http://localhost:8889', 'same-origin', null)->status);
            $this->assertSame(403, $endpoint->respond('POST', 'http://localhost:8890', 'same-origin', null)->status);
            $this->assertSame(403, $endpoint->respond('POST', 'https://localhost:8889', 'same-origin', null)->status);
        } finally {
            remove_filter('home_url', $home);
            remove_filter('site_url', $home);
        }
    }

    public function test_a_bad_nonce_is_refused_before_the_login_check(): void
    {
        wp_set_current_user(0);

        $this->assertSame(403, $this->endpoint()->respond('POST', null, null, 'not-a-nonce')->status);
    }

    public function test_only_post_mints(): void
    {
        wp_set_current_user(self::factory()->user->create());

        $this->assertSame(405, $this->endpoint()->respond('GET', null, null, null)->status);
    }

    public function test_the_action_is_registered_for_visitors_and_users(): void
    {
        $this->assertNotFalse(has_action('wp_ajax_' . TokenMintEndpoint::ACTION));
        $this->assertNotFalse(has_action('wp_ajax_nopriv_' . TokenMintEndpoint::ACTION));
    }

    public function test_activation_creates_the_secret_encrypted(): void
    {
        delete_option(OptionNames::JWT_SECRET);

        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);

        $stored = get_option(OptionNames::JWT_SECRET);
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}:[0-9a-f]+$/', $stored);
        $this->assertStringNotContainsString($this->secrets()->secret()->reveal(), $stored);
        $this->assertSame(86, strlen($this->secrets()->secret()->reveal()), '64 bytes in base64url.');
    }

    public function test_a_missing_secret_is_created_on_first_use(): void
    {
        delete_option(OptionNames::JWT_SECRET);
        $userId = self::factory()->user->create();

        $token = $this->mint($userId);

        $this->assertTrue(is_string(get_option(OptionNames::JWT_SECRET)));
        $verified = $this->authenticator()->required($this->request('Bearer ' . $token));
        $this->assertInstanceOf(AuthenticatedUser::class, $verified);
    }

    public function test_pages_never_carry_a_token(): void
    {
        wp_set_current_user(self::factory()->user->create());
        $this->go_to(get_permalink(self::factory()->post->create(['post_status' => 'publish'])));

        // A new script queue, as a page request has: the loader and its configuration print in the footer.
        $GLOBALS['wp_scripts'] = null;
        ob_start();
        wp_head();
        wp_footer();
        $html = (string) ob_get_clean();

        $this->assertDoesNotMatchRegularExpression('/eyJ[\w-]*\.eyJ[\w-]*\.[\w-]+/', $html);
        $this->assertStringNotContainsString(wp_create_nonce(TokenMintEndpoint::ACTION), $html);
    }

    public function test_no_rest_route_mints_a_token(): void
    {
        // Tokens come from the mint endpoint only, which checks the WordPress session and its nonce; the public API
        // (stage 2) serves comments, and identity stays with WordPress (decision D1).
        $routes = array_filter(
            array_keys(rest_get_server()->get_routes(ApiIssuer::REST_NAMESPACE)),
            static fn (string $route): bool => 1 === preg_match('#token|mint|/auth/#i', $route)
        );

        $this->assertSame([], array_values($routes));
    }
}
