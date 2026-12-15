<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostVisibility;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;

/**
 * The post a public write addresses, and the configuration that applies to a post.
 *
 * Writes find the post by entity and, while the backfill has not reached it, create it from the WordPress post
 * (decision D73); only an active post takes writes (decision D9: a trashed post answers "not found").
 *
 * Rules are read from the effective configuration, the post's own `config` over the site's post defaults
 * (decision D19), never from the stored `config` alone: posts the plugin creates store `{}` and inherit
 * everything, where the original's sync copied the defaults into each post.
 */
final class PostTargets
{
    /**
     * The site's post defaults, read once per request.
     *
     * @var array<mixed>|null
     */
    private ?array $site = null;

    /**
     * @param PostProvisioner     $provisioner Finds or creates the post of an entity.
     * @param SitePostConfigStore $defaults    The site's post defaults.
     */
    public function __construct(private PostProvisioner $provisioner, private SitePostConfigStore $defaults)
    {
    }

    /**
     * The public post of the entity (PostVisibility), created if the entity is a published post of an enabled type;
     * null otherwise.
     *
     * @param string $entity A valid entity id.
     * @throws DatabaseError
     */
    public function forWrite(string $entity): ?PostRecord
    {
        $post = $this->provisioner->ensureForEntity($entity);

        return null !== $post && PostVisibility::isPublic($post) ? $post : null;
    }

    /**
     * The complete configuration that applies to the post.
     *
     * @return array<string, mixed>
     */
    public function config(PostRecord $post): array
    {
        $this->site ??= $this->defaults->current();

        return EffectivePostConfig::resolve($this->site, $post->config);
    }

    /**
     * The banned words of the post: the site's list and the post's own, together (decision D22). The effective
     * configuration cannot give both, because a list set on the post replaces the site's (decision D19).
     *
     * @return list<string>
     */
    public function bannedWords(PostRecord $post): array
    {
        $this->site ??= $this->defaults->current();

        return array_merge(
            self::words(EffectivePostConfig::resolve($this->site, [])),
            self::words(EffectivePostConfig::resolve([], $post->config))
        );
    }

    /**
     * `moderation.banned_words` of a resolved configuration.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function words(array $config): array
    {
        $moderation = $config['moderation'] ?? null;
        $words = is_array($moderation) ? ($moderation['banned_words'] ?? null) : null;

        return is_array($words) ? array_values(array_filter($words, 'is_string')) : [];
    }

    /**
     * Whether an `interaction` flag is on for the post (`allow_likes`, `allow_shares`, ...).
     */
    public function allows(PostRecord $post, string $flag): bool
    {
        $interaction = $this->config($post)['interaction'] ?? [];

        return is_array($interaction) && true === ($interaction[$flag] ?? false);
    }
}
