<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A captcha check that lets every request through, for tests of the routes behind it.
 */
final class PassingCaptcha implements CaptchaCheck
{
    /**
     * {@inheritDoc}
     */
    public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
    {
        return null;
    }
}
