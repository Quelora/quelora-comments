<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Closure;
use Quelora\Comments\Extensions\Gamification\Engine\Members;
use Quelora\Comments\Extensions\Gamification\Shop\Inventories;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;
use Quelora\Comments\Extensions\Gamification\Shop\Store;
use Quelora\Comments\Extensions\Gamification\Shop\StoreRefused;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Throwable;
use WP_REST_Response;

/**
 * The shop and the member's items (specs/gamification.md §5.6–§5.11), registered only while the extension is on and
 * the site is local (§5.1):
 *
 * - `GET /gamification/shop`: the items for sale and the currency, in the cloud's double nesting (G32);
 * - `GET /gamification/inventory`: the member's items, oldest first, each with its shop item;
 * - `POST /gamification/buy` `{itemId}`, `POST /gamification/equip`, `/unequip`, `/use` `{inventoryId}`: the store's
 *   transactions (Store). Equip and unequip change what the member's profile objects show (frames and the name
 *   color, §8.4), so they bump the member's profile cache version.
 *
 * The token is required (§5.1). A refusal answers `400 {"success": false, "message": <the cloud's text>}`; an
 * unexpected failure `500 {"message": "Internal Server Error"}`.
 */
final class ShopController extends Controller
{
    public const SHOP = '/gamification/shop';
    public const INVENTORY = '/gamification/inventory';
    public const BUY = '/gamification/buy';
    public const EQUIP = '/gamification/equip';
    public const UNEQUIP = '/gamification/unequip';
    public const USE = '/gamification/use';

    /** @var Closure(): bool */
    private Closure $gifUnlock;

    /** @var Closure(string): void */
    private Closure $report;

    /**
     * @param Closure(): bool       $gifUnlock Whether the site requires the GIF unlock, so the shop sells it (§9.4).
     * @param Closure(string): void $report    Receives a line about an unexpected failure (no personal data).
     */
    public function __construct(
        private Members $members,
        private ShopItems $items,
        private Inventories $inventories,
        private Store $store,
        private MemberState $state,
        private CacheService $cache,
        private Clock $clock,
        Closure $gifUnlock,
        Closure $report
    ) {
        $this->gifUnlock = $gifUnlock;
        $this->report = $report;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        $routes = [
            new Route(
                'GET',
                self::SHOP,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    'shop',
                    fn (): WP_REST_Response => $this->shop($request)
                ),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                self::INVENTORY,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    'inventory',
                    fn (): WP_REST_Response => $this->inventory($request)
                ),
                auth: Route::AUTH_REQUIRED
            ),
        ];
        $writes = [self::BUY => 'buy', self::EQUIP => 'equip', self::UNEQUIP => 'unequip', self::USE => 'use'];
        foreach ($writes as $path => $action) {
            $routes[] = new Route(
                'POST',
                $path,
                fn (ApiRequest $request): WP_REST_Response => $this->guarded(
                    $action,
                    fn (): WP_REST_Response => $this->write($action, $request)
                ),
                auth: Route::AUTH_REQUIRED
            );
        }

        return $routes;
    }

    /**
     * `GET /gamification/shop`.
     */
    private function shop(ApiRequest $request): WP_REST_Response
    {
        $language = $this->members->reader($request->requireUser()->author)->language;

        return $this->json(['items' => [
            'items' => array_map(
                static fn (array $row): array => Documents::shopItem($row, $language),
                $this->items->listed(($this->gifUnlock)())
            ),
            'currency' => $this->state->currency($language),
        ]]);
    }

    /**
     * `GET /gamification/inventory`.
     */
    private function inventory(ApiRequest $request): WP_REST_Response
    {
        $reader = $this->members->reader($request->requireUser()->author);
        $rows = null === $reader->profileId ? [] : $this->inventories->ofMember($reader->profileId);
        $language = $reader->language;

        return $this->json(['inventory' => array_map(
            static fn (array $entry): array => Documents::inventoryRow($entry['row'], $entry['item'], $language),
            $rows
        )]);
    }

    /**
     * A purchase, equip, unequip or use.
     */
    private function write(string $action, ApiRequest $request): WP_REST_Response
    {
        $reader = $this->members->reader($request->requireUser()->author);
        $profileId = $reader->profileId;
        $language = $reader->language;
        $body = Input::body($request->wp);
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        try {
            if ('buy' === $action) {
                if (null === $profileId) {
                    throw StoreRefused::because(StoreRefused::INSUFFICIENT);
                }
                $bought = $this->store->buy(
                    $profileId,
                    Input::objectId($body['itemId'] ?? null),
                    ($this->gifUnlock)(),
                    $now
                );

                return $this->json([
                    'success' => true,
                    'balance' => $bought['balance'],
                    'item' => Documents::shopItem($bought['item'], $language),
                    'currency' => $this->state->currency($language),
                ]);
            }
            $inventoryId = Input::objectId($body['inventoryId'] ?? null);
            if ('use' === $action) {
                if (null === $profileId) {
                    throw StoreRefused::because(StoreRefused::NOT_AVAILABLE);
                }
                $used = $this->store->use($profileId, $inventoryId, $now);

                return $this->json(['success' => true, 'remaining' => $used['remaining'], 'effect' => $used['effect']]);
            }
            if (null === $profileId) {
                throw StoreRefused::because(StoreRefused::NOT_IN_INVENTORY);
            }
            $changed = 'equip' === $action
                ? $this->store->equip($profileId, $inventoryId, $now)
                : $this->store->unequip($profileId, $inventoryId, $now);
            // Frames and the name color in the member's profile objects (§8.4), and their public stats.
            $this->cache->bump(CacheService::profile($profileId));

            return $this->json([
                'success' => true,
                ('equip' === $action ? 'equipped' : 'unequipped') => Documents::inventoryRow(
                    $changed['row'],
                    $changed['item'],
                    $language
                ),
            ]);
        } catch (StoreRefused $refused) {
            return new WP_REST_Response(['success' => false, 'message' => $refused->getMessage()], 400);
        }
    }

    /**
     * Runs a request; an unexpected failure is logged (class and place) and answers `500 {"message": "Internal
     * Server Error"}` (§5.1).
     *
     * @param Closure(): WP_REST_Response $work
     */
    private function guarded(string $what, Closure $work): WP_REST_Response
    {
        try {
            return $work();
        } catch (Throwable $failure) {
            ($this->report)(sprintf(
                'Quelora Comments: gamification %s failed (%s at %s:%d)',
                $what,
                get_class($failure),
                $failure->getFile(),
                $failure->getLine()
            ));

            return $this->message(500, 'Internal Server Error');
        }
    }
}
