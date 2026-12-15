<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Push;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Notifications\Push\PushDelivery;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Integrations\WebPush\InvalidPushKeyFile;
use Quelora\Comments\Integrations\WebPush\PushKeyFile;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The Push section of the Settings tab (decision D141): the site's Web Push switch, its VAPID keys and a test
 * notification. Only `manage_options` users.
 *
 * - `GET /settings/push`: `{"success": true, "enabled": bool, "publicKey": string|null, "createdAt":
 *   int|null, "keyUnreadable": bool, "subscriptions": int, "mySubscriptions": int, "cloud": bool}`. In cloud mode
 *   Quelora Cloud sends push with its own keys, and the section only says so.
 * - `PUT /settings/push` `{"enabled": bool}`: turns push on (making the keys the first time) or off, and answers the
 *   same shape; 400 `invalid_value` for anything but a boolean. Turning push off keeps the subscriptions: the widget
 *   stops offering push and nothing is sent until it is on again.
 * - `POST /settings/push/rotate`: new keys; every subscription is removed, since only the old keys reach it (the
 *   widget subscribes again, with the new key, for members who allowed notifications). Answers the same shape.
 * - `POST /settings/push/export` (decision D153): the key file, `{"format": "quelora-push-keys", "version": 1,
 *   "publicKey": "<base64url>", "privateKey": "<base64url>", "createdAt": <unix>}` (PushKeyFile), with
 *   `Cache-Control: no-store, private`. The only answer that carries the private key; it is never logged. POST, so
 *   no link, prefetch or cache can fetch it. 409 `no_keys` without keys, 409 `key_unreadable` when the private key no
 *   longer decrypts (the administrator imports a key file or rotates).
 * - `POST /settings/push/import` (D153), a key file as the body: 400 `invalid_format`, `unsupported_version`,
 *   `invalid_encoding`, `invalid_private_key`, `invalid_public_key` or `key_mismatch` when it is refused (nothing
 *   changes). Otherwise the state above plus `{"imported": "unchanged"|"restored"|"replaced", "removed": int}`:
 *   `unchanged` (the site's own pair, nothing written), `restored` (the site's public key, whose private half no
 *   longer decrypted, usable again; the subscriptions keep working), `replaced` (other keys: every subscription is
 *   removed, as by a rotation). The switch stays as it is. It works when the stored private key no longer decrypts:
 *   that is the move to a server with other salts.
 * - `POST /settings/push/test`: sends a test notification to the administrator's own subscriptions, now, and
 *   answers `{"success": true, "sent": int, "failed": int, "removed": int}`; 409 `push_off` while push is off, 409
 *   `not_subscribed` without a subscription of theirs.
 *
 * Every route is local (CloudPolicy::LOCAL): the keys and subscriptions are the site's own, and Quelora Cloud has
 * no push settings to proxy. In cloud mode the writes answer 409 `cloud_mode` and change nothing.
 */
final class PushController extends AdminController
{
    /** @var Closure(): int */
    private Closure $currentUser;

    /** @var Closure(): string */
    private Closure $home;

