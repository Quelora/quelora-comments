<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Identity;

use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

/**
 * Covers the endpoint through admin-ajax, as the plugin file registers it.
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
        unset($_SERVER['REQUEST_METHOD']);
        parent::tear_down();
    }

    public function test_a_logged_in_user_receives_a_token(): void
    {
        $this->_setRole('subscriber');

        $response = $this->call();

        $this->assertTrue($response['success']);
        $this->assertIsArray($response['data']);
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $response['data']['token']);
    }

    public function test_an_anonymous_visitor_receives_no_token(): void
    {
        wp_set_current_user(0);

        $this->assertSame(['success' => false], $this->call());
    }

    /**
     * Runs the action and decodes its JSON answer.
     *
     * @return array<string, mixed>
     */
    private function call(): array
    {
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
