<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Site;

use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use WP_REST_Request;

/**
 * `GET`, `PUT` and `DELETE /settings/site-verification` (decision D156): the token pasted on the Cloud tab, for
 * administrators with the REST nonce, in local and cloud mode, with no connection.
 */
final class SiteVerificationSettingTest extends AdminRoutesTestCase
{
    private const TOKEN = 'pastedTokenAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    public function tear_down(): void
    {
        delete_option(OptionNames::SITE_VERIFICATION);
        delete_option(OptionNames::MODE);
        parent::tear_down();
    }

    public function test_a_pasted_token_is_stored_and_served_until_removed(): void
    {
        $this->logIn('administrator');

        $before = $this->body($this->call('GET', '/settings/site-verification'))['siteVerification'];
        $saved = $this->body($this->call('PUT', '/settings/site-verification', ['token' => ' ' . self::TOKEN . "\n"]));
        $stored = get_option(OptionNames::SITE_VERIFICATION);
        $autoload = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s",
            OptionNames::SITE_VERIFICATION
        ));
        $removed = $this->body($this->call('DELETE', '/settings/site-verification'))['siteVerification'];

        $this->assertSame('none', $before['status']);
        $this->assertNull($before['token']);
        $this->assertSame(home_url('/.well-known/quelora-site-verification.txt'), $before['fileUrl']);
        $this->assertSame(home_url('/'), $before['pageUrl']);
        $this->assertTrue($saved['success']);
        $this->assertSame('pasted', $saved['siteVerification']['status']);
        $this->assertSame(self::TOKEN, $saved['siteVerification']['token']);
        $savedAt = $saved['siteVerification']['pasted']['savedAt'];
        $this->assertEqualsWithDelta(time(), $savedAt, 5);
        $this->assertSame($savedAt + SiteVerification::PASTED_TTL, $saved['siteVerification']['expiresAt']);
        $this->assertSame(self::TOKEN, $stored['pasted']['token'] ?? null);
        $this->assertContains($autoload, ['yes', 'on'], 'Autoloaded while it holds a token: the front page reads it.');
        $this->assertSame('none', $removed['status']);
        $this->assertFalse(get_option(OptionNames::SITE_VERIFICATION));
    }

    public function test_only_a_token_is_accepted(): void
    {
        $this->logIn('administrator');

        $refused = [
            str_repeat('a', 21),
            str_repeat('a', 65),
            str_repeat('a', 30) . '=',
            '"><script>alert(1)</script>aaaaaaaaaaaa',
            'two words aaaaaaaaaaaaaaaaaaaaaaaaaaa',
            42,
            null,
            ['token'],
        ];
        foreach ($refused as $value) {
            $response = $this->call('PUT', '/settings/site-verification', ['token' => $value]);
            $this->assertSame(400, $response->get_status(), (string) wp_json_encode($value));
            $this->assertSame('invalid_token', $this->body($response)['code']);
        }
        $this->assertSame(400, $this->call('PUT', '/settings/site-verification', [])->get_status());
        $this->assertFalse(get_option(OptionNames::SITE_VERIFICATION));
    }

    public function test_only_administrators_reach_the_routes(): void
    {
        foreach (['editor', 'author', 'subscriber'] as $role) {
            $this->logIn($role);
            foreach (['GET', 'PUT', 'DELETE'] as $method) {
                $response = $this->call($method, '/settings/site-verification', ['token' => self::TOKEN]);
                $this->assertSame(403, $response->get_status(), "{$role} {$method}");
            }
        }
        wp_set_current_user(0);
        $anonymous = $this->call('PUT', '/settings/site-verification', ['token' => self::TOKEN]);
        $this->assertSame(401, $anonymous->get_status());
        $this->assertFalse(get_option(OptionNames::SITE_VERIFICATION));
    }

    public function test_every_route_needs_the_nonce(): void
    {
        $this->logIn('administrator');
        update_option(OptionNames::SITE_VERIFICATION, ['pasted' => ['token' => self::TOKEN, 'savedAt' => time()]]);

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $request = new WP_REST_Request($method, '/quelora/v1/admin/settings/site-verification');
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode(['token' => str_repeat('b', 30)]));

            $this->assertSame(403, rest_do_request($request)->get_status(), $method);
        }
        $this->assertSame(self::TOKEN, get_option(OptionNames::SITE_VERIFICATION)['pasted']['token'] ?? null);
    }

    public function test_cloud_mode_answers_locally(): void
    {
        update_option(OptionNames::MODE, 'cloud');
        $this->logIn('administrator');

        $saved = $this->call('PUT', '/settings/site-verification', ['token' => self::TOKEN]);

        $this->assertSame(200, $saved->get_status());
        $this->assertSame('pasted', $this->body($saved)['siteVerification']['status']);
    }
}
