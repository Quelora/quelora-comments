<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

use Closure;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * The site's label in the settings screens: the cloud client's `description` (specs/admin-api.md S1, S2), stored in
 * its own option. Until an administrator saves one, it is the WordPress site title, cut to the 50 characters the
 * original allows; decision D53 relaxes the original's minimum of 3 characters to 1.
 */
final class SiteDescription
{
    /** Maximum length, in UTF-16 code units like the original's `maxlength`. */
    public const MAX_LENGTH = 50;

    /**
     * @param OptionStore            $options  Where the description is saved.
     * @param Closure(): string      $siteName The WordPress site title, plain text.
     * @param Closure(): string      $siteHost The site's host name, used when the title is empty.
     */
    public function __construct(
        private OptionStore $options,
        private Closure $siteName,
        private Closure $siteHost
    ) {
    }

    /**
     * The saved description, or the site title when none is saved.
     */
    public function current(): string
    {
        $stored = $this->options->get(OptionNames::DESCRIPTION);
        if (is_string($stored) && '' !== $stored) {
            return $stored;
        }
        $name = self::cut(JsString::trim(($this->siteName)()));

        return '' !== $name ? $name : self::cut(($this->siteHost)());
    }

    /**
     * The description a request sends, as it would be saved: trimmed, tags and line breaks removed.
     *
     * @param mixed $description The body's `description`.
     * @throws InvalidSettings With the original message when it is missing, blank or too long.
     */
    public function check(mixed $description): string
    {
        $clean = is_string($description) ? JsString::trim(sanitize_text_field($description)) : '';
        if ('' === $clean) {
            throw InvalidSettings::because('Valid description is required');
        }
        if (JsString::length($clean) > self::MAX_LENGTH) {
            throw InvalidSettings::because('Description cannot exceed 50 characters');
        }

        return $clean;
    }

    /**
     * Validates and saves a description sent by the settings screens.
     *
     * @param mixed $description The body's `description`.
     * @return string The saved description (check()).
     * @throws InvalidSettings As check().
     */
    public function save(mixed $description): string
    {
        $clean = $this->check($description);
        $this->options->set(OptionNames::DESCRIPTION, $clean, true);

        return $clean;
    }

    /**
     * The first MAX_LENGTH code units of a text, without splitting a character.
     */
    private static function cut(string $text): string
    {
        if (JsString::length($text) <= self::MAX_LENGTH) {
            return $text;
        }
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $kept = '';
        foreach (false === $characters ? [] : $characters as $character) {
            if (JsString::length($kept . $character) > self::MAX_LENGTH) {
                break;
            }
            $kept .= $character;
        }

        return $kept;
    }
}
