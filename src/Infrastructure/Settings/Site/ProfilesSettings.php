<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

/**
 * The `profiles` module, a plugin addition to the cloud's `config` tree (decision D145, plan
 * specs/social-accounts.md §3): Settings → Profiles, the members' social accounts.
 *
 * Off by default, and every network off until the administrator checks it. The feature is on only while the switch
 * is on and at least one network is checked (`socialLinksOn()`). Who may show their accounts: everyone, members from
 * a gamification level (`minLevel`, a level's `order`), or members with a number of approved comments
 * (`minComments`). A value of the wrong type, written around the validators, reads as the default.
 */
final class ProfilesSettings extends ModuleSection
{
    /**
     * The networks, in the order they are shown everywhere.
     */
    public const NETWORKS = ['instagram', 'x', 'tiktok', 'youtube', 'linkedin', 'website', 'whatsapp'];

    /**
     * Every member may show their accounts.
     */
    public const EVERYONE = 'everyone';

    /**
     * Members from a gamification level.
     */
    public const LEVEL = 'level';

    /**
     * Members with a number of approved comments.
     */
    public const COMMENTS = 'comments';

    /**
     * The stored values `eligibility` accepts.
     */
    public const ELIGIBILITIES = [self::EVERYONE, self::LEVEL, self::COMMENTS];

    /**
     * The highest `minLevel`.
     */
    public const MAX_LEVEL = 1000;

    /**
     * The highest `minComments`.
     */
    public const MAX_COMMENTS = 100000;

    /**
     * Whether the switch is on (the networks aside).
     */
    public function socialLinksEnabled(): bool
    {
        return $this->boolean(['socialLinks', 'enabled']);
    }

    /**
     * The checked networks, in order.
     *
     * @return list<string>
     */
    public function networks(): array
    {
        return array_values(array_filter(
            self::NETWORKS,
            fn (string $network): bool => $this->boolean(['socialLinks', 'networks', $network])
        ));
    }

    /**
     * Whether members' social accounts are on: the switch and at least one network.
     */
    public function socialLinksOn(): bool
    {
        return $this->socialLinksEnabled() && [] !== $this->networks();
    }

    /**
     * Who may show their accounts: `everyone`, `level` or `comments`.
     */
    public function eligibility(): string
    {
        $value = $this->string(['socialLinks', 'eligibility'], self::EVERYONE);

        return in_array($value, self::ELIGIBILITIES, true) ? $value : self::EVERYONE;
    }

    /**
     * The lowest level `order` that may show accounts under the `level` rule.
     */
    public function minLevel(): int
    {
        return $this->integer('minLevel', 1, self::MAX_LEVEL);
    }

    /**
     * The fewest approved comments that may show accounts under the `comments` rule.
     */
    public function minComments(): int
    {
        return $this->integer('minComments', 5, self::MAX_COMMENTS);
    }

    /**
     * The module as the settings screens and the local tree hold it.
     *
     * @return array{socialLinks: array{
     *     enabled: bool, networks: array<string, bool>, eligibility: string, minLevel: int, minComments: int
     * }}
     */
    public function module(): array
    {
        $networks = [];
        foreach (self::NETWORKS as $network) {
            $networks[$network] = $this->boolean(['socialLinks', 'networks', $network]);
        }

        return [
            'socialLinks' => [
                'enabled' => $this->socialLinksEnabled(),
                'networks' => $networks,
                'eligibility' => $this->eligibility(),
                'minLevel' => $this->minLevel(),
                'minComments' => $this->minComments(),
            ],
        ];
    }

    /**
     * An integer key of `socialLinks` within its bounds, or the default.
     */
    private function integer(string $key, int $default, int $max): int
    {
        $value = $this->value(['socialLinks', $key]);

        return is_int($value) && $value >= 0 && $value <= $max ? $value : $default;
    }
}
