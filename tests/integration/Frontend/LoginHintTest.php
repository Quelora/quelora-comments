<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Domain\Identity\LoginDiscriminator;
use Quelora\Comments\Frontend\LoginHint;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * The `quelora_li` hint follows WordPress's logged-in cookie (specs/widget-integration.md §7.2).
 */
final class LoginHintTest extends WP_UnitTestCase
{
    /**
     * Cookies the hint sent: name, value and setcookie() options.
     *
     * @var list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private array $sent = [];

    private LoginHint $hint;

    public function set_up(): void
    {
        parent::set_up();
        $this->sent = [];
        $this->hint = new LoginHint(function (string $name, string $value, array $options): void {
            $this->sent[] = [$name, $value, $options];
        });
        add_action('set_logged_in_cookie', [$this->hint, 'onLoggedInCookie'], 10, 6);
        add_action('clear_auth_cookie', [$this->hint, 'onClearAuthCookie']);
        // WordPress's own cookies cannot be sent once the test runner has printed output.
        add_filter('send_auth_cookies', '__return_false');
    }

    public function tear_down(): void
    {
        unset($_COOKIE[LoginHint::COOKIE], $_COOKIE[LOGGED_IN_COOKIE]);
        parent::tear_down();
    }

    public function test_a_remembered_login_sets_a_lasting_hint(): void
    {
        $userId = self::factory()->user->create();

        wp_set_auth_cookie($userId, true);

        $this->assertCount(1, $this->sent);
        [$name, $value, $options] = $this->sent[0];
        $this->assertSame('quelora_li', $name);
        // D143: an opaque value of this login, no personal data.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $value);
        $this->assertGreaterThan(time() + 13 * DAY_IN_SECONDS, $options['expires']);
        $this->assertSame(COOKIEPATH, $options['path']);
        $this->assertFalse($options['httponly']);
        $this->assertSame('Lax', $options['samesite']);
        $this->assertFalse($options['secure']);
    }

    public function test_a_session_login_sets_a_session_hint(): void
    {
        wp_set_auth_cookie(self::factory()->user->create(), false);

        $this->assertSame(0, $this->sent[0][2]['expires']);
    }

    public function test_each_login_gets_its_own_value(): void
    {
        $userId = self::factory()->user->create();

        wp_set_auth_cookie($userId, false);
        wp_set_auth_cookie($userId, false);
        wp_set_auth_cookie(self::factory()->user->create(), false);

        $values = array_column($this->sent, 1);
        $this->assertCount(3, array_unique($values), 'A new login of the same user, or another user: a new value.');
    }

    public function test_the_value_is_the_discriminator_of_the_session_token(): void
    {
        $userId = self::factory()->user->create();
        $token = WP_Session_Tokens::get_instance($userId)->create(time() + DAY_IN_SECONDS);

        wp_set_auth_cookie($userId, false, '', $token);

        $this->assertSame(LoginDiscriminator::forSessionToken($token), $this->sent[0][1]);
    }

    public function test_logging_out_clears_the_hint(): void
    {
        wp_clear_auth_cookie();

        $this->assertCount(1, $this->sent);
        $this->assertSame('', $this->sent[0][1]);
        $this->assertLessThan(time(), $this->sent[0][2]['expires']);
    }

    public function test_a_logged_in_page_view_restores_a_missing_or_outdated_hint(): void
    {
        $userId = self::factory()->user->create();
        wp_set_current_user($userId);
        $token = WP_Session_Tokens::get_instance($userId)->create(time() + DAY_IN_SECONDS);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($userId, time() + DAY_IN_SECONDS, 'logged_in', $token);
        $expected = LoginDiscriminator::forSessionToken($token);

        $this->hint->onFrontEndRequest();
        $_COOKIE[LoginHint::COOKIE] = $expected;
        $this->hint->onFrontEndRequest();
        // The value of an earlier version.
        $_COOKIE[LoginHint::COOKIE] = '1';
        $this->hint->onFrontEndRequest();

        $this->assertSame([$expected, $expected], array_column($this->sent, 1));
        $this->assertSame(0, $this->sent[0][2]['expires']);
    }

    public function test_a_logged_in_user_without_a_session_cookie_keeps_the_plain_hint(): void
    {
        wp_set_current_user(self::factory()->user->create());

        $this->hint->onFrontEndRequest();
        $_COOKIE[LoginHint::COOKIE] = '1';
        $this->hint->onFrontEndRequest();

        $this->assertSame(['1'], array_column($this->sent, 1));
    }

    public function test_an_anonymous_page_view_sets_nothing(): void
    {
        wp_set_current_user(0);

        $this->hint->onFrontEndRequest();

        $this->assertSame([], $this->sent);
    }
}
