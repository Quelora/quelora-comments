<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * Reads in one query the plugin's options that a request may read and that are not autoloaded until they are saved.
 *
 * WordPress loads the autoloaded options with one query per request, but an option that does not exist is looked up
 * on its own each time a request reads it: it remembers the miss for the rest of the request only, unless a
 * persistent object cache keeps it. On a site that never saved the job switches, the post types or the settings,
 * every page view queried each of them separately (docs/performance.md); primed together they cost one query.
 *
 * Only done when the job switches are among the missing options: every request reads them (JobScheduler::schedule()
 * on `init`), so that query happens anyway, and priming never adds one to a request that reads none of the others.
 */
final class OptionPrimer
{
    /**
     * The options primed together. The job switches come first: their absence decides whether to prime.
     */
    public const OPTIONS = [
        OptionNames::JOBS,
        OptionNames::POST_TYPES,
        OptionNames::SETTINGS,
        OptionNames::POST_CONFIG,
        OptionNames::EXTENSIONS,
        OptionNames::ACCESS,
    ];

    /**
     * `plugins_loaded`: primes the options when the job switches are not autoloaded.
     */
    public function prime(): void
    {
        if (array_key_exists(OptionNames::JOBS, wp_load_alloptions())) {
            return;
        }
        wp_prime_option_caches(self::OPTIONS);
    }
}
