<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Closure;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The part of the widget's `configVersion` that changes when the widget's remote configuration changes in a way the
 * page cannot see (specs/cloud-mode.md §5.1): at each mode switch, and when the cloud settings are saved through the
 * admin adapter. The widget treats a cached configuration whose `configVersion` differs from the page's as stale
 * (widget change W5b), so a switch never leaves a visitor on the other mode's configuration.
 *
 * Stored as eight random hexadecimal characters (`quelora_comments_cloud_config_version`), so a new value never
 * repeats an old one, even after the option was deleted.
 */
final class CloudConfigVersion
{
    /** @var Closure(int): string */
    private Closure $randomBytes;

    /**
     * @param OptionStore                $options     The site's options.
     * @param (Closure(int): string)|null $randomBytes Cryptographic random source; random_bytes() when null.
     */
    public function __construct(private OptionStore $options, ?Closure $randomBytes = null)
    {
        $this->randomBytes = $randomBytes ?? static fn (int $length): string => random_bytes($length);
    }

    /**
     * The current value; `0` before the first switch.
     */
    public function current(): string
    {
        $value = $this->options->get(OptionNames::CLOUD_CONFIG_VERSION);

        return is_string($value) && 1 === preg_match('/^[0-9a-f]{8}$/D', $value) ? $value : '0';
    }

    /**
     * Replaces the value with a new one.
     */
    public function bump(): void
    {
        $previous = $this->current();
        do {
            $next = bin2hex(($this->randomBytes)(4));
        } while ($next === $previous);
        // Autoloaded: in cloud mode every page view prints it.
        $this->options->set(OptionNames::CLOUD_CONFIG_VERSION, $next, true);
    }
}
