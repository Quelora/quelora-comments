<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use LogicException;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use WP_REST_Request;

/**
 * A request that passed its route's checks, as controllers receive it.
 *
 * @immutable
 */
final class ApiRequest
{
    /**
     * @param WP_REST_Request<array<string, mixed>> $wp   The WordPress request.
     * @param AuthenticatedUser|null                $user The token's user; null for anonymous requests.
     * @param string                                $ip   The client address the rate limits counted.
     */
    public function __construct(public WP_REST_Request $wp, public ?AuthenticatedUser $user, public string $ip)
    {
    }

    /**
     * The user of a route with required authentication, where the checks guarantee one.
     *
     * @throws LogicException When called on an anonymous request (a route declared without required auth).
     */
    public function requireUser(): AuthenticatedUser
    {
        if (null === $this->user) {
            throw new LogicException('This route does not require authentication.');
        }

        return $this->user;
    }
}
