<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Data;

use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteDefaults;

/**
 * Migration 14: removes the AI moderation key an earlier version stored in the site configuration
 * (`quelora_settings`, `moderation.apiKeyCipher`, and a plain `moderation.apiKey` if something wrote one).
 *
 * The moderation asks WordPress's AI Client, whose provider and credentials the site owner sets up in
 * Settings → Connectors: the plugin holds no AI key (WordPress.org review of 2026-12-27). The key of a site that
 * moderated with one of the earlier providers is deleted, not moved: the site owner enters it again in
 * Settings → Connectors, for the provider plugin of their choice. The rest of the module (switch, prompt, model
 * parameters) stays.
 *
 * Safe to run again: a configuration without the key is left as it is, and nothing is written.
 */
final class DropModerationApiKey implements Migration
{
    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    public function version(): int
    {
        return 14;
    }

    public function up(): void
    {
        $option = new JsonOption($this->options, OptionNames::SETTINGS);
        $stored = $option->read();
        $module = $stored['moderation'] ?? null;
        if (!is_array($module)) {
            return;
        }
        $kept = array_diff_key($module, array_flip(SiteDefaults::DISCARDED_KEYS['moderation']));
        if (count($kept) === count($module)) {
            return;
        }
        if ([] === $kept) {
            unset($stored['moderation']);
        } else {
            $stored['moderation'] = $kept;
        }
        $option->write($stored);
    }
}
