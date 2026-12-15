<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Privacy;

use Closure;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Cloud\Sync\CloudSyncApi;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use WP_Error;
use WP_User;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * WordPress's personal data tools in cloud mode (Tools → Export and Erase Personal Data; specs/cloud-mode.md §6.1,
 * §6.2, decisions D98, D112): the member's data held by Quelora Cloud, through the cloud's export and erase routes
 * (C6), called while WordPress runs the request and paged as WordPress pages exporters and erasers.
 *
 * Registered only in cloud mode (Plugin), next to the plugin's own exporters and eraser, which keep covering the copy
 * of the community tables the site still holds (decision D96 keeps them frozen; a personal data request is the one
 * write they take in cloud mode).
 *
 * - Exporter `quelora-comments-cloud`, added only when the cloud reports the routes (`capabilities.privacy`, recorded
 *   at connect and at each connection test): the cloud answers WordPress's exporter items, which pass through with
 *   `quelora-cloud-` before their `group_id` and `item_id`, so they never merge with the local exporters' items of
 *   the same comments.
 * - Eraser `quelora-comments-cloud`: the cloud's `erase` mode (decision D85: texts replaced, relations removed,
 *   profile anonymized), page by page. Once the cloud says `done` the SEO snapshots are forgotten, since they may show
 *   the member's name and comments. Without the routes it erases nothing and says so in WordPress's report, which a
 *   site can meet only on a development site (decision D98 blocks the switch elsewhere). While the site's tenant is
 *   suspended (decision D150) the cloud still accepts the erasure and the export (bridge contract §7.17), so both
 *   work as usual. The `quelora_cloud_suspended` branch below is only a fallback for an older cloud that refuses the
 *   erasure of a suspended tenant: the snapshots are forgotten anyway and WordPress shows why the cloud's copy stays.
 *
 * The member is the WordPress account with the request's e-mail address, and the cloud profile its `author`
 * (specs/identifiers.md). A failed call answers a WP_Error, which WordPress shows; the request can be run again.
 */
final class CloudPrivacyTools
{
    /** Key of the exporter and of the eraser. */
    public const KEY = 'quelora-comments-cloud';

    /** Prefix of the cloud's `group_id` and `item_id` values. */
    public const ITEM_PREFIX = 'quelora-cloud-';

    /** @var Closure(): ?CloudClient */
    private Closure $client;

    /**
     * @param Closure(): ?CloudClient $client    The client of the saved connection; null when none is saved.
     * @param CloudStatus             $status    Whether the cloud reported the routes.
     * @param CloudThreadSnapshots    $snapshots Forgotten after an erasure.
     */
    public function __construct(Closure $client, private CloudStatus $status, private CloudThreadSnapshots $snapshots)
    {
        $this->client = $client;
    }

