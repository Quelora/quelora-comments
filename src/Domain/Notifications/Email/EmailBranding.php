<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The optional branding of the notification e-mails (specs/services.md §15.8, decision D155), set on Settings →
 * E-mail notifications and kept in `quelora_comments_email`: `['brandColor' => '#0a7d4f', 'useSiteLogo' => true]`.
 *
 * - `brandColor`: the template's `primary` color (header and button), a hexadecimal color; missing or null keeps
 *   the original's.
 * - `useSiteLogo`: the header shows the site's logo (the theme's custom logo, else the site icon) instead of the
 *   site's name, when the site has one; off by default.
 *
 * Without the option the e-mails are the original's. Not autoloaded: only the e-mail job and the settings read it.
 */
final class EmailBranding
{
    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The brand color, lowercased, or null for the template's own.
     */
    public function brandColor(): ?string
    {
        $color = $this->stored()['brandColor'] ?? null;

        return EmailColors::isHex($color) ? strtolower((string) $color) : null;
    }

    /**
     * Whether the header shows the site's logo.
     */
    public function useSiteLogo(): bool
    {
        return true === ($this->stored()['useSiteLogo'] ?? false);
    }

    /**
     * The template's colors with the brand color applied.
     *
     * @return array<string, string>
     */
    public function colors(): array
    {
        $color = $this->brandColor();

        return null === $color
            ? EmailColors::DEFAULTS
            : EmailColors::merge(EmailColors::DEFAULTS, ['primary' => $color]);
    }

    /**
     * Saves the branding; without a color and without the logo the option is removed, so the e-mails are the
     * original's again.
     *
     * @param string|null $brandColor A hexadecimal color (already validated), or null.
     */
    public function save(?string $brandColor, bool $useSiteLogo): void
    {
        if (null !== $brandColor && !EmailColors::isHex($brandColor)) {
            $brandColor = null;
        }
        if (null === $brandColor && !$useSiteLogo) {
            $this->options->delete(OptionNames::EMAIL);

            return;
        }
        $this->options->set(
            OptionNames::EMAIL,
            ['brandColor' => null === $brandColor ? null : strtolower($brandColor), 'useSiteLogo' => $useSiteLogo],
            false
        );
    }

    /**
     * @return array<mixed>
     */
    private function stored(): array
    {
        $stored = $this->options->get(OptionNames::EMAIL, []);

        return is_array($stored) ? $stored : [];
    }
}
