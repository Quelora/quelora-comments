<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Http\TransportCipher;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * The admin routes of the mock cloud's dashboard API (specs/cloud-mode.md §3.2, §9), as MockCloud serves them once a
 * site credential is accepted (C1, or C1-min).
 *
 * Answers are the golden fixtures recorded from the reference stack (`tests/contract/fixtures/admin/`), their
 * placeholders filled with synthetic values and compressed as recorded, so the adapter meets the cloud's real shapes
 * (misspelt counters, partial post configuration, whole profile documents with a password hash). The client itself
 * is state: `GET /user/clients` serves it in the transport wrapper, and `PUT /client/update-cid` replaces its `config`
 * wholesale and refuses a module outside the cloud's list with the global error handler's 500, as the reference does.
 *
 * Every route checks the `cid` it names (query, body or path) as `validateCidAccess` does: another client's is a 403.
 */
final class MockCloudAdmin
{
    /** A secret held in the client's `config.login`; must never reach a response of the plugin. */
    public const JWT_SECRET = 'synthetic-mock-cloud-login-jwt-secret';

    /** Provider keys held in the client's `config`. */
    public const TOXICITY_KEY = 'synthetic-mock-cloud-perspective-key';

    public const CAPTCHA_SECRET = 'synthetic-mock-cloud-captcha-secret';

    public const RECAPTCHA_CREDENTIALS = '{"private_key":"synthetic-mock-cloud-recaptcha"}';

    /** Every secret of the mock cloud and of its client; none may reach an answer of the plugin or its log. */
    public const SECRETS = [
        MockCloud::KEY_SECRET,
        MockCloud::WIDGET_SECRET,
        MockCloud::PROVIDER_KEY,
        self::JWT_SECRET,
        self::TOXICITY_KEY,
        self::CAPTCHA_SECRET,
        'synthetic-mock-cloud-recaptcha',
        'synthetic-geo',
        'synthetic-vapid-private',
        'synthetic-smtp-pass',
        '$2b$10$',
    ];

    /** The modules `Client.js` accepts; any other key is "Invalid config keys". */
    private const CLOUD_MODULES = [
        'login', 'moderation', 'toxicity', 'translation', 'geolocation',
        'cors', 'language', 'entityConfig', 'captcha', 'authWidget', 'giphy',
    ];

    /** Method and path pattern => fixture case. */
    private const ROUTES = [
        ['GET', '#^/client/posts$#', 'client/posts'],
        ['GET', '#^/client/post/([^/]+)/([^/]+)/?$#', 'client/post'],
        ['PUT', '#^/client/upsert-post$#', 'client/upsert-post'],
        ['PATCH', '#^/client/trash$#', 'client/trash'],
        ['PATCH', '#^/client/restore$#', 'client/restore'],
        ['GET', '#^/client/posts/([^/]+)/?$#', 'client/post-comments'],
        ['GET', '#^/client/reports$#', 'client/reports'],
        ['PATCH', '#^/client/reports/([^/]+)/resolve$#', 'client/reports-resolve-profile'],
        ['PATCH', '#^/client/comments/([^/]+)/hide$#', 'client/comments-hide'],
        ['PATCH', '#^/client/comments/([^/]+)/unhide$#', 'client/comments-unhide'],
        ['PATCH', '#^/client/users/([^/]+)/ban$#', 'client/users-ban'],
        ['PATCH', '#^/client/users/([^/]+)/unban$#', 'client/users-unban'],
        ['GET', '#^/client/users$#', 'client/users'],
        ['GET', '#^/client/users/([^/]+)/stats$#', 'client/users-stats'],
        ['GET', '#^/client/users/([^/]+)/comments-list$#', 'client/users-comments-list'],
        ['GET', '#^/stats/get$#', 'stats/get'],
        ['GET', '#^/stats/get/posts/list$#', 'stats/posts-list'],
        ['GET', '#^/stats/get/post/([^/]+)$#', 'stats/post'],
        ['GET', '#^/stats/get/moderation-analytics$#', 'stats/moderation-analytics'],
        ['POST', '#^/client/([^/]+)/test-toxicity$#', 'client/test-toxicity'],
        ['PATCH', '#^/client/([^/]+)/quick-setup$#', 'client/quick-setup'],
    ];

    /** Paths whose first parameter is a `cid`. */
    private const CID_IN_PATH = ['#^/client/post/([^/]+)/#', '#^/client/([^/]+)/(test-toxicity|quick-setup)$#'];

