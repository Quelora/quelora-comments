<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Closure;
use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Site\ProfilesSettings;
use stdClass;
use WP_REST_Response;

/**
 * `PUT /profile/social-links` (decision D145, plan specs/social-accounts.md §6.2): a member sets their own social
 * accounts and WhatsApp's audience.
 *
 * Body `{accounts: {<network>: value | "" | null}, whatsappAudience}`, both optional: a network key sets its account
 * (`""` or `null` removes it), a network left out keeps its value. Every value is normalized and checked (the
 * website also with WordPress's check of remote addresses); the first refusal of each field is reported and nothing is
 * stored. The answer is the owner's view of the profile reads. A banned member writes nothing (decision D27).
 */
final class SocialLinksController extends Controller
{
    private const INVALID = 'Invalid social accounts.';

    /** @var Closure(): ProfilesSettings */
    private Closure $settings;

    /** @var Closure(string): bool */
    private Closure $remote;

    /**
     * @param Suspensions                 $suspensions The ban check.
     * @param Actors                      $actors      The member's profile, created when missing.
     * @param Closure(): ProfilesSettings $settings    The `profiles` module.
     * @param SocialAccountStore          $store       The members' accounts.
     * @param SocialLinksView             $view        The answer.
     * @param Closure(string): bool       $remote      WordPress's check of a remote address (`wp_http_validate_url`).
     */
    public function __construct(
        private Suspensions $suspensions,
        private Actors $actors,
        Closure $settings,
        private SocialAccountStore $store,
        private SocialLinksView $view,
        Closure $remote
    ) {
        $this->settings = $settings;
        $this->remote = $remote;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'PUT',
                '/profile/social-links',
                fn (ApiRequest $request): WP_REST_Response => $this->save($request),
                auth: Route::AUTH_REQUIRED,
                // It writes no row and may resolve the website's host: counted in the rate events (D88, S-36).
                rateEvents: true
            ),
        ];
    }

    /**
     * Saves the member's accounts.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function save(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $settings = ($this->settings)();
        if (!$settings->socialLinksOn()) {
            return $this->json(['status' => 'error', 'message' => 'Social accounts are not enabled.'], 403);
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->json(['status' => 'error', 'message' => 'Internal server error.'], 500);
        }
        if (null === $profile->wpUserId) {
            return $this->json(
                ['status' => 'error', 'message' => 'Social accounts are not available for this profile.'],
                403
            );
        }
        $body = Input::body($request->wp);
        $changes = $this->changes($body, $settings->networks());
        if (is_array($changes['errors'] ?? null)) {
            return $this->invalid($changes['errors']);
        }
        $audience = $body['whatsappAudience'] ?? null;
        if (null !== $audience && (!is_string($audience) || !in_array($audience, SocialAccounts::AUDIENCES, true))) {
            return $this->invalid([]);
        }
        /** @var array<string, string> $accepted */
        $accepted = $changes['accounts'];
        $stored = $this->store->read($profile->wpUserId);
        $next = $stored->with($accepted, is_string($audience) ? $audience : null);
        if ($next != $stored) {
            $this->store->save($profile->wpUserId, $next);
        }

        return $this->json(['status' => 'ok'] + $this->view->ownView($profile, $settings));
    }

    /**
     * The accepted values by network, or the refusals.
     *
     * @param array<string, mixed> $body
     * @param list<string>         $allowed The checked networks.
     * @return array{accounts?: array<string, string>, errors?: array<string, string>}
     */
    private function changes(array $body, array $allowed): array
    {
        if (!array_key_exists('accounts', $body) || null === $body['accounts']) {
            return ['accounts' => []];
        }
        $typed = $body['accounts'];
        if (!is_array($typed) || ([] !== $typed && JsValue::isList($typed))) {
            return ['errors' => []];
        }
        $accounts = [];
        $errors = [];
        foreach ($typed as $network => $raw) {
            $network = (string) $network;
            if (!SocialNetworks::isNetwork($network)) {
                return ['errors' => []];
            }
            if (null !== $raw && !is_string($raw)) {
                $errors[$network] = SocialNetworks::INVALID;
                continue;
            }
            $value = SocialNetworks::normalize($network, $raw ?? '');
            if ('' !== $value && !in_array($network, $allowed, true)) {
                $errors[$network] = SocialNetworks::NOT_ALLOWED;
                continue;
            }
            $refusal = SocialAccounts::refusal($network, $value, $this->remote);
            if (null !== $refusal) {
                $errors[$network] = $refusal;
                continue;
            }
            $accounts[$network] = SocialNetworks::WEBSITE === $network && '' !== $value
                ? esc_url_raw($value, ['https'])
                : $value;
        }

        return [] === $errors ? ['accounts' => $accounts] : ['errors' => $errors];
    }

    /**
     * The 400 answer, with the refused fields (never their values).
     *
     * @param array<string, string> $errors
     */
    private function invalid(array $errors): WP_REST_Response
    {
        return $this->json(
            ['status' => 'error', 'message' => self::INVALID, 'errors' => [] === $errors ? new stdClass() : $errors],
            400
        );
    }
}
