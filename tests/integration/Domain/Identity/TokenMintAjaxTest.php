<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Identity;

use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

/**
 * Covers the endpoint through admin-ajax, as the plugin file registers it: every request needs the nonce WordPress
 * gives to the logged-in user, whatever else it carries (WordPress.org review of 2026-12-29).
 */
final class TokenMintAjaxTest extends WP_Ajax_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    public function tear_down(): void
    {
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_SEC_FETCH_SITE']);
        parent::tear_down();
    }

    public function test_a_logged_in_user_receives_a_token(): void
    {
        $this->_setRole('subscriber');

        $response = $this->call(wp_create_nonce('wp_rest'));

        $this->assertTrue($response['success']);
        $this->assertIsArray($response['data']);
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $response['data']['token']);
    }

    public function test_the_nonce_core_gives_to_a_logged_in_user_is_the_one_asked_for(): void
    {
        require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

        $this->assertTrue(function_exists('wp_ajax_rest_nonce'), 'What admin-ajax.php?action=rest-nonce runs.');
        $this->assertSame('wp_rest', TokenMintEndpoint::NONCE_ACTION, 'The action of the nonce it prints.');
    }

    /**
     * @return iterable<string, array{callable(): ?string}>
     */
    public static function badNonces(): iterable
    {
        yield 'no nonce' => [static fn (): ?string => null];
        yield 'an empty nonce' => [static fn (): string => ''];
        yield 'not a nonce' => [static fn (): string => 'not-a-nonce'];
        yield 'the nonce of another action' => [static fn (): string => wp_create_nonce(TokenMintEndpoint::ACTION)];
        yield 'the nonce of a visitor' => [static function (): string {
            $userId = get_current_user_id();
            wp_set_current_user(0);
            $nonce = wp_create_nonce('wp_rest');
            wp_set_current_user($userId);

            return $nonce;
        }];
    }

    /**
     * @dataProvider badNonces
     *
     * @param callable(): ?string $nonce
     */
    public function test_a_request_without_a_valid_nonce_is_refused(callable $nonce): void
    {
        $this->_setRole('subscriber');
        // What a page of the site itself sends does not replace the nonce.
        $_SERVER['HTTP_ORIGIN'] = home_url();
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';

        $this->assertSame(['success' => false], $this->call($nonce()));
    }

    /**
     * Runs the action and decodes its JSON answer.
     *
     * @return array<string, mixed>
     */
    private function call(?string $nonce): array
    {
        unset($_POST['nonce']);
        if (null !== $nonce) {
            $_POST['nonce'] = $nonce;
        }
        try {
            $this->_handleAjax(TokenMintEndpoint::ACTION);
        } catch (WPAjaxDieContinueException $end) {
            // wp_send_json() ends the request; the answer is in _last_response.
        }
        $response = json_decode($this->_last_response, true);
        $this->assertIsArray($response);

        return $response;
    }
}
