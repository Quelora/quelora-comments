<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

/**
 * Calls to an outside service, which the site may pay for or which slow its requests (specs/usage-capacity.md §3.3).
 * The code that makes a call reports it through a WordPress action, so the services need no usage dependency and
 * unit tests, without WordPress, report nothing; UsageHooks counts it in the current hour's buffer.
 *
 * Push sends are reported by stage 9 with its own action (`quelora_comments_push_batch_sent`), which UsageHooks
 * listens to as well.
 */
final class ExternalSpend
{
    /** The action of one call: `do_action(ACTION, string $service, int $units)`. */
    public const ACTION = 'quelora_comments_external_call';

    /** Comment translation (units: characters sent). */
    public const TRANSLATION = 'translation';

    /** Language detection (units: characters sent). */
    public const LANGUAGE = 'language';

    /** GIF search and trending. */
    public const GIPHY = 'giphy';

    /** Captcha verification. */
    public const CAPTCHA = 'captcha';

    /** Toxicity scoring and AI moderation. */
    public const MODERATION = 'moderation';

    /** Notification e-mails handed to `wp_mail()`. */
    public const EMAIL = 'email';

    /** Web Push messages sent (stage 9). */
    public const PUSH = 'push';

    /** Every service, in the order the Usage tab lists them. */
    public const SERVICES = [
        self::TRANSLATION,
        self::LANGUAGE,
        self::GIPHY,
        self::CAPTCHA,
        self::MODERATION,
        self::EMAIL,
        self::PUSH,
    ];

    /**
     * Reports one call (or a batch of calls) to a service. Without WordPress (unit tests) it does nothing.
     *
     * @param string $service One of SERVICES.
     * @param int    $units   Units the call carried (characters for translation and detection), 0 for none.
     * @param int    $calls   Calls made.
     */
    public static function record(string $service, int $units = 0, int $calls = 1): void
    {
        if (function_exists('do_action')) {
            do_action(self::ACTION, $service, $units, $calls);
        }
    }
}
