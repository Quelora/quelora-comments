<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Blocks;

/**
 * The attributes of one of the WordPress blocks (task 11.2, specs/blocks.md §3), read from the block's saved
 * attributes whatever they hold: a value of the wrong type or out of range takes the default or the nearest bound, so
 * hand-written post content can never ask for more rows than a block lists.
 *
 * @immutable
 */
final class BlockOptions
{
    /** The newest visible comments of the site. */
    public const RECENT_COMMENTS = 'recent-comments';

    /** The posts with the most comments. */
    public const MOST_COMMENTED = 'most-commented';

    /** The members with the most comments. */
    public const TOP_COMMENTERS = 'top-commenters';

    /** Every block, by its name without the namespace. */
    public const BLOCKS = [self::RECENT_COMMENTS, self::MOST_COMMENTED, self::TOP_COMMENTERS];

    /** The blocks' namespace. */
    public const BLOCK_NAMESPACE = 'quelora-comments';

    /** Rows listed by default. */
    public const DEFAULT_COUNT = 5;

    /** Most rows a block lists. */
    public const MAX_COUNT = 20;

    /** Words of a comment shown by default (Recent comments). */
    public const DEFAULT_EXCERPT = 20;

    /** Most words of a comment shown; 0 shows none. */
    public const MAX_EXCERPT = 100;

    /** The periods, with their length in days; `all` has none. */
    public const PERIODS = ['all' => 0, 'year' => 365, 'month' => 30, 'week' => 7];

    /** The default period. */
    public const DEFAULT_PERIOD = 'all';

    private function __construct(
        public string $block,
        public int $count,
        public string $period,
        public bool $avatars,
        public int $excerptWords
    ) {
    }

    /**
     * The options of a block from its attributes. Attributes a block does not have keep their defaults (Recent
     * comments has no period; Most commented posts no avatars and no excerpt; Top commenters no excerpt).
     *
     * @param string               $block      One of BLOCKS.
     * @param array<string, mixed> $attributes The block's attributes.
     */
    public static function of(string $block, array $attributes): self
    {
        $period = $attributes['period'] ?? null;

        return new self(
            $block,
            self::integer($attributes['count'] ?? null, self::DEFAULT_COUNT, 1, self::MAX_COUNT),
            self::RECENT_COMMENTS !== $block && is_string($period) && isset(self::PERIODS[$period])
                ? $period
                : self::DEFAULT_PERIOD,
            self::MOST_COMMENTED !== $block && false !== ($attributes['showAvatars'] ?? true),
            self::RECENT_COMMENTS === $block
                ? self::integer($attributes['excerptLength'] ?? null, self::DEFAULT_EXCERPT, 0, self::MAX_EXCERPT)
                : 0
        );
    }

    /**
     * The block's full name (`quelora-comments/recent-comments`).
     */
    public function name(): string
    {
        return self::BLOCK_NAMESPACE . '/' . $this->block;
    }

    /**
     * The earliest instant of the period in milliseconds, or null for all time.
     *
     * @param int $nowMs The current instant in milliseconds.
     */
    public function since(int $nowMs): ?int
    {
        $days = self::PERIODS[$this->period];

        return 0 === $days ? null : $nowMs - $days * 86400 * 1000;
    }

    /**
     * The cache key of what the block shows with these options in a language: everything that changes the markup.
     *
     * @param string $locale The locale the markup is written in (dates, numbers, translated words).
     */
    public function cacheKey(string $locale): string
    {
        return sprintf(
            'blocks:%s:%d:%s:%d:%d:%s',
            $this->block,
            $this->count,
            $this->period,
            $this->avatars ? 1 : 0,
            $this->excerptWords,
            $locale
        );
    }

    /**
     * An integer attribute within bounds; a missing or non-numeric value is the default.
     */
    private static function integer(mixed $value, int $default, int $min, int $max): int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return max($min, min($max, (int) $value));
        }

        return $default;
    }
}
