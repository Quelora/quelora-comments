<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

/**
 * The `thread` module, a plugin addition to the cloud's `config` tree (decision D146, plan specs/inline-thread.md
 * §13): the administrator's "Show comments: in a panel (drawer) / in the page on desktop" (Settings → General).
 *
 * Its keys:
 * - `display`: `drawer` (the default) keeps the comments drawer everywhere. `inline_desktop` shows the active post's
 *   thread in the page, below the post, at desktop widths; mobile widths and listings keep the drawer.
 * - `inlineMaxHeight`: the "Maximum height of the comments box" in CSS pixels, a whole number from 360 to 1200
 *   (default 640). In the page, the comments list scrolls inside a box of this height, so the rest of the page stays
 *   reachable; it is kept while the drawer is chosen, and sent to the widget only while the thread is in the page.
 *
 * It is the site's own display preference, so it applies in cloud mode too: there the module stays in the local tree
 * (CloudSettings) and the page sends it as an override (PageConfig).
 */
final class ThreadSettings extends ModuleSection
{
    /**
     * The comments drawer everywhere.
     */
    public const DRAWER = 'drawer';

    /**
     * The thread in the page on desktop widths.
     */
    public const INLINE_DESKTOP = 'inline_desktop';

    /**
     * The stored values `display` accepts.
     */
    public const DISPLAYS = [self::DRAWER, self::INLINE_DESKTOP];

    /**
     * The default height of the comments box in the page, in CSS pixels.
     */
    public const INLINE_MAX_HEIGHT = 640;

    /**
     * The lowest `inlineMaxHeight`.
     */
    public const MIN_INLINE_MAX_HEIGHT = 360;

    /**
     * The highest `inlineMaxHeight`.
     */
    public const MAX_INLINE_MAX_HEIGHT = 1200;

    /**
     * The stored display; any unknown value, written around the validators, reads as `drawer`.
     */
    public function display(): string
    {
        $display = $this->string(['display'], self::DRAWER);

        return in_array($display, self::DISPLAYS, true) ? $display : self::DRAWER;
    }

    /**
     * Whether the thread shows in the page on desktop widths.
     */
    public function inlineDesktop(): bool
    {
        return self::INLINE_DESKTOP === $this->display();
    }

    /**
     * The maximum height of the comments box in the page, in CSS pixels; a value written around the validators that
     * is not a whole number within the bounds reads as the default.
     */
    public function inlineMaxHeight(): int
    {
        $value = $this->value(['inlineMaxHeight']);

        return self::acceptsInlineMaxHeight($value) ? $value : self::INLINE_MAX_HEIGHT;
    }

    /**
     * Whether a value is a valid `inlineMaxHeight`: an integer from 360 to 1200.
     *
     * @phpstan-assert-if-true int $value
     */
    public static function acceptsInlineMaxHeight(mixed $value): bool
    {
        return is_int($value) && $value >= self::MIN_INLINE_MAX_HEIGHT && $value <= self::MAX_INLINE_MAX_HEIGHT;
    }

    /**
     * The widget's `thread` key (WidgetConfig, PageConfig): `inlineDesktop: true` and the box's `inlineMaxHeight`
     * while the thread is in the page on desktop; null otherwise, so the key is left out and the widget keeps the
     * drawer.
     *
     * @return array{inlineDesktop: true, inlineMaxHeight: int}|null
     */
    public function forWidget(): ?array
    {
        return $this->inlineDesktop()
            ? ['inlineDesktop' => true, 'inlineMaxHeight' => $this->inlineMaxHeight()]
            : null;
    }

    /**
     * The module as the settings screens and the local tree hold it.
     *
     * @return array{display: string, inlineMaxHeight: int}
     */
    public function module(): array
    {
        return ['display' => $this->display(), 'inlineMaxHeight' => $this->inlineMaxHeight()];
    }
}
