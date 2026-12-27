<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Availability\CloudClosed;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Cloud\CloudSwitchHttp;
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
        CloudSwitchHttp::reset();
        delete_transient(CloudAvailability::TRANSIENT);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-cloud-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->acceptCloudTerms();
    }

    public function tear_down(): void
    {
        $this->http->unregister();
        CloudSwitchHttp::reset();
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
            ['POST', '/cloud/availability'],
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
        // Nothing asked the availability switch (D165): the status holds no answer and reads none.
        $this->assertSame(['available' => false, 'signUpUrl' => null, 'checked' => false], $status['availability']);
        $this->assertSame([], CloudSwitchHttp::$requests);
    }

    public function test_the_switch_is_read_when_an_administrator_asks_and_the_answer_is_kept(): void
    {
        $this->logIn('administrator');

        $asked = $this->call('POST', '/cloud/availability');
        $status = $this->body($this->call('GET', '/cloud/status'));

        $open = ['available' => true, 'signUpUrl' => 'https://comments.quelora.org/en/sign-up', 'checked' => true];
        $this->assertSame(200, $asked->get_status());
        $this->assertSame($open, $this->body($asked)['availability']);
        $this->assertSame($open, $status['availability'], 'The status shows the kept answer.');
        $this->assertCount(1, CloudSwitchHttp::$requests, 'One press, one request; the status asked nothing.');
        $this->assertSame([], $this->http->cloud->requests);

        $this->call('POST', '/cloud/availability');

        $this->assertCount(2, CloudSwitchHttp::$requests, 'Asking again reads the file again.');
    }

    public function test_connect_reads_nothing_before_the_terms_are_accepted(): void
    {
        delete_option(OptionNames::CLOUD_TERMS);
        $this->logIn('administrator');

        $connected = $this->connect(MockCloud::v2String());

        $this->assertSame(409, $connected->get_status());
        $this->assertSame(CloudTermsRequired::CODE, $this->body($connected)['code']);
        $this->assertSame([], CloudSwitchHttp::$requests, 'The switch waits for the accepted terms.');
        $this->assertSame([], $this->http->cloud->requests);
    }

    public function test_while_the_cloud_is_closed_an_unconnected_site_is_told_so_and_cannot_connect(): void
    {
        CloudSwitchHttp::$body = CloudSwitchHttp::CLOSED;
        $this->logIn('administrator');

        $before = $this->body($this->call('GET', '/cloud/status'));
        $status = $this->body($this->call('POST', '/cloud/availability'));
        $connected = $this->connect(MockCloud::v2String());
        $cli = $this->call('POST', '/cloud/connect', ['connectionString' => MockCloud::legacyString()]);

        $this->assertSame(['available' => false, 'signUpUrl' => null, 'checked' => false], $before['availability']);
        $this->assertSame(
            ['available' => false, 'signUpUrl' => 'https://comments.quelora.org/en/sign-up', 'checked' => true],
            $status['availability']
        );
        $this->assertSame(409, $connected->get_status());
        $this->assertSame(CloudClosed::CODE, $this->body($connected)['code']);
        $this->assertSame(CloudClosed::MESSAGE, $this->body($connected)['error']);
        $this->assertSame(409, $cli->get_status());
        // Nothing reached the cloud and nothing was saved; the switch was read once and kept.
        $this->assertSame([], $this->http->cloud->requests);
        $this->assertFalse($this->body($this->call('GET', '/cloud/status'))['connected']);
        $this->assertCount(1, CloudSwitchHttp::$requests);
        $args = CloudSwitchHttp::$requests[0]['args'];
        $this->assertSame('GET', $args['method']);
        $this->assertSame('Quelora-Comments', $args['user-agent'], 'Neither the site nor the version.');
        $siteHost = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $this->assertStringNotContainsString($siteHost, (string) wp_json_encode($args));
        $this->assertStringNotContainsString(QUELORA_COMMENTS_VERSION, (string) wp_json_encode($args));
        $this->assertSame(CloudAvailability::TIMEOUT, (float) $args['timeout']);
        $this->assertSame(0, $args['redirection']);
    }

    public function test_an_unreachable_switch_means_closed_and_is_asked_again_within_the_hour(): void
    {
        CloudSwitchHttp::$failure = true;
        $this->logIn('administrator');

        $status = $this->body($this->call('POST', '/cloud/availability'));

        $this->assertFalse($status['availability']['available']);
        $this->assertSame(CloudClosed::CODE, $this->body($this->connect(MockCloud::v2String()))['code']);
        $expires = (int) get_option('_transient_timeout_' . CloudAvailability::TRANSIENT);
        $this->assertGreaterThan(time(), $expires);
        $this->assertLessThanOrEqual(time() + CloudAvailability::FAILURE_TTL, $expires);
    }

    public function test_a_connected_site_is_never_cut_off_by_the_switch(): void
    {
        $this->http->cloud->complete();
        $this->logIn('administrator');
        $this->assertSame(200, $this->connect(MockCloud::v2String())->get_status());
        CloudSwitchHttp::$body = CloudSwitchHttp::CLOSED;
        CloudSwitchHttp::$requests = [];
        delete_transient(CloudAvailability::TRANSIENT);

        $status = $this->body($this->call('GET', '/cloud/status'));
        $again = $this->connect(MockCloud::v2String());
        $tested = $this->call('POST', '/cloud/test');

        $this->assertSame(['available' => true, 'signUpUrl' => null, 'checked' => false], $status['availability']);
        $this->assertSame(200, $again->get_status(), 'A connected site connects again, with a new key.');
        $this->assertTrue($this->body($tested)['success']);
        $this->assertSame([], CloudSwitchHttp::$requests, 'A connected site never asks.');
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
