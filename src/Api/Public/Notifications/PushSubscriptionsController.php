<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Notifications;

use Closure;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Integrations\WebPush\SubscriptionKeys;
use WP_REST_Response;

/**
 * `POST /notifications/subscribe` and `POST /notifications/unsubscribe` (specs/public-api.md §7; decision D141): the
 * routes the widget calls when a member turns Web Push on or off, with the cloud's bodies and answers.
 *
 * Authentication required, global and strict limiters like the cloud; without a persistent object cache each
 * request is counted in the rate events table (a subscription that only changes writes no new row).
 *
 * - Subscribe `{subscriptionId, platform?, endpoint, keys: {p256dh, auth}}` (`permissionGranted` is not read: the
 *   widget never sends it): 400 `{"error":"Incomplete subscription data"}` when a field is missing, 400
 *   `{"error":"Invalid subscription data"}` when the endpoint is not a public HTTPS push service (PushEndpoint) or
 *   the keys are not a P-256 point and a 16-byte secret, 403 `{"error":"Push notifications are off"}` while the
 *   administrator has push off; else 200 `{"success":true,"message":"Subscription created"|"Subscription
 *   updated","subscriptionId":…}`. The member's profile is created when missing, as the cloud's `getProfile` does.
 * - Unsubscribe `{subscriptionId}`: 400 `{"error":"subscriptionId required"}`, 404 `{"error":"Subscription not
 *   found"}`, else 200 `{"success":true,"message":"Unsubscribed successfully"}`. Works while push is off too.
 *
 * `POST /notifications/validate` stays unregistered: the community widget never calls it.
 */
final class PushSubscriptionsController extends Controller
{
    /** Platforms the cloud's schema accepts. */
    private const PLATFORMS = ['web', 'android', 'ios', 'other'];

    /** @var Closure(): bool */
    private Closure $enabled;

    /**
     * @param Actors                     $actors        The member's profile, created when missing.
     * @param UserProfiles               $members       The member's existing profile (unsubscribing creates none).
     * @param PushSubscriptionRepository $subscriptions The subscriptions.
     * @param PushEndpoint               $endpoints     Endpoints the site may call.
     * @param Closure(): bool            $enabled       Whether push is on.
     */
    public function __construct(
        private Actors $actors,
        private UserProfiles $members,
        private PushSubscriptionRepository $subscriptions,
        private PushEndpoint $endpoints,
        Closure $enabled
    ) {
        $this->enabled = $enabled;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'POST',
                '/notifications/subscribe',
                fn (ApiRequest $request): WP_REST_Response => $this->subscribe($request),
                auth: Route::AUTH_REQUIRED,
                rateEvents: true
            ),
            new Route(
                'POST',
                '/notifications/unsubscribe',
                fn (ApiRequest $request): WP_REST_Response => $this->unsubscribe($request),
                auth: Route::AUTH_REQUIRED,
                rateEvents: true
            ),
        ];
    }

    /**
     * `subscribeProfile`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function subscribe(ApiRequest $request): WP_REST_Response
    {
        $body = Input::body($request->wp);
        $id = $body['subscriptionId'] ?? null;
        $endpoint = $body['endpoint'] ?? null;
        $keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];
        if (
            !self::filled($id) || !self::filled($endpoint)
            || !self::filled($keys['p256dh'] ?? null) || !self::filled($keys['auth'] ?? null)
        ) {
            return $this->error(400, 'Incomplete subscription data');
        }
        $platform = $body['platform'] ?? 'web';
        $parsed = SubscriptionKeys::from($keys['p256dh'], $keys['auth']);
        if (
            null === $parsed || !self::validId((string) $id) || !$this->endpoints->accepts((string) $endpoint)
            || !in_array($platform, self::PLATFORMS, true)
        ) {
            return $this->error(400, 'Invalid subscription data');
        }
        if (!($this->enabled)()) {
            return $this->error(403, 'Push notifications are off');
        }
        $profile = $this->actors->ensure($request->requireUser());
        if (null === $profile) {
            return $this->error(404, 'Profile not found');
        }
        $created = $this->subscriptions->save(
            $profile->id,
            (string) $id,
            (string) $endpoint,
            Base64Url::encode($parsed->p256dh),
            Base64Url::encode($parsed->auth),
            (string) $platform
        );

        return $this->json([
            'success' => true,
            'message' => $created ? 'Subscription created' : 'Subscription updated',
            'subscriptionId' => (string) $id,
        ]);
    }

    /**
     * `unsubscribeProfile`.
     *
     * @throws DatabaseError
     */
    private function unsubscribe(ApiRequest $request): WP_REST_Response
    {
        $id = Input::body($request->wp)['subscriptionId'] ?? null;
        if (!self::filled($id)) {
            return $this->error(400, 'subscriptionId required');
        }
        $profile = $this->members->find($request->requireUser()->userId);
        if (
            null === $profile || !self::validId((string) $id)
            || 0 === $this->subscriptions->unsubscribe($profile->id, (string) $id)
        ) {
            return $this->error(404, 'Subscription not found');
        }

        return $this->json(['success' => true, 'message' => 'Unsubscribed successfully']);
    }

    /**
     * A non-empty string.
     */
    private static function filled(mixed $value): bool
    {
        return is_string($value) && '' !== trim($value);
    }

    /**
     * The widget's id of a subscription (a SHA-256 in hexadecimal; other clients may send another token).
     */
    private static function validId(string $id): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $id);
    }
}
