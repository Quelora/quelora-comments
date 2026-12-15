<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Repository\ReadCountRepository;
use Quelora\Comments\Infrastructure\Database\Repository\RecentWrites;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Access\AccessSettings;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\ClientHeader;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\HttpCaching;
use Quelora\Comments\Infrastructure\Http\PublicApi;
use Quelora\Comments\Infrastructure\Http\RateLimit\CounterStore;
use Quelora\Comments\Infrastructure\Http\RateLimit\EventRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\IpRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateLimiting;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteRateLimiter;
use Quelora\Comments\Infrastructure\Http\RequestPipeline;
use Quelora\Comments\Infrastructure\Http\RouteRegistrar;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Domain\Identity\IdentityTestCase;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;
use Quelora\Comments\Tests\Unit\Doubles\PassingCaptcha;
use Spy_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

/**
 * Builds the public API as Plugin does, with ProbeController's test-only routes, on a chosen object cache: the
 * test site's own (not persistent) or the in-memory persistent double, so tests run both ways (decision D70).
 *
 * Each newRequest() builds a new service graph on the same backend, as the next HTTP request would.
 */
abstract class HttpTestCase extends IdentityTestCase
{
    protected const CLIENT_ID = 'QU-TEST0001-ABCDE';

    protected const IP = '203.0.113.7';

    protected const ENTITY = '3b97acffd5c638ce8414733d';

    protected FixedClock $clock;

    protected ProbeState $state;

    protected ObjectCache $backend;

    protected CaptchaCheck $captcha;

    /**
     * APCu's counters for the read limits (decision D140): null as on a site without APCu; a test sets a double.
     */
    protected ?CounterStore $apcu = null;

    /**
     * The client address of the next requests.
     */
    protected string $clientIp = self::IP;

    /**
     * Draws of the read limiter's sampling (decision D140), in turn: the first of every `rate` draws is 1, so one
     * sampled read in `rate` writes, starting with the first, and the counts are exact at multiples of the rate.
     */
    protected int $readDraws = 0;

    /**
     * Lines the pipeline reported (error_log in production).
     *
     * @var list<string>
     */
    protected array $reports = [];

    private ?PublicApi $api = null;

    /**
     * What wp_using_ext_object_cache() said before useDropInCache(), to restore; null when it was not called.
     */
    private ?bool $usedExtCache = null;

    public function set_up(): void
    {
        parent::set_up();
        // At the start of a minute, so the 2 s and 60 s windows start together and retry times are exact.
        $this->clock = new FixedClock(intdiv($this->now, 60) * 60000);
        $this->state = new ProbeState();
        $this->captcha = new PassingCaptcha();
        $this->reports = [];
        update_option(OptionNames::CLIENT_ID, self::CLIENT_ID);
        $this->withoutTheLoadedPluginsRoutes();
        $this->useCache(new WordPressObjectCache());
    }

    public function tear_down(): void
    {
        if (null !== $this->usedExtCache) {
            wp_using_ext_object_cache($this->usedExtCache);
            $this->usedExtCache = null;
        }
        $this->api?->unregister();
        $this->api = null;
        $GLOBALS['wp_rest_server'] = null;
        parent::tear_down();
    }

    /**
     * Serves the next requests with this backend.
     */
    protected function useCache(ObjectCache $backend): void
    {
        $this->backend = $backend;
        $this->newRequest();
    }

    /**
     * Switches the site to a persistent object cache (the in-memory double).
     */
    protected function usePersistentCache(): InMemoryPersistentCache
    {
        $cache = new InMemoryPersistentCache($this->clock);
        $this->useCache($cache);

        return $cache;
    }

    /**
     * Switches the site to a persistent object cache as a drop-in does (docs/performance.md): WordPress's own object
     * cache, reported as external, so the plugin's WordPressObjectCache keeps pages, version keys and rate-limit
     * counters with `wp_cache_*`. The test process keeps WordPress's cache across the requests a test builds, as Redis
     * or Memcached keep it across HTTP requests (WordPress's test case flushes it between tests). Unlike them it
     * ignores lifetimes: a test that waits for an expiry uses usePersistentCache().
     */
    protected function useDropInCache(): void
    {
        $this->usedExtCache ??= (bool) wp_using_ext_object_cache(true);
        $this->assertTrue((new WordPressObjectCache())->isPersistent());
        $this->useCache(new WordPressObjectCache());
    }

    /**
     * The test site itself has no object-cache drop-in: its own cache is the non-persistent case.
     */
    protected function assertNoPersistentCache(): void
    {
        $this->assertFalse((new WordPressObjectCache())->isPersistent(), 'The test site has no object-cache drop-in.');
    }