    /**
     * Registers the filters, after the plugin's own.
     */
    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'addExporters'], 20);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'addErasers'], 20);
    }

    /**
     * `wp_privacy_personal_data_exporters`.
     *
     * @param mixed $exporters The exporters registered so far.
     * @return mixed
     */
    public function addExporters(mixed $exporters): mixed
    {
        if (!is_array($exporters) || !$this->status->offersPrivacy()) {
            return $exporters;
        }
        $exporters[self::KEY] = [
            'exporter_friendly_name' => __('Quelora Comments in Quelora Cloud', 'quelora-comments'),
            'callback' => [$this, 'export'],
        ];

        return $exporters;
    }

    /**
     * `wp_privacy_personal_data_erasers`.
     *
     * @param mixed $erasers The erasers registered so far.
     * @return mixed
     */
    public function addErasers(mixed $erasers): mixed
    {
        if (!is_array($erasers)) {
            return $erasers;
        }
        $erasers[self::KEY] = [
            'eraser_friendly_name' => __('Quelora Comments in Quelora Cloud', 'quelora-comments'),
            'callback' => [$this, 'erase'],
        ];

        return $erasers;
    }

    /**
     * The exporter callback: one page of the cloud's export.
     *
     * @param string $email The request's e-mail address.
     * @param int    $page  The page WordPress asks for (from 1).
     * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
     */
    public function export(string $email, int $page = 1): array|WP_Error
    {
        $author = self::author($email);
        if (null === $author) {
            return ['data' => [], 'done' => true];
        }
        try {
            $answer = $this->api()->exportPage($author, max(1, $page));
        } catch (CloudFailure) {
            return new WP_Error(
                'quelora_comments_cloud_export_failed',
                __('Quelora Cloud could not export this personal data. Run the export again.', 'quelora-comments')
            );
        }

        return ['data' => self::items($answer['data'] ?? null), 'done' => false !== ($answer['done'] ?? true)];
    }

    /**
     * The eraser callback: one page of the cloud's erasure.
     *
     * @param string $email The request's e-mail address.
     * @param int    $page  The page WordPress asks for (from 1).
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
     */
    public function erase(string $email, int $page = 1): array|WP_Error
    {
        if (!$this->status->offersPrivacy()) {
            return [
                'items_removed' => false,
                'items_retained' => true,
                'messages' => [sprintf(
                    /* translators: %s: the address of Quelora Cloud's privacy policy. */
                    __(
                        'Quelora Cloud does not offer the erasure of personal data yet: nothing was erased. See %s',
                        'quelora-comments'
                    ),
                    CloudLegal::PRIVACY_URL
                )],
                'done' => true,
            ];
        }
        $author = self::author($email);
        if (null === $author) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }
        try {
            $answer = $this->api()->erasePage($author, 'erase', max(1, $page));
        } catch (CloudFailure $failure) {
            if (CloudFailure::SUSPENDED === $failure->kind) {
                // Fallback for an older cloud that refuses the erasure of a suspended tenant (D150; bridge contract
                // §7.17 keeps the route open). What the site shows of the cloud's threads is forgotten at once, so
                // the person's name and comments leave the site's pages now.
                $this->snapshots->forgetAll();

                return new WP_Error(
                    CloudFailure::SUSPENDED,
                    __(
                        'The Quelora Cloud account is suspended: the data it holds was not erased. Run it later.',
                        'quelora-comments'
                    )
                );
            }

            return new WP_Error(
                'quelora_comments_cloud_erasure_failed',
                __('Quelora Cloud could not erase this personal data. Run the erasure again.', 'quelora-comments')
            );
        }
        $done = false !== ($answer['done'] ?? true);
        if ($done) {
            $this->snapshots->forgetAll();
        }
        $retained = true === ($answer['items_retained'] ?? null);

        return [
            'items_removed' => true === ($answer['items_removed'] ?? null),
            'items_retained' => $retained,
            // The cloud's own messages are never passed on: WordPress's privacy screen inserts the messages as HTML
            // (security review S-22). The plugin says what WordPress needs in its own words.
            'messages' => $retained ? [sprintf(
                /* translators: %s: the address of Quelora Cloud's privacy policy. */
                __('Quelora Cloud kept some of this personal data, as its privacy policy says: %s', 'quelora-comments'),
                CloudLegal::PRIVACY_URL
            )] : [],
            'done' => $done,
        ];
    }

    /**
     * The sync routes of the saved connection.
     *
     * @throws CloudFailure When no connection is saved.
     */
    private function api(): CloudSyncApi
    {
        $client = ($this->client)();
        if (null === $client) {
            throw new CloudFailure(CloudFailure::AUTH, 'not_connected');
        }

        return new CloudSyncApi($client);
    }

    /**
     * The `author` of the account with this e-mail address, or null.
     */
    private static function author(string $email): ?string
    {
        $user = get_user_by('email', $email);

        return $user instanceof WP_User && $user->ID > 0 ? AuthorId::fromUserId($user->ID) : null;
    }

    /**
     * The cloud's items in WordPress's exporter format, their ids prefixed; anything else is dropped.
     *
     * @return list<array{group_id: string, group_label: string, item_id: string,
     *                    data: list<array{name: string, value: string}>}>
     */
    private static function items(mixed $items): array
    {
        $valid = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (
                !is_array($item) || !is_string($item['group_id'] ?? null) || !is_string($item['item_id'] ?? null)
                || !is_array($item['data'] ?? null)
            ) {
                continue;
            }
            $data = [];
            foreach ($item['data'] as $pair) {
                if (is_array($pair) && is_string($pair['name'] ?? null) && is_scalar($pair['value'] ?? null)) {
                    $data[] = ['name' => $pair['name'], 'value' => (string) $pair['value']];
                }
            }
            $label = is_string($item['group_label'] ?? null) && '' !== $item['group_label']
                ? $item['group_label']
                : __('Quelora Cloud', 'quelora-comments');
            $valid[] = [
                'group_id' => self::ITEM_PREFIX . $item['group_id'],
                'group_label' => $label,
                'item_id' => self::ITEM_PREFIX . $item['item_id'],
                'data' => $data,
            ];
        }

        return $valid;
    }
}
