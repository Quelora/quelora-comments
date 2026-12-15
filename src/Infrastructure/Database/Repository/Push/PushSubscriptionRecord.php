<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Push;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_push_subscriptions` (decision D141): a member's browser push subscription, the cloud's
 * `pushSubscriptions[]` item (specs/data-model.md §4.1) in a table of its own.
 *
 * @immutable
 */
final class PushSubscriptionRecord
{
    /**
     * @param string $id             `_id`.
     * @param string $profileId      The member.
     * @param string $subscriptionId The widget's id of the subscription.
     * @param string $endpoint       The push service URL (checked by PushEndpoint before it is stored).
     * @param string $p256dh         The browser's public key, base64url.
     * @param string $auth           The authentication secret, base64url.
     * @param string $platform       `web`, `android`, `ios` or `other`.
     * @param string $createdAt      `datetime(3)`, UTC.
     * @param string $updatedAt      `datetime(3)`, UTC.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public string $subscriptionId,
        public string $endpoint,
        public string $p256dh,
        public string $auth,
        public string $platform,
        public string $createdAt,
        public string $updatedAt
    ) {
        Guard::objectId($id);
        Guard::objectId($profileId);
    }

    /**
     * The key of the endpoint's row: one row per push endpoint.
     */
    public static function endpointHash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'subscription_id'),
            Row::string($row, 'endpoint'),
            Row::string($row, 'p256dh'),
            Row::string($row, 'auth'),
            Row::string($row, 'platform'),
            Row::string($row, 'created_at'),
            Row::string($row, 'updated_at')
        );
    }
}
