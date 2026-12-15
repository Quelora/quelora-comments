<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use Closure;
use Quelora\Comments\Extensions\Gamification\Admin\Invalid;
use Quelora\Comments\Extensions\Gamification\Admin\ShopItemFields;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use RuntimeException;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * Imports one item of a pack's manifest (specs/gamification.md §7.2 "Items", §7.4): checked on its own (a failure
 * counts in `summary.failed` with `{name, error, code}`, and the others go on), then upserted by name, the oldest item
 * of that exact name being overwritten, as the cloud does.
 *
 * The fields are those of the admin route (ShopItemFields, so the same rules hold: the type an effect needs, the
 * metadata of each effect, unsupported effects stored inactive), plus what a pack needs: `assetFile` and `thumbFile`
 * name files under `assets/` that the pack holds, `priceCoins` is required, `order` defaults to 0, and an item owned by
 * members keeps its effect and type (D126 item 7). A frame's two images are stored in the asset folder (content-sniffed
 * PNG, GIF, WebP or JPEG, at most 10 MB and 2048×2048 px); an image identical to the one the item already shows keeps
 * its file, so importing the same pack again changes no path. Other effects show no image, so theirs are not stored.
 * An updated frame reaches the members who wear it (G25), and the images it no longer names are reported for
 * collection.
 */
final class PackItems
{
    /** The item error codes of ShopItemFields' messages. */
    private const CODES = [
        'Invalid item name' => 'invalid_name',
        'Invalid description' => 'invalid_description',
        'Invalid price' => 'invalid_price',
        'Invalid effect type' => 'invalid_effect',
        'Invalid item type' => 'invalid_type',
        'This effect needs a permanent item' => 'invalid_type',
        'This effect needs a consumable item' => 'invalid_type',
        'Invalid category' => 'invalid_category',
        'Invalid active' => 'invalid_active',
        'Invalid order' => 'invalid_order',
        'Invalid metadata' => 'invalid_metadata',
        'Invalid item image' => 'invalid_image',
        'Invalid translations' => 'invalid_translations',
    ];

    /** Largest metadata object of an item, in bytes (§7.2). */
    private const MAX_METADATA_BYTES = 8192;

    /** @var Closure(string): ?string */
    private Closure $extracted;

    /**
     * @param Closure(string): ?string $extracted The extracted copy of an archive file (`assets/…`), or null when the
     *                                            pack has none.
     * @param array<string, int>       $files     The pack's regular files, name => size.
     */
    public function __construct(
        private ShopItems $items,
        private ShopItemFields $fields,
        private AssetFolder $assets,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        private PackLimits $limits,
        private array $files,
        Closure $extracted
    ) {
        $this->extracted = $extracted;
    }

    /**
     * The archive files a manifest item needs extracted: a frame's image and thumbnail, when the pack holds them
     * within the size limit.
     *
     * @param array<string, int> $files The pack's regular files, name => size.
     * @return list<string>
     */
    public static function wanted(mixed $item, array $files, PackLimits $limits): array
    {
        if (!is_array($item) || ItemEffect::PROFILE_FRAME !== ($item['effectType'] ?? null)) {
            return [];
        }
        $wanted = [];
        foreach (['assetFile', 'thumbFile'] as $key) {
            $name = self::entryName($item[$key] ?? null);
            if (null !== $name && isset($files[$name]) && $files[$name] <= $limits->imageBytes) {
                $wanted[] = $name;
            }
        }

        return $wanted;
    }

