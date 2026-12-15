<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Closure;
use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Cloud\Export\ExtendedJson as Json;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use stdClass;

/**
 * `quelora_posts` → `posts` (specs/data-model.md §3.1, §15.1). Not exported: `wp_post_id` and
 * `deletion_movedBy_wp_user_id` (local only). `moreCommentsRef` and `metadata` default to `[]` and `{}`.
 *
 * `config` is the post's **effective** configuration (D71: defaults ← the site's post configuration ← the post's own
 * overrides, sanitized), the whole tree: a local post stores only its overrides and inherits the rest, but the cloud
 * has no inheritance (it copies the tenant's `postConfig` into each post it creates, and its readers, P6 among them,
 * read `config.interaction` and the other sections without a fallback), so the package carries what the post does.
 */
final class PostMapper implements DocumentMapper
{
    /** @var Closure(): array<mixed> */
    private Closure $site;

    /** @var array<mixed>|null */
    private ?array $siteConfig = null;

    /**
     * @param (Closure(): array<mixed>)|null $site The site's post configuration (SitePostConfigStore::current()),
     *                                            read once, on the first post; none: the defaults alone.
     */
    public function __construct(?Closure $site = null)
    {
        $this->site = $site ?? static fn (): array => [];
    }

    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'entity' => Json::oid(Row::text($row, 'entity')),
        ];
        foreach (['reference', 'title', 'link', 'type', 'description'] as $field) {
            Row::unlessNull($document, $field, Row::nullable($row, $field));
        }
        $document['image'] = Row::nullable($row, 'image');
        $this->siteConfig ??= ($this->site)();
        $stored = json_decode(Row::text($row, 'config'), true);
        $document['config'] = Json::mixed(
            JsonObjects::of(EffectivePostConfig::resolve($this->siteConfig, is_array($stored) ? $stored : []))
        );
        foreach (['sharesCount', 'commentCount', 'likesCount', 'viewsCount'] as $field) {
            $document[$field] = Json::number(Row::text($row, $field));
        }
        $document['moreCommentsRef'] = Json::column(Row::nullable($row, 'moreCommentsRef')) ?? [];
        $document['metadata'] = Json::column(Row::nullable($row, 'metadata')) ?? new stdClass();
        $document['deletion'] = [
            'status' => Row::text($row, 'deletion_status'),
            'movedToTrashAt' => Json::dateOrNull(Row::nullable($row, 'deletion_movedToTrashAt')),
            'scheduledPurgeAt' => Json::dateOrNull(Row::nullable($row, 'deletion_scheduledPurgeAt')),
            'movedBy' => Json::oidOrNull(Row::nullable($row, 'deletion_movedBy')),
        ];
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));
        $document['updated_at'] = Json::date(Row::text($row, 'updated_at'));

        return $document;
    }
}
