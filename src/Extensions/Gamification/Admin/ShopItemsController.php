<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\Api\Documents;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Shop items (specs/gamification.md §6.11): `GET /gamification/shop/items` (every item, by order), `POST` to create
 * one (201), `PUT /gamification/shop/items/{id}` to change the fields given, `DELETE /gamification/shop/items/{id}`.
 *
 * - An item some member owns keeps its effect and type (their rows would change meaning) and cannot be deleted
 *   (the cloud deleted it and broke the owners' rows, G22): the administrator deactivates it instead.
 * - A frame's new image or shape reaches the members who wear it at once (G25).
 * - Images no item, level or worn frame names any more after a change are deleted (§7.5); uploads never saved in an
 *   item stay until the pack tasks collect them.
 */
final class ShopItemsController extends AdminController
{
    public const PATH = '/gamification/shop/items';

    public const OWNED = 'Item is owned by members: deactivate it instead';

    public const OWNED_EFFECT = 'Item is owned by members: its effect and type cannot change';

    public function __construct(
        private ShopItems $items,
        private ShopItemFields $fields,
        private AssetFolder $assets,
        private ObjectIdGenerator $ids,
        private Clock $clock
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        $item = self::PATH . '/(?P<id>[^/]+)';

        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->json(
                    array_map(
                        static fn (array $row): array => Documents::adminShopItem($row),
                        $this->items->all()
                    )
                )
            ),
            new AdminRoute(
                'POST',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->create($request)
            ),
            new AdminRoute(
                'PUT',
                $item,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->change($request)
            ),
            new AdminRoute(
                'DELETE',
                $item,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->delete($request)
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function create(WP_REST_Request $request): WP_REST_Response
    {
        try {
            $values = $this->fields->values(Input::body($request), null);
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        $id = $this->ids->generate();
        $this->items->insert([
            '_id' => $id,
            'sort_order' => $values['sort_order'] ?? $this->items->nextOrder(),
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ] + $values);

        return $this->json(['success' => true, 'item' => Documents::adminShopItem($this->read($id))], 201);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function change(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'id'));
        $stored = null === $id ? null : $this->items->find($id);
        if (null === $id || null === $stored) {
            return Invalid::notFound('Item not found')->response();
        }
        try {
            $values = $this->fields->values(Input::body($request), $stored);
            $retyped = (isset($values['effectType']) && $values['effectType'] !== $stored['effectType'])
                || (isset($values['type']) && $values['type'] !== $stored['type']);
            if ($retyped && $this->items->isOwned($id)) {
                throw new Invalid(self::OWNED_EFFECT);
            }
        } catch (Invalid $invalid) {
            return $invalid->response();
        }
        if ([] !== $values) {
            $this->items->update($id, $values);
        }
        $row = $this->read($id);
        if (ItemEffect::PROFILE_FRAME === (string) $row['effectType'] && isset($values['metadata'])) {
            $metadata = json_decode((string) $row['metadata'], true);
            if (is_array($metadata) && is_string($metadata['assetUrl'] ?? null)) {
                $this->items->dressWearers($id, $metadata['assetUrl'], (string) ($metadata['shape'] ?? 'CIRCULAR'));
            }
        }
        $this->collect(array_diff(ShopItemFields::images($stored), ShopItemFields::images($row)));

        return $this->json(['success' => true, 'item' => Documents::adminShopItem($row)]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function delete(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'id'));
        $stored = null === $id ? null : $this->items->find($id);
        // An unknown id answers success, as the cloud's deleteOne.
        if (null !== $id && null !== $stored) {
            if ($this->items->isOwned($id)) {
                return (new Invalid(self::OWNED))->response();
            }
            $this->items->delete($id);
            $this->collect(ShopItemFields::images($stored));
        }

        return $this->json(['success' => true, 'message' => 'Item deleted']);
    }

    /**
     * Deletes the images among these that nothing names any more.
     *
     * @param array<string> $paths
     * @throws DatabaseError
     */
    private function collect(array $paths): void
    {
        $paths = array_values($paths);
        if ([] !== $paths) {
            $this->assets->delete($this->items->unreferenced($paths));
        }
    }

    /**
     * An item read back after a write.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function read(string $id): array
    {
        $row = $this->items->find($id);
        if (null === $row) {
            throw new DatabaseError('The item could not be read back.');
        }

        return $row;
    }
}
