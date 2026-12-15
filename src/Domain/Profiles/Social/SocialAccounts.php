<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles\Social;

use Closure;

/**
 * A member's stored social accounts (plan specs/social-accounts.md §4): the accepted value of each network they
 * filled in, normalized, and WhatsApp's own audience (`everyone`, `followers` or `onlyme`; followers by default,
 * decision D145 item 4).
 *
 * Read back through the rules, so a value written around them (another plugin, an import) is dropped, never shown.
 * The website is read back without WordPress's remote check, which ran when it was saved.
 *
 * @immutable
 */
final class SocialAccounts
{
    /** WhatsApp's audiences. */
    public const AUDIENCES = ['everyone', 'followers', 'onlyme'];

    /** WhatsApp's default audience. */
    public const DEFAULT_AUDIENCE = 'followers';

    /**
     * @param array<string, string> $accounts         Accepted values by network, in the networks' order.
     * @param string                $whatsappAudience One of AUDIENCES.
     */
    public function __construct(public array $accounts = [], public string $whatsappAudience = self::DEFAULT_AUDIENCE)
    {
    }

    /**
     * The accounts of a stored option value; empty for anything that is not one.
     */
    public static function fromStored(mixed $stored): self
    {
        if (!is_array($stored)) {
            return new self();
        }
        $values = is_array($stored['accounts'] ?? null) ? $stored['accounts'] : [];
        $accounts = [];
        foreach (SocialNetworks::NETWORKS as $network) {
            $value = $values[$network] ?? null;
            if (is_string($value) && '' !== $value && null === self::refusal($network, $value)) {
                $accounts[$network] = $value;
            }
        }
        $audience = $stored['whatsappAudience'] ?? null;

        return new self(
            $accounts,
            is_string($audience) && in_array($audience, self::AUDIENCES, true) ? $audience : self::DEFAULT_AUDIENCE
        );
    }

    /**
     * The refusal of a normalized value of a network, or null when it is accepted.
     *
     * @param (Closure(string): bool)|null $remote WordPress's check of a website (WebsiteAddress).
     */
    public static function refusal(string $network, string $value, ?Closure $remote = null): ?string
    {
        if ('' === $value) {
            return null;
        }
        if (mb_strlen($value, 'UTF-8') > SocialNetworks::MAX_RAW) {
            return SocialNetworks::TOO_LONG;
        }

        return SocialNetworks::WEBSITE === $network
            ? WebsiteAddress::refusal($value, $remote)
            : SocialNetworks::handleRefusal($network, $value);
    }

    /**
     * These accounts with some set (`''` removes one) and, when given, another audience.
     *
     * @param array<string, string> $changes Accepted values by network.
     */
    public function with(array $changes, ?string $audience): self
    {
        $accounts = $this->accounts;
        foreach ($changes as $network => $value) {
            if ('' === $value) {
                unset($accounts[$network]);
            } else {
                $accounts[$network] = $value;
            }
        }
        $ordered = [];
        foreach (SocialNetworks::NETWORKS as $network) {
            if (isset($accounts[$network])) {
                $ordered[$network] = $accounts[$network];
            }
        }

        return new self($ordered, $audience ?? $this->whatsappAudience);
    }

    /**
     * Whether no account is stored.
     */
    public function isEmpty(): bool
    {
        return [] === $this->accounts;
    }

    /**
     * The option value.
     *
     * @return array{accounts: array<string, string>, whatsappAudience: string, updatedAt: string}
     */
    public function toStored(string $updatedAt): array
    {
        return [
            'accounts' => $this->accounts,
            'whatsappAudience' => $this->whatsappAudience,
            'updatedAt' => $updatedAt,
        ];
    }
}
