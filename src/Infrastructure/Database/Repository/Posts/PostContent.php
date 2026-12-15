<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * What a Quelora post copies from its WordPress post: the fields of the original plugin's sync payload
 * (`format_post_payload`) as the cloud's `batchUpsertNodes` stored them (specs/data-model.md §3.3), plus the
 * featured image. Text fields are trimmed as the Mongoose `trim` setters do.
 *
 * @immutable
 */
final class PostContent
{
    /**
     * `type` of every post the original sync created.
     */
    public const TYPE_ARTICLE = 'article';

    public ?string $title;

    public ?string $link;

    public ?string $description;

    public string $type;

    /**
     * @param string|null  $title       `get_the_title()`.
     * @param string|null  $link        `get_permalink()`; null when WordPress has none.
     * @param string|null  $description The excerpt without tags.
     * @param string|null  $image       Featured image URL, or null.
     * @param list<string> $tags        Tag names (`metadata.tags`).
     * @param list<string> $categories  Category names (`metadata.categories`).
     * @param string       $language    `metadata.language`: the site locale, as the original sync sent it.
     */
    public function __construct(
        ?string $title,
        ?string $link,
        ?string $description,
        public ?string $image,
        public array $tags,
        public array $categories,
        public string $language
    ) {
        $this->title = null === $title ? null : JsString::trim($title);
        $this->link = null === $link ? null : JsString::trim($link);
        $this->description = null === $description ? null : JsString::trim($description);
        $this->type = self::TYPE_ARTICLE;
    }

    /**
     * The `metadata` keys the sync sets; other keys of a stored `metadata` object are kept (Mongo `$set` on paths).
     *
     * @return array{tags: list<string>, categories: list<string>, language: string}
     */
    public function metadata(): array
    {
        return ['tags' => $this->tags, 'categories' => $this->categories, 'language' => $this->language];
    }
}
