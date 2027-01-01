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

/**
 * Migration 15: removes Google's Perspective API from the site configuration (`quelora_settings`, module `toxicity`).
 * Google ended the service on 2026-12-31, and the plugin no longer calls it.
 *
 * - The stored key and address of Perspective are deleted (`providerDetails.Perspective`).
 * - A site that had chosen Perspective, or never chose (it was the default), gets Detoxifi as its provider with the
 *   scoring off: it was scoring nothing since the service ended, and Detoxifi needs an address of its own. The legacy
 *   flat key and address, which were Perspective's there, are deleted too.
 * - The thresholds stay, and so does everything of a site that uses Detoxifi.
 *
 * Safe to run again: a configuration without Perspective is left as it is, and nothing is written.
 */
final class DropPerspective implements Migration
{
    private const PROVIDER = 'perspective';

    /** Flat fields of the legacy configuration that belonged to the selected provider. */
    private const FLAT = ['apiKey', 'apiKeyCipher', 'url'];

    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    public function version(): int
    {
        return 15;
    }

    public function up(): void
    {
        $option = new JsonOption($this->options, OptionNames::SETTINGS);
        $stored = $option->read();
        $module = $stored['toxicity'] ?? null;
        if (!is_array($module) || [] === $module) {
            return;
        }
        $next = $module;
        if (is_array($module['providerDetails'] ?? null)) {
            $next['providerDetails'] = array_filter(
                $module['providerDetails'],
                static fn (int|string $name): bool => self::PROVIDER !== strtolower((string) $name),
                ARRAY_FILTER_USE_KEY
            );
            if ([] === $next['providerDetails']) {
                unset($next['providerDetails']);
            }
        }
        $provider = $module['provider'] ?? self::PROVIDER;
        if (is_string($provider) && self::PROVIDER === strtolower($provider)) {
            $next = array_diff_key($next, array_flip(self::FLAT));
            $next['provider'] = 'Detoxifi';
            $next['enabled'] = false;
        }
        if ($next === $module) {
            return;
        }
        $stored['toxicity'] = $next;
        $option->write($stored);
    }
}
