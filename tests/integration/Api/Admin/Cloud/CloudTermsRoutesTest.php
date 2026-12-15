<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Cloud\MockCloudHttp;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The acceptance of Quelora Cloud's Terms of Service and Privacy Policy (decision D149) through the loaded plugin's
 * routes, a site in local mode, over WordPress's HTTP API and the mock cloud: only an administrator accepts, what is
 * stored, and that no route sends anything to the cloud, or starts what is made for it, before the acceptance or
 * after a newer version of the terms.
 */
final class CloudTermsRoutesTest extends AdminRoutesTestCase
{
    private MockCloudHttp $http;

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::CLIENT_ID, MockCloud::CID);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        delete_option(OptionNames::CLOUD_TERMS);
        delete_option(OptionNames::CLOUD_MIGRATION);
        $cloud = (new MockCloud(time()))->complete();
        $cloud->allowedOrigins = [self::siteOrigin()];
        $this->http = new MockCloudHttp($cloud);
        $this->http->register();
    }

    public function tear_down(): void
    {
        $this->http->unregister();
        parent::tear_down();
    }

    public function test_only_an_administrator_accepts(): void
    {
        foreach (['editor', 'author', 'subscriber'] as $role) {
            $this->logIn($role);
            $this->assertSame(403, $this->call('POST', '/cloud/terms', self::versions())->get_status(), $role);
        }
        wp_set_current_user(0);
        $this->assertSame(401, $this->call('POST', '/cloud/terms', self::versions())->get_status());
        $this->assertFalse(get_option(OptionNames::CLOUD_TERMS));
    }

    public function test_accepting_records_the_versions_the_time_and_the_administrator(): void
    {
        $admin = $this->logIn('administrator');
        wp_update_user(['ID' => $admin, 'display_name' => 'Site Owner']);
        $before = $this->body($this->call('GET', '/cloud/status'))['terms'];
        $this->assertSame(
            [
                'termsUrl' => CloudLegal::TERMS_URL,
                'privacyUrl' => CloudLegal::PRIVACY_URL,
                'termsVersion' => CloudLegal::TERMS_VERSION,
                'privacyVersion' => CloudLegal::PRIVACY_VERSION,
                'current' => false,
                'accepted' => null,
            ],
            $before
        );

        $start = time();
        $accepted = $this->call('POST', '/cloud/terms', self::versions());

        $this->assertSame(200, $accepted->get_status());
        $stored = get_option(OptionNames::CLOUD_TERMS);
        $this->assertSame(CloudLegal::TERMS_VERSION, $stored['termsVersion']);
        $this->assertSame(CloudLegal::PRIVACY_VERSION, $stored['privacyVersion']);
        $this->assertSame($admin, $stored['userId']);
        $this->assertGreaterThanOrEqual($start, $stored['acceptedAt']);
        $this->assertLessThanOrEqual(time(), $stored['acceptedAt']);
        $terms = $this->body($accepted)['terms'];
        $this->assertTrue($terms['current']);
        $this->assertSame('Site Owner', $terms['accepted']['userName']);
        $this->assertSame($admin, $terms['accepted']['userId']);
        $this->assertSame([], $this->http->cloud->requests, 'Accepting calls nothing.');
        $this->assertNotContains(
            CloudTermsRequired::CODE,
            $this->body($this->call('GET', '/cloud/status'))['switchToCloud']['blockers']
        );
    }

    public function test_versions_other_than_the_current_ones_are_refused(): void
    {
        $this->logIn('administrator');

        $missing = $this->call('POST', '/cloud/terms', ['termsVersion' => CloudLegal::TERMS_VERSION]);
        $outdated = $this->call('POST', '/cloud/terms', ['termsVersion' => '2000-01-01'] + self::versions());

        $this->assertSame(400, $missing->get_status());
        $this->assertSame('invalid_terms', $this->body($missing)['code']);
        $this->assertSame(409, $outdated->get_status());
        $this->assertSame('terms_outdated', $this->body($outdated)['code']);
        $this->assertFalse(get_option(OptionNames::CLOUD_TERMS));
    }

    public function test_without_the_acceptance_nothing_leaves_the_site_and_nothing_starts(): void
    {
        $this->logIn('administrator');
        $refused = [
            ['POST', '/cloud/connect', ['connectionString' => MockCloud::v2String()]],
            ['POST', '/cloud/export', []],
            ['POST', '/cloud/export/retry', []],
            ['POST', '/cloud/migration', []],
            ['POST', '/cloud/migration/export', []],
            ['POST', '/cloud/migration/upload', []],
            ['POST', '/cloud/mode', ['mode' => 'cloud']],
        ];

        foreach ($refused as [$method, $path, $body]) {
            $response = $this->call($method, $path, $body);
            $this->assertSame(409, $response->get_status(), "{$method} {$path}");
            $this->assertSame(CloudTermsRequired::CODE, $this->body($response)['code'], "{$method} {$path}");
            $this->assertSame(CloudTermsRequired::MESSAGE, $this->body($response)['error']);
        }

        $status = $this->body($this->call('GET', '/cloud/status'));
        $this->assertFalse($status['connected']);
        $this->assertFalse($status['terms']['current']);
        $this->assertSame(CloudTermsRequired::CODE, $status['switchToCloud']['blockers'][0]);
        $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));
        $this->assertFalse(get_option(OptionNames::CLOUD_MIGRATION));
        $this->assertSame('idle', $this->body($this->call('GET', '/cloud/export'))['export']['status']);
        $this->assertSame([], $this->http->cloud->requests, 'Not even the credentials check.');

        // Accepted, connecting works.
        $this->assertSame(200, $this->call('POST', '/cloud/terms', self::versions())->get_status());
        $this->assertSame(
            200,
            $this->call('POST', '/cloud/connect', ['connectionString' => MockCloud::v2String()])->get_status()
        );
        $this->assertNotSame([], $this->http->cloud->requests);
    }

    public function test_a_newer_version_of_the_terms_asks_again(): void
    {
        $this->logIn('administrator');
        $this->call('POST', '/cloud/terms', self::versions());
        $this->assertSame(
            200,
            $this->call('POST', '/cloud/connect', ['connectionString' => MockCloud::v2String()])->get_status()
        );
        // The site accepted an older version: the plugin now asks for a newer one.
        $stored = get_option(OptionNames::CLOUD_TERMS);
        update_option(OptionNames::CLOUD_TERMS, ['termsVersion' => '2000-01-01'] + $stored);
        $this->http->cloud->requests = [];

        $test = $this->call('POST', '/cloud/test');
        $start = $this->call('POST', '/cloud/migration');

        $this->assertSame(CloudTermsRequired::CODE, $this->body($test)['code']);
        $this->assertSame(CloudTermsRequired::CODE, $this->body($start)['code']);
        $this->assertSame([], $this->http->cloud->requests);
        $terms = $this->body($this->call('GET', '/cloud/status'))['terms'];
        $this->assertFalse($terms['current']);
        $this->assertSame('2000-01-01', $terms['accepted']['termsVersion'], 'Who accepted what stays shown.');
        $this->assertSame(200, $this->call('DELETE', '/cloud/connect')->get_status(), 'Disconnecting needs nothing.');

        $this->call('POST', '/cloud/terms', self::versions());
        $this->assertTrue($this->body($this->call('GET', '/cloud/status'))['terms']['current']);
    }

    private static function siteOrigin(): string
    {
        $parts = (array) wp_parse_url(home_url());

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * The versions this release asks for, as the Cloud tab sends them.
     *
     * @return array{termsVersion: string, privacyVersion: string}
     */
    private static function versions(): array
    {
        return ['termsVersion' => CloudLegal::TERMS_VERSION, 'privacyVersion' => CloudLegal::PRIVACY_VERSION];
    }
}