    public string $description = 'Mock site';

    /** @var array<mixed> The client's `config`, decrypted (as `decryptConf()` gives it). */
    public array $config;

    /** @var array<mixed> */
    public array $postConfig = ['interaction' => ['allow_likes' => false], 'comments' => ['allowGif' => true]];

    /** @var array<mixed> Sub-objects the plugin never shows. */
    public array $vapid = ['publicKey' => 'synthetic-vapid-public', 'privateKey' => 'synthetic-vapid-private'];

    /** Status and body of the moderation test (the recorded one is the original's 500 crash). */
    public string $moderationAnswer = '{"success":true,"isApproved":false,"reason":"Comment Rejected."}';

    public function __construct(public string $cid)
    {
        $this->config = [
            'login' => [
                'queloraSession' => true,
                'jwtSecret' => self::JWT_SECRET,
                'providers' => ['Google'],
                'providerDetails' => ['Google' => ['clientId' => 'synthetic-client-id', 'clientSecret' => 'x-secret']],
                'loginUrl' => '',
            ],
            'cors' => ['enabled' => true, 'allowedOrigins' => ['https://cloud-site.example.test']],
            'moderation' => [
                'enabled' => true,
                'provider' => 'OpenAI',
                'apiKey' => MockCloud::PROVIDER_KEY,
                'prompt' => 'Judge "{text}".',
                'configJson' => ['model' => 'synthetic-model'],
            ],
            'toxicity' => [
                'enabled' => true,
                'provider' => 'Perspective',
                'thresholds' => ['toxicity' => 0.7],
                'providerDetails' => ['Perspective' => ['apiKey' => self::TOXICITY_KEY, 'url' => '']],
                'configJson' => ['languages' => ['en']],
            ],
            'captcha' => [
                'enabled' => false,
                'provider' => 'turnstile',
                'siteKey' => 'synthetic-site-key',
                'secretKey' => self::CAPTCHA_SECRET,
                'credentialsJson' => self::RECAPTCHA_CREDENTIALS,
            ],
            'geolocation' => ['enabled' => true, 'frontend' => ['provider' => 'ipapi', 'apiKey' => 'synthetic-geo']],
            'language' => ['enabled' => false, 'default' => 'es', 'provider' => '', 'apiKey' => ''],
            'entityConfig' => ['selector' => '.post', 'interactionPlacement' => ['deterministic' => false]],
        ];
    }

    /**
     * The answer to an admin route, or null for a path that is not one.
     *
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    public function answer(string $method, string $path, array $query, ?array $body): ?RemoteResponse
    {
        if ('GET' === $method && '/user/clients' === $path) {
            return $this->clients();
        }
        if ('PUT' === $method && '/client/update-cid' === $path) {
            return $this->save($body ?? []);
        }
        $denied = $this->cidCheck($path, $query, $body);
        if ('POST' === $method && '/client/moderation' === $path) {
            return $denied ?? new RemoteResponse(200, $this->moderationAnswer);
        }
        foreach (self::ROUTES as [$routeMethod, $pattern, $case]) {
            if ($method === $routeMethod && 1 === preg_match($pattern, $path)) {
                if ('client/posts' === $case && 'true' === ($query['deleted'] ?? null)) {
                    $case = 'client/posts-trash';
                }

                return $denied ?? $this->fixture($case);
            }
        }

        return null;
    }

    /**
     * The `cid` a request names must be this client's (`validateCidAccess`); a request that names none is a 400.
     *
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function cidCheck(string $path, array $query, ?array $body): ?RemoteResponse
    {
        $named = $query['cid'] ?? $body['cid'] ?? null;
        foreach (self::CID_IN_PATH as $pattern) {
            if (1 === preg_match($pattern, $path, $match)) {
                $named = rawurldecode($match[1]);
            }
        }
        if (null === $named || '' === $named) {
            return self::json(400, ['success' => false, 'error' => 'CID required']);
        }

        return $this->cid === $named ? null : self::json(403, ['success' => false, 'error' => 'Access denied']);
    }

    /**
     * `GET /user/clients`: `{clients:[…]}`, compressed, sub-objects in the transport wrapper.
     */
    private function clients(): RemoteResponse
    {
        return new RemoteResponse(200, (string) json_encode(MockCloud::compress(['clients' => [$this->client()]])));
    }

