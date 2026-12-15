<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public;

use Closure;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Integrations\Giphy\GifPage;
use Quelora\Comments\Integrations\Giphy\GifQuery;
use Quelora\Comments\Integrations\Giphy\GifSearch;
use Quelora\Comments\Integrations\Giphy\GiphyFailure;
use Quelora\Comments\Integrations\Giphy\GiphyUnavailable;
use WP_REST_Response;

/**
 * `GET /giphy/search?q=&offset=` and `GET /giphy/trending?offset=` (specs/public-api.md §7, specs/services.md §13):
 * the GIF picker's proxy to Giphy with the site's key, which never leaves the server (decisions D35, D46).
 *
 * As in the original: tenant header, then the global and strict limiters (counted per address in a persistent
 * object cache, decision D70, and otherwise in the rate events table, decision D88), no authentication (the
 * original's optional token was unused), then the answers in this order, each with the original's body:
 *
 * - 400 `Missing required query parameter: q` (search) and 400 `Invalid offset. Allowed values: 0, 40, 80`;
 * - 403 `GIF service disabled` while the administrator's GIF switch (`postConfig.comments.allowGif`) is off, so
 *   the site's key and quota serve only a site that offers GIFs (services.md §13 porting notes; the original had no
 *   such check and the body is the plugin's own);
 * - 403 `{"message": "<text>"}` when an enabled extension does not allow the caller GIFs (specs/gamification.md
 *   §9.4); only then do the routes read the session token;
 * - 503 `GIF service unavailable` without a key;
 * - 502 `Failed to fetch GIFs` / `Failed to fetch trending GIFs` when Giphy gives no usable answer;
 * - 200 `{gifs: [{id, url, title}], hasMore}`, from the cache when the same page was fetched recently.
 */
final class GiphyController extends Controller
{
    /** @var Closure(): bool */
    private Closure $switchedOn;

    /**
     * @param GifSearch       $gifs       Giphy with the site's key, cached.
     * @param Closure(): bool $switchedOn Whether the administrator switched GIFs on (GifSwitch::on()), read per
     *                                    request.
     * @param ExtensionPoints|null $extensions The enabled extensions' GIF checks; null for none.
     */
    public function __construct(
        private GifSearch $gifs,
        Closure $switchedOn,
        private ?ExtensionPoints $extensions = null
    ) {
        $this->switchedOn = $switchedOn;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        // The session token is read only while an extension decides who may use GIFs.
        $auth = null !== $this->extensions && $this->extensions->checksGifs() ? Route::AUTH_OPTIONAL : Route::AUTH_NONE;

        return [
            new Route(
                'GET',
                '/giphy/search',
                fn (ApiRequest $request): WP_REST_Response => $this->search($request),
                auth: $auth,
                rateEvents: true
            ),
            new Route(
                'GET',
                '/giphy/trending',
                fn (ApiRequest $request): WP_REST_Response => $this->trending($request),
                auth: $auth,
                rateEvents: true
            ),
        ];
    }

    /**
     * `searchGifs`.
     */
    private function search(ApiRequest $request): WP_REST_Response
    {
        $params = $request->wp->get_query_params();
        $query = GifQuery::text($params['q'] ?? null);
        if ('' === $query) {
            return $this->error(400, 'Missing required query parameter: q');
        }
        $offset = GifQuery::offset($params['offset'] ?? null);
        if (null === $offset) {
            return $this->invalidOffset();
        }

        return $this->answer($request, fn (): GifPage => $this->gifs->search($query, $offset), 'Failed to fetch GIFs');
    }

    /**
     * `trendingGifs`.
     */
    private function trending(ApiRequest $request): WP_REST_Response
    {
        $offset = GifQuery::offset($request->wp->get_query_params()['offset'] ?? null);
        if (null === $offset) {
            return $this->invalidOffset();
        }

        return $this->answer(
            $request,
            fn (): GifPage => $this->gifs->trending($offset),
            'Failed to fetch trending GIFs'
        );
    }

    /**
     * The page, or the error of the switch, the key or Giphy.
     *
     * @param Closure(): GifPage $page
     */
    private function answer(ApiRequest $request, Closure $page, string $failed): WP_REST_Response
    {
        if (!($this->switchedOn)()) {
            return $this->error(403, 'GIF service disabled');
        }
        $refusal = $this->extensions?->gifRefusal($request->user?->userId);
        if (null !== $refusal) {
            return $this->message(403, $refusal);
        }
        try {
            return $this->json($page()->toArray());
        } catch (GiphyUnavailable) {
            return $this->error(503, 'GIF service unavailable');
        } catch (GiphyFailure) {
            return $this->error(502, $failed);
        }
    }

    /**
     * 400 for an offset other than 0, 40 and 80.
     */
    private function invalidOffset(): WP_REST_Response
    {
        return $this->error(
            400,
            'Invalid offset. Allowed values: ' . implode(', ', GifQuery::allowedOffsets())
        );
    }
}
