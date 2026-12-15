<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

/**
 * A provider's verdict on a captcha token: passed, or refused with the error the API returns to the widget.
 *
 * @immutable
 */
final class CaptchaVerdict
{
    private function __construct(public bool $passed, public string $error)
    {
    }

    /**
     * The token is valid.
     */
    public static function pass(): self
    {
        return new self(true, '');
    }

    /**
     * The token is refused.
     *
     * @param string $error The provider's error codes, or a fixed text naming the check that failed.
     */
    public static function refuse(string $error): self
    {
        return new self(false, $error);
    }
}