    /**
     * @param PushKeys                   $keys          The switch and the keys.
     * @param PushSubscriptionRepository $subscriptions The members' subscriptions.
     * @param UserProfiles               $members       The administrator's profile.
     * @param PushDelivery               $delivery      Sends the test.
     * @param CloudMode                  $mode          Whether the site is in cloud mode.
     * @param Closure(): int             $currentUser   The WordPress user making the request.
     * @param Closure(): string          $home          The address the test opens.
     */
    public function __construct(
        private PushKeys $keys,
        private PushSubscriptionRepository $subscriptions,
        private UserProfiles $members,
        private PushDelivery $delivery,
        private CloudMode $mode,
        Closure $currentUser,
        Closure $home
    ) {
        $this->currentUser = $currentUser;
        $this->home = $home;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/settings/push',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->current(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                '/settings/push',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/push/rotate',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->rotate(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/push/export',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->export(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/push/import',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->import($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/push/test',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->test(),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     * @throws DatabaseError
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        $value = Input::body($request)['enabled'] ?? null;
        if (!is_bool($value)) {
            return $this->json(
                ['success' => false, 'code' => 'invalid_value', 'error' => 'enabled must be true or false.'],
                400
            );
        }
        $this->keys->setEnabled($value);

        return $this->current();
    }

    /**
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     * @throws DatabaseError
     */
    private function rotate(): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        $this->keys->rotate();
        $this->subscriptions->deleteAll();

        return $this->current();
    }

    /**
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     */
    private function export(): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        if (null === $this->keys->state()['publicKey']) {
            return $this->json(
                ['success' => false, 'code' => 'no_keys', 'error' => 'There are no push keys to export yet.'],
                409
            );
        }
        $pair = $this->keys->exportable();
        if (null === $pair) {
            return $this->json(
                [
                    'success' => false,
                    'code' => 'key_unreadable',
                    'error' => 'The private key no longer decrypts here: import a key file or rotate the keys.',
                ],
                409
            );
        }
        $response = $this->json(PushKeyFile::contents(...$pair));
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     * @throws DatabaseError
     */
    private function import(WP_REST_Request $request): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        try {
            [$private, $public, $createdAt] = PushKeyFile::read(Input::body($request));
        } catch (InvalidPushKeyFile $refused) {
            return $this->json(
                ['success' => false, 'code' => $refused->reason(), 'error' => $refused->getMessage()],
                400
            );
        }
        $outcome = $this->keys->import($private, $public, $createdAt);
        $removed = PushKeys::IMPORT_REPLACED === $outcome ? $this->subscriptions->deleteAll() : 0;
        $answer = $this->current();
        $answer->set_data(['imported' => $outcome, 'removed' => $removed] + (array) $answer->get_data());

        return $answer;
    }

    /**
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     * @throws DatabaseError
     */
    private function test(): WP_REST_Response
    {
        if ($this->cloud()) {
            return $this->cloudMode();
        }
        if (!$this->keys->enabled()) {
            return $this->json(
                ['success' => false, 'code' => 'push_off', 'error' => 'Turn push notifications on first.'],
                409
            );
        }
        $profile = $this->members->find(($this->currentUser)());
        $mine = null === $profile ? [] : $this->subscriptions->forProfile($profile->id);
        if ([] === $mine) {
            return $this->json(
                [
                    'success' => false,
                    'code' => 'not_subscribed',
                    'error' => 'Turn on push notifications in the widget on this browser first.',
                ],
                409
            );
        }
        $batch = $this->delivery->deliver($mine, (string) wp_json_encode([
            'title' => __('Quelora Comments', 'quelora-comments'),
            'body' => __('Push notifications work on this browser.', 'quelora-comments'),
            'type' => 'test',
            'url' => ($this->home)(),
        ]));

        return $this->json(['success' => true] + $batch->counts());
    }

    /**
     * @throws CryptoUnavailable
     * @throws InvalidEncryptionKey
     * @throws DatabaseError
     */
    private function current(): WP_REST_Response
    {
        $state = $this->keys->state();
        $profile = $this->members->find(($this->currentUser)());

        return $this->json([
            'success' => true,
            'enabled' => $state['enabled'],
            'publicKey' => $state['publicKey'],
            'createdAt' => $state['createdAt'],
            'keyUnreadable' => $this->keys->unreadable(),
            'subscriptions' => $this->subscriptions->countAll(),
            'mySubscriptions' => null === $profile ? 0 : $this->subscriptions->countForProfile($profile->id),
            'cloud' => $this->cloud(),
        ]);
    }

    private function cloud(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    private function cloudMode(): WP_REST_Response
    {
        return $this->json(
            [
                'success' => false,
                'code' => 'cloud_mode',
                'error' => 'Quelora Cloud sends push notifications in cloud mode.',
            ],
            409
        );
    }
}
