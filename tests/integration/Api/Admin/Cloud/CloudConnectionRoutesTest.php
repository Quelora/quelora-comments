<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Cloud\MockCloudHttp;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The cloud connection routes (stage 5.1, specs/cloud-mode.md §4.4) as the loaded plugin serves them, over
 * WordPress's HTTP API and the mock cloud: who may call them, what they save, what they answer, and that no secret
 * reaches a response or the log.
 */
final class CloudConnectionRoutesTest extends AdminRoutesTestCase
{
    private MockCloudHttp $http;

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::CLIENT_ID, MockCloud::CID);
        $cloud = new MockCloud(time());
        $cloud->allowedOrigins = [self::siteOrigin()];
        $this->http = new MockCloudHttp($cloud);
        $this->http->register();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-cloud-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->acceptCloudTerms();
    }

    public function tear_down(): void
    {
        $this->http->unregister();
        ini_set('error_log', $this->previousLog);
        $log = (string) file_get_contents($this->log);
        unlink($this->log);
        foreach ([MockCloud::KEY_SECRET, MockCloud::WIDGET_SECRET, MockCloud::PROVIDER_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $log, 'No secret reaches the log.');
        }
        parent::tear_down();
    }

    public function test_only_administrators_reach_the_routes(): void
    {
        $routes = [
            ['GET', '/cloud/status'],
            ['POST', '/cloud/connect'],
            ['POST', '/cloud/test'],
            ['DELETE', '/cloud/connect'],
        ];
        foreach (['editor', 'author'] as $role) {
            $this->logIn($role);
            foreach ($routes as [$method, $path]) {
                $this->assertSame(403, $this->call($method, $path, [])->get_status(), "{$role} {$method} {$path}");
            }
        }
        wp_set_current_user(0);
        $this->assertSame(401, $this->call('GET', '/cloud/status')->get_status());
        $this->assertSame([], $this->http->cloud->requests);
    }

    public function test_the_status_of_an_unconnected_site_calls_nothing(): void
    {
        $this->logIn('administrator');

        $status = $this->body($this->call('GET', '/cloud/status'));
        $test = $this->call('POST', '/cloud/test');

        $this->assertSame(true, $status['success']);
        $this->assertSame('local', $status['mode']);
        // The plugin's ClientId keeps the id it read first in this process; a fresh site adopts the cloud's on connect.
        $this->assertMatchesRegularExpression('/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/D', $status['cid']);
        $this->assertFalse($status['connected']);
        $this->assertNull($status['connection']);
        // Where packages are kept, for the advice to define QUELORA_COMMENTS_EXPORT_DIR (task 5.9).
        $this->assertSame(['outsideWebRoot', 'webServer'], array_keys($status['storage']));
        $this->assertFalse($status['storage']['outsideWebRoot'], 'The test site keeps them under uploads.');
        $this->assertContains($status['storage']['webServer'], ['apache', 'iis', 'nginx', 'other']);
        $this->assertSame(409, $test->get_status());
        $this->assertSame('not_connected', $this->body($test)['code']);
        $this->assertSame([], $this->http->cloud->requests);
    }

    public function test_an_older_string_connects_and_is_shown_masked(): void
    {
        $this->logIn('administrator');

        $connected = $this->connect(MockCloud::legacyString());
        $status = $this->body($this->call('GET', '/cloud/status'));

        $this->assertSame(200, $connected->get_status());
        $this->assertTrue($status['connected']);
        $this->assertSame(
            [
                'dashboardApiUrl' => MockCloud::DASHBOARD,
                'publicApiUrl' => MockCloud::PUBLIC_API,
                'siteKey' => ['keyId' => null, 'value' => '', 'hasValue' => false],
                'widgetSecret' => ['value' => '********', 'hasValue' => true],
                'unreadable' => [],
            ],
            $status['connection']
        );
        $this->assertSame($status['connection'], $this->body($connected)['connection']);
        $stored = (string) get_option(OptionNames::CLOUD_WIDGET_SECRET);
        $this->assertStringNotContainsString(MockCloud::WIDGET_SECRET, $stored);
        $this->assertNoSecret($connected, $status);
    }

    public function test_a_version_2_string_connects_and_every_test_step_passes(): void
    {
        $this->http->cloud->complete();
        $this->logIn('administrator');

        $connected = $this->connect(MockCloud::v2String());
        $tested = $this->call('POST', '/cloud/test');
        $status = $this->body($this->call('GET', '/cloud/status'));

        $this->assertSame(200, $connected->get_status());
        $this->assertSame(
            ['keyId' => MockCloud::KEY_ID, 'value' => '********', 'hasValue' => true],
            $status['connection']['siteKey']
        );
        $this->assertSame(['success' => true, 'complete' => true], array_slice($this->body($tested), 0, 2));
        $this->assertSame(['pass', 'pass', 'pass', 'pass'], array_column($this->body($tested)['steps'], 'status'));
        $this->assertSame(true, $status['status']['lastTest']['complete']);
        $this->assertSame('1', $status['status']['apiVersion']);
        $cors = $this->http->cloud->requestsTo('/health')[0];
        $this->assertSame(self::siteOrigin(), $cors['headers']['Origin']);
        $this->assertNoSecret($connected, $tested, $status);
    }

    public function test_failures_save_nothing_and_say_why(): void
    {
        $this->logIn('administrator');

        $invalid = $this->connect('https://cloud.example.test:QU-1:x');
        $missing = $this->call('POST', '/cloud/connect', []);
        $refused = $this->connect(MockCloud::legacyString(MockCloud::DASHBOARD, 'wrong'));
        $publicUrl = $this->connect(MockCloud::legacyString(MockCloud::PUBLIC_API));
        $this->http->cloud->failWith(429, '{"success":false}', ['Retry-After' => '7']);
        $limited = $this->connect(MockCloud::legacyString());

        $this->assertSame(
            [400, 'invalid_string', 'cid'],
            [$invalid->get_status(), $this->body($invalid)['code'], $this->body($invalid)['part']]
        );
        $this->assertSame([400, 'invalid_string'], [$missing->get_status(), $this->body($missing)['code']]);
        $this->assertSame([502, 'credentials_refused'], [$refused->get_status(), $this->body($refused)['code']]);
        $this->assertSame(
            [422, 'dashboard_url_needed', MockCloud::PUBLIC_API],
            [$publicUrl->get_status(), $this->body($publicUrl)['code'], $this->body($publicUrl)['publicApiUrl']]
        );
        $this->assertSame(
            [503, 'unavailable', '7'],
            [$limited->get_status(), $this->body($limited)['code'], $limited->get_headers()['Retry-After'] ?? null]
        );
        $this->assertFalse(get_option(OptionNames::CLOUD_DASHBOARD_API_URL));
        $this->assertFalse(get_option(OptionNames::CLOUD_WIDGET_SECRET));
        $this->assertNoSecret($invalid, $refused, $publicUrl, $limited);
    }

    public function test_disconnect_needs_local_mode_and_keeps_the_client_id(): void
    {
        $this->logIn('administrator');
        $this->connect(MockCloud::legacyString());

        update_option(OptionNames::MODE, 'cloud');
        $refused = $this->call('DELETE', '/cloud/connect');
        update_option(OptionNames::MODE, 'local');
        $done = $this->call('DELETE', '/cloud/connect');

        $this->assertSame([409, 'not_local'], [$refused->get_status(), $this->body($refused)['code']]);
        $this->assertSame(200, $done->get_status());
        $this->assertFalse($this->body($done)['connected']);
        $names = [
            OptionNames::CLOUD_KEY,
            OptionNames::CLOUD_WIDGET_SECRET,
            OptionNames::CLOUD_DASHBOARD_API_URL,
            OptionNames::CLOUD_API_URL,
            OptionNames::CLOUD_STATUS,
        ];
        foreach ($names as $name) {
            $this->assertFalse(get_option($name), $name);
        }
        $this->assertSame(MockCloud::CID, get_option(OptionNames::CLIENT_ID));
    }

    /**
     * Connects with a string.
     */
    private function connect(string $string): \WP_REST_Response
    {
        return $this->call('POST', '/cloud/connect', ['connectionString' => $string]);
    }

    /**
     * Fails when a response body holds a secret of the connection or of the cloud.
     */
    private function assertNoSecret(mixed ...$responses): void
    {
        $text = '';
        foreach ($responses as $response) {
            $body = $response instanceof \WP_REST_Response ? $this->body($response) : $response;
            $text .= (string) wp_json_encode($body);
        }
        foreach ([MockCloud::KEY_SECRET, MockCloud::WIDGET_SECRET, MockCloud::PROVIDER_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    private static function siteOrigin(): string
    {
        $parts = (array) wp_parse_url(home_url());

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
