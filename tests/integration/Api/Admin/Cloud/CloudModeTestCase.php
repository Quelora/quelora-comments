<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Cloud\MockCloudHttp;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\MockCloudAdmin;
use WP_REST_Response;

/**
 * The loaded plugin in cloud mode (stage 5.2, specs/cloud-mode.md §3): connected to the mock cloud with a site key
 * over WordPress's HTTP API, the mode set directly (the switch is stage 5.4's). The mock serves the site's own `cid`.
 *
 * Every test also checks that no secret of the cloud reaches the log; responses are checked with assertNoSecret().
 */
abstract class CloudModeTestCase extends AdminRoutesTestCase
{
    protected MockCloudHttp $http;

    protected MockCloud $cloud;

    /** The site's `cid`, as the adapter sends it. */
    protected string $siteCid = '';

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::CLIENT_ID, MockCloud::CID);
        $this->cloud = (new MockCloud(time()))->complete();
        $this->cloud->allowedOrigins = [self::siteOrigin()];
        $this->http = new MockCloudHttp($this->cloud);
        $this->http->register();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-cloud-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);

        $this->logIn('administrator');
        $this->acceptCloudTerms();
        $connected = $this->call('POST', '/cloud/connect', ['connectionString' => MockCloud::v2String()]);
        $this->assertSame(200, $connected->get_status(), 'The site connects to the mock cloud.');
        // The plugin keeps the `cid` it read first in this process (ClientId); the mock serves that one.
        $this->siteCid = (string) $this->body($this->call('GET', '/cloud/status'))['cid'];
        $this->cloud->forSite($this->siteCid);
        $this->cloud->requests = [];
        wp_set_current_user(0);
        update_option(OptionNames::MODE, 'cloud');
    }

    public function tear_down(): void
    {
        $this->http->unregister();
        ini_set('error_log', $this->previousLog);
        $log = (string) file_get_contents($this->log);
        unlink($this->log);
        foreach (MockCloudAdmin::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $log, 'No secret reaches the log.');
        }
        parent::tear_down();
    }

    /**
     * Fails when a response holds a secret of the connection, of the cloud or of its client.
     */
    protected function assertNoSecret(WP_REST_Response ...$responses): void
    {
        foreach ($responses as $response) {
            $json = (string) wp_json_encode($this->body($response));
            foreach (MockCloudAdmin::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $json, 'No cloud secret reaches the browser.');
            }
        }
    }

    /**
     * The requests the mock cloud received, as `METHOD path`.
     *
     * @return list<string>
     */
    protected function cloudCalls(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' '
                . (string) wp_parse_url($request['url'], PHP_URL_PATH),
            $this->cloud->requests
        );
    }

    /**
     * The query of the last request the mock cloud received.
     *
     * @return array<mixed>
     */
    protected function lastQuery(): array
    {
        $last = end($this->cloud->requests);
        parse_str((string) wp_parse_url(false === $last ? '' : $last['url'], PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * The decoded body of the last request the mock cloud received.
     *
     * @return array<mixed>
     */
    protected function lastBody(): array
    {
        $last = end($this->cloud->requests);

        return false === $last ? [] : (array) json_decode((string) $last['body'], true);
    }

    /**
     * Every route the loaded plugin registers under the admin namespace, as method and a path that matches it: `cid`
     * parameters are `local`, job keys an unknown job, other parameters a synthetic id.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected static function adminRoutes(): array
    {
        $routes = [];
        foreach (rest_get_server()->get_routes() as $pattern => $endpoints) {
            if (!str_starts_with($pattern, '/quelora/v1/admin/')) {
                continue;
            }
            $path = (string) preg_replace_callback(
                '#\(\?P<(\w+)>[^)]*\)#',
                static fn (array $match): string => match ($match[1]) {
                    'cid' => 'local',
                    'jobKey' => 'no-such-job',
                    default => 'f0f0f0f0f0f0f0f000000001',
                },
                substr($pattern, strlen('/quelora/v1/admin'))
            );
            $path = str_ends_with($path, '/?') ? substr($path, 0, -2) : $path;
            foreach ($endpoints as $endpoint) {
                foreach (array_keys((array) ($endpoint['methods'] ?? [])) as $method) {
                    $routes[] = [(string) $method, $path];
                }
            }
        }

        return $routes;
    }

    /**
     * The number of rows of each of the plugin's tables: the community data cloud mode must never write.
     *
     * @return array<string, int>
     */
    protected static function communityRows(): array
    {
        global $wpdb;
        $rows = [];
        // A test's census of the plugin's own tables.
        $like = $wpdb->esc_like($wpdb->prefix . 'quelora_') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
        $tables = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
        foreach ($tables as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
            $rows[(string) $table] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        }

        return $rows;
    }

    /**
     * The site's origin, as a browser sends it.
     */
    protected static function siteOrigin(): string
    {
        $parts = (array) wp_parse_url(home_url());

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
