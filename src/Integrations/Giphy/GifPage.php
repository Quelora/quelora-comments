<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

/**
 * One page of GIFs as the widget reads it, `{gifs: [{id, url, title}], hasMore}` (specs/public-api.md §7), built from
 * Giphy's `data` list by the original's `_normalizeGif` (specs/services.md §13.5).
 *
 * Nothing else of Giphy's answer is kept: no pagination, analytics or meta object, where a key could be echoed.
 * Besides, the preview URL loses any `api_key` parameter, and an item that still names the site's key anywhere is
 * dropped, so the key cannot reach the browser through this body. Preview URLs other than http(s) are dropped too.
 *
 * @immutable
 */
final class GifPage
{
    /** Renditions tried for the preview URL, smallest first. */
    private const RENDITIONS = ['fixed_height_small', 'fixed_height', 'original'];

    /**
     * @param list<array{id: string|int, url: string, title: string}> $gifs    Giphy's order, invalid items dropped.
     * @param bool                                                     $hasMore Whether the widget may ask the next
     *                                                                          page.
     */
    private function __construct(public array $gifs, public bool $hasMore)
    {
    }

    /**
     * The page from Giphy's `data` list.
     *
     * @param list<mixed> $data   Giphy's items.
     * @param int         $offset The requested offset, one of GifQuery::allowedOffsets().
     * @param string      $key    The site's Giphy key, which no field may carry.
     */
    public static function fromData(array $data, int $offset, string $key): self
    {
        $gifs = [];
        foreach ($data as $item) {
            $gif = self::normalize($item, $key);
            if (null !== $gif) {
                $gifs[] = $gif;
            }
        }
        $page = intdiv($offset, GifSearch::PAGE_SIZE);

        return new self($gifs, $page < GifSearch::MAX_PAGES - 1 && GifSearch::PAGE_SIZE === count($gifs));
    }

    /**
     * A page stored by toArray(), or null when the value is not one (a missing or foreign transient).
     */
    public static function fromCache(mixed $value): ?self
    {
        if (!is_array($value) || !is_bool($value['hasMore'] ?? null) || !is_array($value['gifs'] ?? null)) {
            return null;
        }
        $gifs = [];
        foreach ($value['gifs'] as $gif) {
            if (
                !is_array($gif)
                || !(is_string($gif['id'] ?? null) || is_int($gif['id'] ?? null))
                || !is_string($gif['url'] ?? null)
                || !is_string($gif['title'] ?? null)
            ) {
                return null;
            }
            $gifs[] = ['id' => $gif['id'], 'url' => $gif['url'], 'title' => $gif['title']];
        }

        return new self($gifs, $value['hasMore']);
    }

    /**
     * The response body, also what the cache stores.
     *
     * @return array{gifs: list<array{id: string|int, url: string, title: string}>, hasMore: bool}
     */
    public function toArray(): array
    {
        return ['gifs' => $this->gifs, 'hasMore' => $this->hasMore];
    }

    /**
     * `_normalizeGif`: `{id, url, title}`, or null for an item without an id, images or preview URL.
     *
     * @return array{id: string|int, url: string, title: string}|null
     */
    private static function normalize(mixed $item, string $key): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $id = $item['id'] ?? null;
        if (!(is_string($id) && '' !== $id) && !(is_int($id) && 0 !== $id)) {
            return null;
        }
        $images = $item['images'] ?? null;
        if (!is_array($images)) {
            return null;
        }
        $url = self::previewUrl($images);
        if (null === $url) {
            return null;
        }
        $title = is_string($item['title'] ?? null) ? $item['title'] : '';
        if ('' !== $key && str_contains($id . "\n" . $url . "\n" . $title, $key)) {
            return null;
        }

        return ['id' => $id, 'url' => $url, 'title' => $title];
    }

    /**
     * The first rendition's URL without any `api_key` parameter, or null when none is an http(s) URL.
     *
     * @param array<mixed> $images Giphy's `images` object.
     */
    private static function previewUrl(array $images): ?string
    {
        foreach (self::RENDITIONS as $rendition) {
            $url = is_array($images[$rendition] ?? null) ? ($images[$rendition]['url'] ?? null) : null;
            if (is_string($url) && '' !== $url) {
                return 1 === preg_match('#^https?://#i', $url) ? UpstreamUrl::without($url, 'api_key') : null;
            }
        }

        return null;
    }
}
