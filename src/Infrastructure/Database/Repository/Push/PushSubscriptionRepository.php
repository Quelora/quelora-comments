<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Push;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; nothing here is worth caching.

/**
 * `quelora_push_subscriptions` (decision D141): the members' browser push subscriptions.
 *
 * One row per push endpoint: subscribing an endpoint that is stored already updates its row, and gives it to the
 * member who subscribed last (a browser shared by two members notifies the one signed in now). A member keeps at
 * most MAX_PER_MEMBER subscriptions, the latest ones, as the cloud's profile keeps three (`Profile.js`, the
 * `pushSubscriptions` save hook).
 */
final class PushSubscriptionRepository extends Repository
{
    /** Subscriptions kept per member (browsers and devices), as in the cloud. */
    public const MAX_PER_MEMBER = 3;

    /**
     * @param wpdb              $db     WordPress database access.
     * @param TableRegistry     $tables Table names of the current site.
     * @param Clock             $clock  Row dates.
     * @param ObjectIdGenerator $ids    `_id` source.
     */
    public function __construct(wpdb $db, TableRegistry $tables, private Clock $clock, private ObjectIdGenerator $ids)
    {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a member's subscription; returns true when it is new, false when the endpoint's row was updated.
     *
     * @throws DatabaseError
     */
    public function save(
        string $profileId,
        string $subscriptionId,
        string $endpoint,
        string $p256dh,
        string $auth,
        string $platform
    ): bool {
        Guard::objectId($profileId);
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $values = [
            'profile_id' => $profileId,
            'subscription_id' => $subscriptionId,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'platform' => $platform,
            'updated_at' => $now,
        ];
        $hash = PushSubscriptionRecord::endpointHash($endpoint);
        $created = false;
        $existing = $this->idOfEndpoint($hash);
        if (null === $existing) {
            try {
                $this->insertRow(TableRegistry::PUSH_SUBSCRIPTIONS, $values + [
                    '_id' => $this->ids->generate(),
                    'endpoint' => $endpoint,
                    'endpoint_hash' => $hash,
                    'created_at' => $now,
                ]);
                $created = true;
            } catch (DuplicateRow) {
                // A concurrent request stored the same endpoint first: update its row below.
                $existing = $this->idOfEndpoint($hash);
            }
        }
        if (null !== $existing) {
            $this->updateRow(TableRegistry::PUSH_SUBSCRIPTIONS, $existing, $values);
        }
        $this->trim($profileId);

        return $created;
    }

    /**
     * A member's subscriptions, newest first; with `$ids`, only those rows.
     *
     * @param list<string>|null $ids Row ids.
     * @return list<PushSubscriptionRecord>
     * @throws DatabaseError
     */
    public function forProfile(string $profileId, ?array $ids = null): array
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        if (null === $ids) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s ORDER BY updated_at DESC, _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($profileId),
                    self::MAX_PER_MEMBER
                ),
                ARRAY_A
            );
        } else {
            $ids = array_values(array_unique(array_map([Guard::class, 'objectId'], $ids)));
            if ([] === $ids) {
                return [];
            }
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND _id IN ('
                    . implode(', ', array_fill(0, count($ids), '%s'))
                    . ') ORDER BY updated_at DESC, _id DESC',
                    array_merge([$table, Guard::objectId($profileId)], $ids)
                ),
                ARRAY_A
            );
        }

        return array_map([PushSubscriptionRecord::class, 'fromRow'], $this->allRows($rows, $table));
    }

    /**
     * A page of a member's subscriptions in creation order (personal data export).
     *
     * @return list<PushSubscriptionRecord>
     * @throws DatabaseError
     */
    public function page(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s ORDER BY created_at ASC, _id ASC LIMIT %d OFFSET %d',
                $table,
                Guard::objectId($profileId),
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map([PushSubscriptionRecord::class, 'fromRow'], $this->allRows($rows, $table));
    }

    /**
     * How many subscriptions a member has.
     *
     * @throws DatabaseError
     */
    public function countForProfile(string $profileId): int
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE profile_id = %s', $table, Guard::objectId($profileId))
        );
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * How many subscriptions the site has.
     *
     * @throws DatabaseError
     */
    public function countAll(): int
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * Removes the member's subscription the widget names; returns how many rows went.
     *
     * @throws DatabaseError
     */
    public function unsubscribe(string $profileId, string $subscriptionId): int
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE profile_id = %s AND subscription_id = %s',
                $table,
                Guard::objectId($profileId),
                $subscriptionId
            )
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * Removes one row (a subscription the push service reported gone); returns whether it existed.
     *
     * @throws DatabaseError
     */
    public function delete(string $id): bool
    {
        return $this->deleteById(TableRegistry::PUSH_SUBSCRIPTIONS, $id);
    }

    /**
     * Removes up to `$limit` of a member's subscriptions (personal data erasure); returns how many went.
     *
     * @throws DatabaseError
     */
    public function deleteForProfile(string $profileId, int $limit): int
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE profile_id = %s LIMIT %d',
                $table,
                Guard::objectId($profileId),
                max(1, $limit)
            )
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * Removes every subscription (the VAPID keys were rotated); returns how many went.
     *
     * @throws DatabaseError
     */
    public function deleteAll(): int
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * The `_id` of the endpoint's row, or null.
     *
     * @throws DatabaseError
     */
    private function idOfEndpoint(string $hash): ?string
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $id = $wpdb->get_var($wpdb->prepare('SELECT _id FROM %i WHERE endpoint_hash = %s', $table, $hash));
        $this->failOn(true, $table, 'read from');

        return is_string($id) ? $id : null;
    }

    /**
     * Keeps a member's MAX_PER_MEMBER latest subscriptions.
     *
     * @throws DatabaseError
     */
    private function trim(string $profileId): void
    {
        $table = $this->table(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb = $this->db;
        $old = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT _id FROM %i WHERE profile_id = %s ORDER BY updated_at DESC, _id DESC LIMIT 100 OFFSET %d',
                $table,
                $profileId,
                self::MAX_PER_MEMBER
            )
        );
        $this->failOn(true, $table, 'read from');
        foreach ($old as $id) {
            $this->deleteById(TableRegistry::PUSH_SUBSCRIPTIONS, (string) $id);
        }
    }
}
// phpcs:enable
