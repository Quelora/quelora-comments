<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * The key of local tokens: the site's own signing secret (JwtSecretStore), for the site's public API.
 */
final class LocalTokenKey implements TokenKey
{
    /** @var Closure(): string */
    private Closure $issuer;

    /**
     * @param JwtSecretStore    $secrets The signing secret.
     * @param Closure(): string $issuer  The site's API base URL; resolved per token because WordPress builds REST URLs
     *                                   only once rewrite rules are loaded.
     */
    public function __construct(private JwtSecretStore $secrets, Closure $issuer)
    {
        $this->issuer = $issuer;
    }

    /**
     * {@inheritDoc}
     */
    public function secret(): Secret
    {
        return $this->secrets->secret();
    }

    /**
     * {@inheritDoc}
     */
    public function issuer(): string
    {
        return ($this->issuer)();
    }
}
