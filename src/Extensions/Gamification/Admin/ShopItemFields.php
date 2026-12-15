<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages go out as JSON, never as HTML.

/**
 * Reads the whitelisted fields of a shop item's admin body (specs/gamification.md §6.11) into its columns: `name`,
 * `description`, `icon`, `priceCoins`, `type`, `effectType`, `category`, `active`, `order`, `metadata`, checked per
 * effect (§9) and kept to the fields the effect uses, and `translations` (§3.13). An item whose effect is not
 * supported locally is stored inactive; a supported effect must have its type (wearables permanent, a freeze
 * consumable).
 */
final class ShopItemFields
{
    /** Highest price (§6.11). */
    public const MAX_PRICE = 1_000_000_000;

    /** Largest length increase of one item (§9). */
    public const MAX_LENGTH_BONUS = 5000;

    /** Largest metadata of an unsupported effect, stored as given (§7.2). */
    private const MAX_METADATA_BYTES = 8192;

    private const ORDER_RANGE = 1_000_000;

    /** @var Closure(string): bool */
    private Closure $imageExists;

    /**
     * @param Closure(string): bool $imageExists Whether a path names an image of the asset folder (§6.12).
     */
    public function __construct(Closure $imageExists)
    {
        $this->imageExists = $imageExists;
    }

    /**
     * The columns of a body, completed with the stored item's values where the body leaves them out.
     *
     * @param array<string, mixed>      $body
     * @param array<string, mixed>|null $stored The item being changed; null for a new one.
     * @return array<string, int|string|bool|null> Columns to write.
     * @throws Invalid
     */
    public function values(array $body, ?array $stored): array
    {
        $create = null === $stored;
        $values = [];
        if ($create || array_key_exists('name', $body)) {
            $values['name'] = Fields::text($body['name'] ?? null, 1, 191, 'Invalid item name');
        }
        if (array_key_exists('description', $body)) {
            $values['description'] = Fields::optionalText($body['description'], 1000, 'Invalid description');
        }
        if (array_key_exists('icon', $body)) {
            $values['icon'] = Fields::optionalText($body['icon'], 16, 'Invalid icon');
        }
        if (array_key_exists('translations', $body)) {
            // The whole object: it replaces the stored one (§3.13).
            $values['translations'] = Fields::translationsColumn(ContentTranslations::ITEM, $body['translations']);
        }
        if ($create || array_key_exists('priceCoins', $body)) {
            $values['priceCoins'] = Fields::integer($body['priceCoins'] ?? null, 0, self::MAX_PRICE, 'Invalid price');
        }
        if ($create || array_key_exists('effectType', $body)) {
            $values['effectType'] = Fields::oneOf($body['effectType'] ?? null, ItemEffect::ALL, 'Invalid effect type');
        }
        $effect = (string) ($values['effectType'] ?? $stored['effectType']);
        if (array_key_exists('type', $body)) {
            $values['type'] = Fields::oneOf($body['type'], ItemEffect::TYPES, 'Invalid item type');
        } elseif ($create) {
            $values['type'] = ItemEffect::requiredType($effect) ?? ItemEffect::PERMANENT;
        }
        $type = (string) ($values['type'] ?? $stored['type']);
        $required = ItemEffect::requiredType($effect);
        if (null !== $required && $required !== $type) {
            throw new Invalid('PERMANENT' === $required
                ? 'This effect needs a permanent item'
                : 'This effect needs a consumable item');
        }
        if (array_key_exists('category', $body)) {
            $values['category'] = Fields::oneOf($body['category'], ItemEffect::CATEGORIES, 'Invalid category');
        } elseif ($create) {
            $values['category'] = 'UTILITY';
        }
        if (array_key_exists('active', $body)) {
            $values['active'] = Fields::boolean($body['active'], 'Invalid active');
        } elseif ($create) {
            $values['active'] = true;
        }
        if (!ItemEffect::isSupported($effect)) {
            // Stored for round trips, never sold (§9.6).
            $values['active'] = false;
        }
        if (array_key_exists('order', $body)) {
            $range = self::ORDER_RANGE;
            $values['sort_order'] = Fields::integer($body['order'], -$range, $range, 'Invalid order');
        }
        if ($create || array_key_exists('metadata', $body) || isset($values['effectType'])) {
            $metadata = array_key_exists('metadata', $body)
                ? $body['metadata']
                : (null === $stored ? [] : (json_decode((string) $stored['metadata'], true) ?? []));
            $values['metadata'] = self::encode($this->metadata($effect, $metadata));
        }

        return $values;
    }

    /**
     * The metadata of an effect (§9), with only the fields it uses.
     *
     * @return array<string, mixed>
     * @throws Invalid
     */
    public function metadata(string $effect, mixed $value): array
    {
        $fields = Fields::object($value ?? [], 'Invalid metadata');
        switch ($effect) {
            case ItemEffect::PROFILE_FRAME:
                $metadata = ['assetUrl' => $this->image($fields['assetUrl'] ?? null)];
                $thumb = $fields['thumbnailUrl'] ?? null;
                if (null !== $thumb && '' !== $thumb) {
                    $metadata['thumbnailUrl'] = $this->image($thumb);
                }
                $shape = $fields['shape'] ?? 'CIRCULAR';
                $metadata['shape'] = Fields::oneOf($shape, ['CIRCULAR', 'SQUARED'], 'Invalid metadata');

                return $metadata;
            case ItemEffect::CHAR_LIMIT_INCREASE:
                $bonus = $fields['value'] ?? null;

                return ['value' => Fields::integer($bonus, 1, self::MAX_LENGTH_BONUS, 'Invalid metadata')];
            case ItemEffect::NICKNAME_COLOR:
                $color = $fields['value'] ?? null;
                if (!is_string($color) || 1 !== preg_match('/^#[0-9A-Fa-f]{6}$/D', $color)) {
                    throw new Invalid('Invalid metadata');
                }

                return ['value' => strtoupper($color)];
            case ItemEffect::UNLOCK_MEDIA_GIF:
                return ['value' => true];
            case ItemEffect::STREAK_FREEZE:
                // Stored, unused: one use is one freeze (§9.5).
                return ['value' => Fields::integer($fields['value'] ?? 1, 1, 1000, 'Invalid metadata')];
            default:
                // Kept for round trips, without an image from another host (security review S-26).
                $fields = AssetFolder::localImagesOnly($fields);
                if (strlen(self::encode($fields)) > self::MAX_METADATA_BYTES) {
                    throw new Invalid('Invalid metadata');
                }

                return $fields;
        }
    }

    /**
     * The images an item's metadata names (its frame and thumbnail).
     *
     * @param array<string, mixed> $item A row of `quelora_gamification_shop_items`.
     * @return list<string>
     */
    public static function images(array $item): array
    {
        $metadata = json_decode((string) ($item['metadata'] ?? ''), true);
        if (!is_array($metadata)) {
            return [];
        }

        return array_values(array_filter(
            [$metadata['assetUrl'] ?? null, $metadata['thumbnailUrl'] ?? null],
            static fn (mixed $path): bool => is_string($path) && '' !== $path
        ));
    }

    /**
     * A stored metadata object.
     *
     * @param array<string, mixed> $metadata
     */
    public static function encode(array $metadata): string
    {
        return [] === $metadata
            ? '{}'
            : (string) wp_json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * An image path of the asset folder.
     *
     * @throws Invalid
     */
    private function image(mixed $path): string
    {
        if (!is_string($path) || !($this->imageExists)($path)) {
            throw new Invalid('Invalid item image');
        }

        return $path;
    }
}
