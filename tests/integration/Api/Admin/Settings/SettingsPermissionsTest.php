<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * Who reaches the settings routes (decision D47, specs/admin-api.md S1, S2, S4, S5): moderators read the site's
 * name but not its configuration and change nothing; administrators do everything.
 */
final class SettingsPermissionsTest extends AdminRoutesTestCase
{
    /** The routes only administrators reach, with a valid body. */
    private const ADMIN_ROUTES = [
        ['PUT', '/client/update-cid', ['cid' => 'local', 'description' => 'Changed']],
        ['POST', '/client/moderation', ['cid' => 'local', 'text' => 'Hello']],
        ['POST', '/client/local/test-toxicity', ['text' => 'Hello', 'toxicityConfig' => ['enabled' => false]]],
    ];

    public function test_a_moderator_reads_the_site_without_its_configuration(): void
    {
        update_option(OptionNames::SETTINGS, '{"captcha":{"enabled":true,"siteKey":"0x4AAAAAAAsitekey"}}');
        $this->logIn('editor');

        $response = $this->call('GET', '/user/clients');

        $this->assertSame(200, $response->get_status());
        $json = (string) wp_json_encode($response->get_data());
        $this->assertStringContainsString('"config":{},"postConfig":{}', $json);
        $this->assertStringNotContainsString('sitekey', $json);
        $client = $this->body($response)['clients'][0];
        $this->assertSame('local', $client['cid']);
        $this->assertNotSame('', $client['description']);
    }

    public function test_a_moderator_changes_and_tests_nothing(): void
    {
        $this->logIn('editor');

        foreach (self::ADMIN_ROUTES as [$method, $path, $body]) {
            $response = $this->call($method, $path, $body);
            $this->assertSame(403, $response->get_status(), $path);
            $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $path);
        }
        $this->assertFalse(get_option(OptionNames::DESCRIPTION));
    }

    public function test_an_administrator_reaches_every_settings_route(): void
    {
        $this->logIn('administrator');

        $clients = (string) wp_json_encode($this->call('GET', '/user/clients')->get_data());
        $this->assertStringContainsString('"captcha":{', $clients);
        foreach (self::ADMIN_ROUTES as [$method, $path, $body]) {
            $this->assertSame(200, $this->call($method, $path, $body)->get_status(), $path);
        }
        $this->assertSame('Changed', get_option(OptionNames::DESCRIPTION));
    }

    public function test_subscribers_and_visitors_are_refused(): void
    {
        $this->assertSame(401, $this->call('GET', '/user/clients')->get_status());
        $this->logIn('subscriber');
        $this->assertSame(403, $this->call('GET', '/user/clients')->get_status());
    }

    public function test_the_tests_refuse_another_client(): void
    {
        $this->logIn('administrator');

        $moderation = $this->call('POST', '/client/moderation', ['cid' => 'QU-OTHER-00000', 'text' => 'Hello']);
        $toxicity = $this->call('POST', '/client/QU-OTHER-00000/test-toxicity', ['text' => 'Hello']);

        foreach ([$moderation, $toxicity] as $response) {
            $this->assertSame(403, $response->get_status());
            $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
        }
    }
}
