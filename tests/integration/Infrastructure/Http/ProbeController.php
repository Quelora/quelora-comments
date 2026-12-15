<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\Route;
use RuntimeException;
use WP_REST_Response;

/**
 * Test-only routes with the paths, checks and error bodies of real public routes (specs/public-api.md §1), so the
 * foundation is tested the way route tasks will use it. Bodies are synthetic.
 */
final class ProbeController extends Controller
{
    /**
     * Text of the exception the failing route throws; it must never reach the client or the log.
     */
    public const SECRET = 'SELECT * FROM wp_users WHERE user_email = "someone@example.org"';

    public function __construct(private CacheService $cache, private ProbeState $state)
    {
    }

    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/health',
                fn (ApiRequest $request): WP_REST_Response => $this->json(['status' => 'ok']),
                auth: Route::AUTH_OPTIONAL,
                limiters: []
            ),
            new Route(
                'GET',
                '/config',
                fn (ApiRequest $request): WP_REST_Response => $this->json([
                    'login' => ['loginUrl' => 'https://example.org/wp-login.php'],
                    'description' => 'Café für alle',
                ]),
                limiters: [Limiter::GLOBAL]
            ),
            new Route(
                'GET',
                '/posts/(?P<entity>[^/]+)/thread',
                fn (ApiRequest $request): WP_REST_Response => $this->thread($request),
                auth: Route::AUTH_OPTIONAL,
                guestCache: true
            ),
            new Route(
                'GET',
                '/posts/(?P<entity>[^/]+)/nested',
                fn (ApiRequest $request): WP_REST_Response => null === Input::objectId(
                    Input::query($request->wp, 'commentId')
                ) ? $this->failure('Invalid comment ID') : $this->json(['comments' => []]),
                auth: Route::AUTH_OPTIONAL
            ),
            new Route(
                'PUT',
                '/posts/(?P<entity>[^/]+)/like',
                fn (ApiRequest $request): WP_REST_Response => $this->like($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'POST',
                '/comments/(?P<entity>[^/]+)/comment',
                fn (ApiRequest $request): WP_REST_Response
                    => null === Input::objectId(Input::path($request->wp, 'entity'))
                    ? $this->message(500, 'Invalid entity or comment ID.')
                    : $this->json(['comment' => ['author' => $request->requireUser()->author]], 201),
                auth: Route::AUTH_REQUIRED,
                captcha: true
            ),
            // A pattern declared before a literal of the same shape: the literal must still win.
            new Route(
                'GET',
                '/profile/(?P<name>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->json(['matched' => 'pattern'])
            ),
            new Route(
                'GET',
                '/profile/blocked',
                fn (ApiRequest $request): WP_REST_Response => $this->json(['matched' => 'literal'])
            ),
            new Route(
                'GET',
                '/probe/fail',
                static function (ApiRequest $request): WP_REST_Response {
                    throw new RuntimeException(self::SECRET);
                },
                limiters: []
            ),
        ];
    }

    /**
     * A thread page cached by post version, with the viewer added outside the cached body (as the real thread adds
     * per-user marks).
     */
    private function thread(ApiRequest $request): WP_REST_Response
    {
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            return $this->message(400, 'Invalid entity ID.');
        }
        $body = $this->cache->remember(
            'thread:' . $entity,
            [CacheService::post($entity)],
            60,
            function () use ($entity): array {
                ++$this->state->computed;

                return [
                    'entity' => $entity,
                    'likes' => $this->state->likes[$entity] ?? 0,
                    'comments' => ['total' => 0, 'hasMore' => false, 'list' => [], 'lastCommentId' => null],
                ];
            }
        );
        if (null !== $request->user) {
            $body['viewer'] = $request->user->userId;
        }

        return $this->json($body);
    }

    /**
     * A write that changes what the post's thread shows, so it bumps the post's version.
     */
    private function like(ApiRequest $request): WP_REST_Response
    {
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            return $this->message(400, 'Invalid entity ID.');
        }
        $this->state->likes[$entity] = ($this->state->likes[$entity] ?? 0) + 1;
        $this->cache->bump(CacheService::post($entity));

        return $this->json(['liked' => true, 'likesCount' => $this->state->likes[$entity], 'message' => 'Like added.']);
    }
}
