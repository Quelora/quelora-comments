<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

use RuntimeException;

/**
 * The captcha provider gave no verdict: no answer (timeout, refused connection), an HTTP error or a body that is not
 * a siteverify answer. The message is for the server's log: it names the provider and the failure, never the token,
 * the secret key or the client's address.
 */
final class CaptchaFailure extends RuntimeException
{
}
