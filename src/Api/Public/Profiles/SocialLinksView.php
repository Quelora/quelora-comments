<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Closure;
use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Profiles\ProfilePrivacy;
use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\Social\SocialEligibility;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;
use Quelora\Comments\Domain\Profiles\Social\WebsiteAddress;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Settings\Site\ProfilesSettings;
use stdClass;

/**
 * Members' social accounts in the profile reads (decision D145, plan specs/social-accounts.md §5, §6.1), the only
 * place that reads them (§7): `GET /profile/get`, `GET /profile/{author}/get` and `GET /profile/{mention}/mention`.
 *
 * While the feature is on (the switch and a checked network), the profile gets `socialLinks`, the accounts shown to
 * the viewer, and the owner also `socialLinksEdit`, what the form needs. Another member sees an account of a checked
 * network when the owner is neither banned nor deleted, qualifies under the administrator's rule, has not blocked the
 * viewer, and the profile's privacy (`showActivity`) lets the viewer see their activity; WhatsApp also needs its own
 * audience. The owner sees every stored account of a checked network. Values are escaped for a URL context here,
 * though the rules already limit them to safe characters.
 */
final class SocialLinksView
{
    /** @var Closure(): ProfilesSettings */
    private Closure $settings;

    /**
     * @param Closure(): ProfilesSettings $settings    The `profiles` module, read on each request.
     * @param SocialAccountStore          $store       The members' accounts.
     * @param FollowRelations             $relations   Privacy and follows.
     * @param BlockRepository             $blocks      The owner's blocks.
     * @param ProfileDecorations|null     $decorations The level of a profile that was not presented (the save route).
     */
    public function __construct(
        Closure $settings,
        private SocialAccountStore $store,
        private FollowRelations $relations,
        private BlockRepository $blocks,
        private ?ProfileDecorations $decorations = null
    ) {
        $this->settings = $settings;
    }

    /**
     * Whether the feature is on.
     */
    public function enabled(): bool
    {
        return ($this->settings)()->socialLinksOn();
    }

    /**
     * The profile object with the viewer's `socialLinks` (and the owner's `socialLinksEdit`); unchanged while the
     * feature is off.
     *
     * @param array<string, mixed> $shown The presented profile, decorated (its `levelOrder`).
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function decorate(array $shown, ProfileRecord $profile, ?ProfileRecord $viewer): array
    {
        $settings = ($this->settings)();
        if (!$settings->socialLinksOn()) {
            return $shown;
        }
        $level = $shown['levelOrder'] ?? null;
        $levelOrder = is_int($level) ? $level : null;
        if (ProfilePrivacy::isOwner($profile, $viewer)) {
            return array_merge($shown, $this->ownView($profile, $settings, $levelOrder));
        }
        $links = $this->shownTo($profile, $viewer, $settings, $levelOrder);
        if ([] !== $links) {
            $shown['socialLinks'] = $links;
        }

        return $shown;
    }

    /**
     * The owner's view, as the save route answers it: `socialLinks` and, for a profile with a WordPress account,
     * `socialLinksEdit`.
     *
     * @param int|null $levelOrder The profile's level order; null reads it from the decorations.
     * @return array<string, mixed>
     */
    public function ownView(ProfileRecord $profile, ?ProfilesSettings $settings = null, ?int $levelOrder = null): array
    {
        $settings ??= ($this->settings)();
        $levelOrder ??= $this->levelOrder($profile);
        $networks = $settings->networks();
        $accounts = $this->accountsOf($profile);
        $view = ['socialLinks' => self::links($accounts, $networks)];
        if (null === $profile->wpUserId) {
            return $view;
        }
        $values = [];
        foreach ($networks as $network) {
            if (isset($accounts->accounts[$network])) {
                $values[$network] = $accounts->accounts[$network];
            }
        }
        $rule = $settings->eligibility();
        $edit = [
            'networks' => $networks,
            'values' => [] === $values ? new stdClass() : $values,
            'whatsappAudience' => $accounts->whatsappAudience,
            'eligible' => SocialEligibility::qualifies(
                $rule,
                $settings->minLevel(),
                $settings->minComments(),
                $profile,
                $levelOrder
            ),
            'eligibility' => $rule,
        ];
        if (ProfilesSettings::COMMENTS === $rule) {
            $edit['minComments'] = $settings->minComments();
        }
        $suggested = $this->suggestedWebsite($profile->wpUserId, $networks, $accounts);
        if (null !== $suggested) {
            $edit['suggestedWebsite'] = $suggested;
        }
        $view['socialLinksEdit'] = $edit;

        return $view;
    }