    /**
     * Builds the API again, as the next HTTP request does: per-request memos start empty, the backend stays.
     */
    protected function newRequest(): void
    {
        $this->api?->unregister();
        $tables = new TableRegistry($this->db()->prefix);
        $access = new AccessSettings(new WordPressOptionStore());
        $ip = $this->clientIp;
        $pipeline = new RequestPipeline(
            new ClientHeader(new ClientId(new WordPressOptionStore())),
            new RateLimiting(
                $this->backend,
                new IpRateLimiter($this->backend, $this->clock),
                new WriteRateLimiter(new RecentWrites($this->db(), $tables), $this->clock),
                new EventRateLimiter(new RateEventRepository($this->db(), $tables), $this->clock)
            ),
            $this->authenticator(),
            $this->captcha,
            new HttpCaching(),
            static fn (): string => $ip,
            function (string $line): void {
                $this->reports[] = $line;
            },
            null,
            new BlockList($access, fn (): int => intdiv($this->clock->now, 1000)),
            new ReadLimiter(
                $this->backend,
                $this->apcu,
                new ReadCountRepository($this->db(), $tables),
                static fn () => $access->readLimits(),
                $this->clock,
                fn (int $rate): int => ($this->readDraws++ % $rate) + 1
            )
        );
        $this->api = new PublicApi(new RouteRegistrar($pipeline));
        foreach ($this->controllers($tables) as $controller) {
            $this->api->add($controller);
        }
        $this->api->register();
        // The next rest_get_server() runs rest_api_init again with these routes.
        $GLOBALS['wp_rest_server'] = null;
    }

    /**
     * The controllers under test, built for each request on the current backend and clock: the probe routes here.
     *
     * @return list<Controller>
     */
    protected function controllers(TableRegistry $tables): array
    {
        return [new ProbeController(new CacheService($this->backend), $this->state)];
    }

    /**
     * Unhooks the routes of the plugin the test suite loaded: it registers first, so a real route would answer in
     * place of the one under test, on the site's cache and with that instance's memos. WP_UnitTestCase restores
     * the hooks after the test.
     */
    private function withoutTheLoadedPluginsRoutes(): void
    {
        global $wp_filter;
        if (!isset($wp_filter['rest_api_init'])) {
            return;
        }
        foreach ($wp_filter['rest_api_init']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof RouteRegistrar) {
                    remove_action('rest_api_init', $function, $priority);
                }
            }
        }
    }

    /**
     * Dispatches a request in-process. `X-Client-Id` is this site's unless the headers set it (null drops it).
     *
     * @param string                     $path    Path under /quelora/v1, with an optional query string.
     * @param array<string, string|null> $headers
     * @param array<string, mixed>|null  $body    JSON body.
     */
    protected function dispatch(
        string $method,
        string $path,
        array $headers = [],
        ?array $body = null
    ): WP_REST_Response {
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
        $request = new WP_REST_Request($method, '/quelora/v1' . $route);
        parse_str($query, $params);
        $request->set_query_params($params);
        foreach ($headers + ['X-Client-Id' => self::CLIENT_ID] as $name => $value) {
            if (null !== $value) {
                $request->set_header($name, $value);
            }
        }
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    }

    /**
     * Serves a request as WordPress does over HTTP (WP_REST_Server::serve_request), capturing what would be sent.
     *
     * @param array<string, string|null> $headers As for dispatch().
     * @return array{status: int|null, headers: array<string, string>, body: string}
     */
    protected function serve(string $method, string $path, array $headers = []): array
    {
        $spy = static fn (): string => Spy_REST_Server::class;
        add_filter('wp_rest_server_class', $spy);
        $GLOBALS['wp_rest_server'] = null;
        $savedServer = $_SERVER;
        $savedGet = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- saved for restoring.
        try {
            $server = rest_get_server();
            [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
            parse_str($query, $params);
            $_GET = $params; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the request's query.
            $_SERVER['REQUEST_METHOD'] = $method;
            foreach ($headers + ['X-Client-Id' => self::CLIENT_ID] as $name => $value) {
                if (null !== $value) {
                    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
                }
            }
            $server->serve_request('/quelora/v1' . $route);
        } finally {
            $_SERVER = $savedServer;
            $_GET = $savedGet; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restoring.
            remove_filter('wp_rest_server_class', $spy);
            $GLOBALS['wp_rest_server'] = null;
        }

        return ['status' => $server->status, 'headers' => $server->sent_headers, 'body' => $server->sent_body];
    }

    /**
     * A user with a token and a profile, as after their first interaction.
     *
     * @return array{token: string, author: string, profileId: string}
     */
    protected function member(): array
    {
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);
        wp_set_current_user(0);
        $author = hash('sha256', (string) $userId);
        $profileId = substr(hash('sha256', 'profile-' . $userId), 0, 24);
        $now = SqlDateTime::fromMilliseconds($this->clock->now);
        (new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock))->insert(
            new ProfileRecord($profileId, $author, 'member' . $userId, $now, $now, $now, $now, $now, wpUserId: $userId)
        );

        return ['token' => $token, 'author' => $author, 'profileId' => $profileId];
    }

    /**
     * Stores likes by the profile, created at the given time (epoch milliseconds).
     */
    protected function likesBy(string $profileId, int $count, int $at): void
    {
        $table = (new TableRegistry($this->db()->prefix))->name(TableRegistry::PROFILE_LIKES);
        for ($i = 0; $i < $count; ++$i) {
            $this->db()->insert($table, [
                '_id' => substr(hash('sha256', $profileId . ':' . $at . ':' . $i), 0, 24),
                'profile_id' => $profileId,
                'fk_id' => substr(hash('sha256', 'target:' . $at . ':' . $i), 0, 24),
                'fk_type' => 'comment',
                'created_at' => SqlDateTime::fromMilliseconds($at),
            ]);
        }
    }

    /**
     * The decoded JSON body as the widget sees it.
     */
    protected function body(WP_REST_Response $response): mixed
    {
        return json_decode((string) wp_json_encode(rest_get_server()->response_to_data($response, false)), true);
    }

    protected function db(): wpdb
    {
        global $wpdb;

        return $wpdb;
    }
}
