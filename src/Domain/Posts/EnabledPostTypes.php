<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Closure;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The post types whose posts take Quelora comments (decision D40): posts and pages by default, plus any public custom
 * post type the administrator enables.
 *
 * The option lists every enabled type, so pages can be turned off too. A listed type that is not registered or not
 * public is ignored: comments on content visitors cannot see make no sense, and a type registered by a deactivated
 * plugin must not keep its posts commentable.
 */
final class EnabledPostTypes
{
    /**
     * Enabled when the administrator never chose.
     */
    public const DEFAULTS = ['post', 'page'];

    /** @var Closure(string): bool */
    private Closure $isPublic;

    /**
     * @param OptionStore           $options  The site's options.
     * @param Closure(string): bool $isPublic Whether a post type is registered and public.
     */
    public function __construct(private OptionStore $options, Closure $isPublic)
    {
        $this->isPublic = $isPublic;
    }

    /**
     * The enabled types of the current site, with WordPress's registry deciding which types are public.
     */
    public static function ofSite(OptionStore $options): self
    {
        return new self(
            $options,
            static function (string $type): bool {
                $object = get_post_type_object($type);

                return null !== $object && $object->public;
            }
        );
    }

    /**
     * The enabled post types, in the stored order.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return $this->resolve($this->options->get(OptionNames::POST_TYPES));
    }

    /**
     * The enabled post types a value of the option stands for (the option hooks receive the old and new values).
     *
     * @param mixed $stored The option's value; anything but a list means "never chosen".
     * @return list<string>
     */
    public function resolve(mixed $stored): array
    {
        $listed = is_array($stored) ? array_filter($stored, 'is_string') : self::DEFAULTS;

        return array_values(array_unique(array_filter($listed, $this->isPublic)));
    }

    /**
     * Whether posts of the type take comments.
     */
    public function isEnabled(string $postType): bool
    {
        return in_array($postType, $this->all(), true);
    }
}