    /**
     * Imports one item; records the outcome in the run.
     *
     * @param array<string, true> $seen  Names met earlier in the manifest; this item's is added.
     * @param list<string>        $freed Receives the images the item no longer names.
     * @throws DatabaseError The item is not written; the job retries it.
     * @throws RuntimeException When an image cannot be stored (the disk); the job retries it.
     */
    public function import(mixed $raw, PackRun $run, array &$seen, array &$freed): void
    {
        $name = is_array($raw) && is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
        $label = mb_substr($name, 0, 191, 'UTF-8');
        if (!is_array($raw) || JsValue::isList($raw) && [] !== $raw) {
            $run->fail($label, 'invalid_item', 'Invalid item');

            return;
        }
        if ('' !== $name && isset($seen[$name])) {
            $run->fail($label, 'duplicate_item', 'Another item of the pack has this name');

            return;
        }
        if ('' !== $name) {
            $seen[$name] = true;
        }
        $problem = $this->files($raw);
        if (null !== $problem) {
            $run->fail($label, $problem[0], $problem[1]);

            return;
        }
        if (!array_key_exists('priceCoins', $raw) || null === $raw['priceCoins']) {
            $run->fail($label, 'invalid_price', 'Invalid price');

            return;
        }
        $metadata = $raw['metadata'] ?? [];
        if (
            !is_array($metadata) || ([] !== $metadata && JsValue::isList($metadata))
            || strlen((string) wp_json_encode($metadata)) > self::MAX_METADATA_BYTES
        ) {
            $run->fail($label, 'invalid_metadata', 'Invalid metadata');

            return;
        }
        $stored = '' === $name ? null : $this->items->findByName($name);
        $body = ['name' => $name, 'priceCoins' => $raw['priceCoins'], 'effectType' => $raw['effectType'] ?? null];
        // `translations` (§3.13) replace the item's when the manifest gives them; without them an item keeps its own.
        foreach (['description', 'type', 'category', 'active', 'order', 'translations'] as $key) {
            if (array_key_exists($key, $raw)) {
                $body[$key] = $raw[$key];
            }
        }
        if (null === $stored) {
            $body += ['order' => 0, 'category' => 'UTILITY'];
        }
        $new = [];
        if (ItemEffect::PROFILE_FRAME === $body['effectType']) {
            $previous = null === $stored ? [] : (json_decode((string) $stored['metadata'], true) ?: []);
            $asset = $this->image(
                (string) self::entryName($raw['assetFile']),
                $previous['assetUrl'] ?? null,
                $new,
                $run
            );
            $thumb = $this->image(
                (string) self::entryName($raw['thumbFile']),
                $previous['thumbnailUrl'] ?? null,
                $new,
                $run
            );
            if (null === $asset || null === $thumb) {
                $this->assets->delete($new);
                $run->fail($label, 'invalid_image', 'The image is not a PNG, GIF, WebP or JPEG within the limits');

                return;
            }
            $metadata['assetUrl'] = $asset;
            $metadata['thumbnailUrl'] = $thumb;
        }
        $body['metadata'] = $metadata;
        try {
            $values = $this->fields->values($body, $stored);
            if (null !== $stored) {
                $retyped = $values['effectType'] !== $stored['effectType']
                    || ($values['type'] ?? $stored['type']) !== $stored['type'];
                if ($retyped && $this->items->isOwned((string) $stored['_id'])) {
                    $this->assets->delete($new);
                    $run->fail($label, 'owned_item', 'Members own this item: its effect and type cannot change');

                    return;
                }
            }
        } catch (Invalid $invalid) {
            $this->assets->delete($new);
            $message = $invalid->getMessage();
            $run->fail($label, self::CODES[$message] ?? 'invalid_item', $message);

            return;
        }
        try {
            $this->write($values, $stored);
        } catch (Throwable $failure) {
            $this->assets->delete($new);
            throw $failure;
        }
        $run->images['stored'] += count($new);
        if (!ItemEffect::isSupported((string) $values['effectType'])) {
            $run->warn($label, 'unsupported_effect', 'This effect is not supported on this site: imported inactive');
        }
        if (null === $stored) {
            ++$run->summary['inserted'];

            return;
        }
        ++$run->summary['updated'];
        $metadata = json_decode((string) $values['metadata'], true);
        if (ItemEffect::PROFILE_FRAME === $values['effectType'] && is_array($metadata)) {
            $this->items->dressWearers(
                (string) $stored['_id'],
                (string) $metadata['assetUrl'],
                (string) ($metadata['shape'] ?? 'CIRCULAR')
            );
        }
        $freed = array_merge(
            $freed,
            array_values(array_diff(ShopItemFields::images($stored), ShopItemFields::images($values)))
        );
    }

    /**
     * The archive name of a manifest path (relative to `assets/`), or null when it is not a safe one.
     */
    public static function entryName(mixed $path): ?string
    {
        if (!is_string($path) || '' === trim($path)) {
            return null;
        }
        try {
            $name = TarReader::normalName('assets/' . $path);
        } catch (PackRefused) {
            return null;
        }

        // `assets/../x` normalises away from `assets/` only through `..`, which is refused; this keeps the rule plain.
        return str_starts_with($name, 'assets/') ? $name : null;
    }

    /**
     * Why the item's files cannot be used, or null.
     *
     * @param array<string, mixed> $raw
     * @return array{0: string, 1: string}|null
     */
    private function files(array $raw): ?array
    {
        foreach (['assetFile', 'thumbFile'] as $key) {
            if (!array_key_exists($key, $raw) || !is_string($raw[$key]) || '' === trim($raw[$key])) {
                return ['missing_file', "{$key} is required"];
            }
            $name = self::entryName($raw[$key]);
            if (null === $name) {
                return ['invalid_path', "{$key} must name a file under assets/"];
            }
            if (!isset($this->files[$name])) {
                return ['missing_file', "{$key} is not in the pack"];
            }
            if ($this->files[$name] > $this->limits->imageBytes) {
                return ['image_too_large', "{$key} is larger than 10 MB"];
            }
        }

        return null;
    }

    /**
     * The stored path of an archive image: the item's current one when it has the same bytes, else a new copy.
     *
     * @param list<string> $new Receives a newly stored path.
     * @throws RuntimeException
     */
    private function image(string $entry, mixed $current, array &$new, PackRun $run): ?string
    {
        $source = ($this->extracted)($entry);
        if (null === $source) {
            return null;
        }
        if (is_string($current) && $this->assets->exists($current)) {
            $digest = hash_file('sha256', $source);
            if (false !== $digest && $digest === $this->assets->sha256($current)) {
                ++$run->images['reused'];

                return $current;
            }
        }
        $path = $this->assets->storeCopy($source, $this->limits->imageBytes);
        if (null !== $path) {
            $new[] = $path;
        }

        return $path;
    }

    /**
     * Inserts or overwrites the item.
     *
     * @param array<string, int|string|bool|null> $values
     * @param array<string, mixed>|null           $stored
     * @throws DatabaseError
     */
    private function write(array $values, ?array $stored): void
    {
        if (null !== $stored) {
            $this->items->update((string) $stored['_id'], $values);

            return;
        }
        $this->items->insert([
            '_id' => $this->ids->generate(),
            'sort_order' => $values['sort_order'] ?? 0,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ] + $values);
    }
}