    /**
     * The accounts another member (or a member without a profile yet) sees.
     *
     * @return list<array{network: string, handle: string, url: string}>
     * @throws DatabaseError
     */
    private function shownTo(
        ProfileRecord $profile,
        ?ProfileRecord $viewer,
        ProfilesSettings $settings,
        ?int $levelOrder
    ): array {
        if ($profile->isBanned || $profile->isDeleted || null === $profile->wpUserId) {
            return [];
        }
        $qualifies = SocialEligibility::qualifies(
            $settings->eligibility(),
            $settings->minLevel(),
            $settings->minComments(),
            $profile,
            $levelOrder
        );
        if (!$qualifies) {
            return [];
        }
        $accounts = $this->accountsOf($profile);
        if ($accounts->isEmpty()) {
            return [];
        }
        if (null !== $viewer && $this->blocks->isBlocked($profile->id, $viewer->id)) {
            return [];
        }
        if (!$this->relations->seesActivity($profile, $viewer)) {
            return [];
        }
        $shown = $accounts->accounts;
        if (
            isset($shown[SocialNetworks::WHATSAPP])
            && !SocialEligibility::audienceAllows(
                $accounts->whatsappAudience,
                'everyone' === $accounts->whatsappAudience || $this->relations->follows($viewer, $profile)
            )
        ) {
            unset($shown[SocialNetworks::WHATSAPP]);
        }

        return self::links(new SocialAccounts($shown, $accounts->whatsappAudience), $settings->networks());
    }

    /**
     * The links of the accounts of the checked networks, in order.
     *
     * @param list<string> $networks
     * @return list<array{network: string, handle: string, url: string}>
     */
    private static function links(SocialAccounts $accounts, array $networks): array
    {
        $links = [];
        foreach ($networks as $network) {
            $value = $accounts->accounts[$network] ?? '';
            if ('' === $value) {
                continue;
            }
            $links[] = [
                'network' => $network,
                'handle' => SocialNetworks::display($network, $value),
                'url' => esc_url_raw(SocialNetworks::url($network, $value), ['https']),
            ];
        }

        return $links;
    }

    /**
     * The account's "Website" while the website is checked, none is stored and the address passes the rules (its
     * remote check runs when it is saved).
     *
     * @param list<string> $networks
     */
    private function suggestedWebsite(int $userId, array $networks, SocialAccounts $accounts): ?string
    {
        $offered = in_array(SocialNetworks::WEBSITE, $networks, true);
        if (!$offered || isset($accounts->accounts[SocialNetworks::WEBSITE])) {
            return null;
        }
        $website = $this->store->accountWebsite($userId);
        if ('' === $website || null !== WebsiteAddress::refusal($website)) {
            return null;
        }

        return esc_url_raw($website, ['https']);
    }

    /**
     * The stored accounts of a profile; none without a WordPress account.
     */
    private function accountsOf(ProfileRecord $profile): SocialAccounts
    {
        return null === $profile->wpUserId ? new SocialAccounts() : $this->store->read($profile->wpUserId);
    }

    /**
     * The profile's level order from the decorations (gamification), null without one.
     */
    private function levelOrder(ProfileRecord $profile): ?int
    {
        if (null === $this->decorations) {
            return null;
        }
        $level = $this->decorations->profile(['_id' => $profile->id])['levelOrder'] ?? null;

        return is_int($level) ? $level : null;
    }
}