    /**
     * `PUT /client/update-cid` as `clientController.js:90-227`: `config` and `postConfig` replaced when given.
     *
     * @param array<mixed> $body
     */
    private function save(array $body): RemoteResponse
    {
        $description = $body['description'] ?? null;
        if (!is_string($description) || '' === trim($description)) {
            return self::json(400, ['success' => false, 'error' => 'Valid description is required']);
        }
        if ($this->cid !== ($body['cid'] ?? null)) {
            return self::json(403, ['success' => false, 'error' => 'Access denied to this client']);
        }
        $config = $this->plain($body['config'] ?? null);
        $postConfig = $this->plain($body['postConfig'] ?? null);
        if (null !== $config) {
            $invalid = array_diff(array_keys($config), self::CLOUD_MODULES);
            if ([] !== $invalid) {
                return self::json(500, ['error' => [
                    'message' => 'Invalid config keys: ' . implode(', ', $invalid),
                    'status' => 500,
                ]]);
            }
            $this->config = $config;
        }
        if (null !== $postConfig) {
            $this->postConfig = $postConfig;
        }
        $this->description = trim($description);
        $client = $this->client();
        unset($client['enterpriseModules'], $client['communityPlugins']);
        $client['resilience'] = null;

        return self::json(200, ['success' => true, 'message' => 'Client updated successfully', 'client' => $client]);
    }

    /**
     * The client as the cloud sends it.
     *
     * @return array<string, mixed>
     */
    private function client(): array
    {
        $wrap = fn (array $value): string => TransportCipher::wrap($value, $this->cid);

        return [
            'cid' => $this->cid,
            'description' => $this->description,
            'apiUrl' => MockCloud::PUBLIC_API,
            'siteUrl' => 'https://cloud-site.example.test',
            'config' => $wrap($this->config),
            'postConfig' => $wrap($this->postConfig),
            'vapid' => $wrap($this->vapid),
            'email' => $wrap(['smtp_pass' => 'synthetic-smtp-pass']),
            'turn' => $wrap([]),
            'nostr' => $wrap([]),
            'p2p' => $wrap([]),
            'resilience' => $wrap([]),
            'enterpriseModules' => [],
            'communityPlugins' => [],
        ];
    }

    /**
     * A sub-object as the cloud's `decryptField` reads it: a wrapper decrypted with the `cid`, an object as it is.
     *
     * @return array<mixed>|null
     */
    private function plain(mixed $value): ?array
    {
        if (is_string($value) && '' !== $value) {
            return TransportCipher::unwrap($value, $this->cid);
        }

        return is_array($value) && [] !== $value ? $value : null;
    }

    /**
     * A recorded answer with its placeholders filled.
     */
    private function fixture(string $case): RemoteResponse
    {
        $file = dirname(__DIR__, 2) . '/contract/fixtures/admin/' . $case . '.json';
        $fixture = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        $body = $this->fill($fixture->response->body);
        $json = 'compressed' === $fixture->response->envelope ? json_encode(MockCloud::compress($body))
            : json_encode($body);

        return new RemoteResponse((int) $fixture->response->status, (string) $json);
    }

    /**
     * The recorded body with synthetic values for the normalizer's placeholders.
     */
    private function fill(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->fill($item), $value);
        }
        if ($value instanceof \stdClass) {
            $filled = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $filled->{$key} = $this->fill($item);
            }

            return $filled;
        }
        if (!is_string($value) || 1 !== preg_match('/^<([a-z-]+)(?::(\d+)|-(\d+))?>$/', $value, $match)) {
            return $value;
        }
        $number = (int) ($match[2] ?? 0) + (int) ($match[3] ?? 0);

        return match ($match[1]) {
            'cid' => $this->cid,
            'oid' => 'f0f0f0f0f0f0f0f0' . sprintf('%08x', $number),
            'hex' => hash('sha256', 'mock-author-' . $number),
            'datetime' => '2026-12-01T10:00:00.000Z',
            'date' => '2026-12-01',
            'bcrypt' => '$2b$10$' . str_repeat('M', 53),
            'fixture-email' => 'member' . $number . '@example.test',
            'aes-cbc' => TransportCipher::wrap([], $this->cid),
            'number' => 1,
            default => $value,
        };
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(int $status, array $body): RemoteResponse
    {
        return new RemoteResponse($status, (string) json_encode($body));
    }
}
