<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use Closure;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use WP_Error;

/**
 * The plugin's personal data exporters (Tools → Export Personal Data). Each group of data is its own exporter, so
 * WordPress pages each one separately: page N of a list holds its rows N × PAGE − PAGE to N × PAGE − 1, in creation
 * order, and the last page is the first one shorter than PAGE.
 *
 * Groups: the profile, comments and replies, likes, bookmarks, shares, blocks, follows (both ways), follow requests
 * (sent and received), reports filed, notifications received, push subscriptions (decision D141) and profile links
 * (social accounts, decision D145). What each item
 * holds is in ExportItems. Each enabled extension with personal data adds its own exporter,
 * `quelora-comments-ext-<extension id>` (PersonalDataHandler).
 */
final class PersonalDataExporter
{
    /**
     * Rows per page and per exporter.
     */
    public const PAGE = 100;

    /**
     * Recordings per page of the audio group: up to 2 MiB each (plan specs/audio-comments.md §10).
     */
    public const AUDIO_PAGE = 5;

    /**
     * @param MemberLookup $members The member of the request.
     * @param ExportItems  $items   Reads and formats the member's rows.
     * @param int          $page    Rows per page (1 to 100).
     * @param ExtensionPoints|null $extensions The enabled extensions' personal data; null for none.
     */
    public function __construct(
        private MemberLookup $members,
        private ExportItems $items,
        private int $page = self::PAGE,
        private ?ExtensionPoints $extensions = null
    ) {
    }

    /**
     * The exporters to add to `wp_privacy_personal_data_exporters`, by key.
     *
     * @return array<string, array{exporter_friendly_name: string, callback: Closure}>
     */
    public function exporters(): array
    {
        $groups = [
            'profile' => __('Quelora Comments profile', 'quelora-comments'),
            'comments' => __('Quelora Comments comments', 'quelora-comments'),
            'likes' => __('Quelora Comments likes', 'quelora-comments'),
            'bookmarks' => __('Quelora Comments bookmarks', 'quelora-comments'),
            'shares' => __('Quelora Comments shares', 'quelora-comments'),
            'blocks' => __('Quelora Comments blocked members', 'quelora-comments'),
            'follows' => __('Quelora Comments follows', 'quelora-comments'),
            'follow-requests' => __('Quelora Comments follow requests', 'quelora-comments'),
            'reports' => __('Quelora Comments reports', 'quelora-comments'),
            'notifications' => __('Quelora Comments notifications', 'quelora-comments'),
            'push-subscriptions' => __('Quelora Comments push subscriptions', 'quelora-comments'),
            'audio' => __('Quelora Comments audio recordings', 'quelora-comments'),
            'social-links' => __('Quelora Comments profile links', 'quelora-comments'),
        ];
        $exporters = [];
        foreach ($groups as $group => $name) {
            $exporters['quelora-comments-' . $group] = [
                'exporter_friendly_name' => $name,
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->export($group, $email, $page),
            ];
        }

        foreach (null === $this->extensions ? [] : $this->extensions->personalData() as $id => $handler) {
            $exporters['quelora-comments-ext-' . $id] = [
                'exporter_friendly_name' => $handler->exporterName(),
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->exportExtension(
                    $id,
                    $email,
                    $page
                ),
            ];
        }

        return $exporters;
    }

    /**
     * One page of an extension's export. A failure of the extension is logged and asks for the export to run again,
     * as a database failure does.
     *
     * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
     */
    public function exportExtension(string $id, string $email, int $page = 1): array|WP_Error
    {
        $points = $this->extensions;
        $handler = null === $points ? null : ($points->personalData()[$id] ?? null);
        if (null === $points || null === $handler) {
            return ['data' => [], 'done' => true];
        }
        try {
            $member = $this->members->byEmail($email);
        } catch (DatabaseError) {
            return $this->failed();
        }
        if (null === $member) {
            return ['data' => [], 'done' => true];
        }
        $profileId = $member->profile->id;
        $result = $points->guard(
            $id,
            'exporting personal data',
            static fn (): array => $handler->export($profileId, max(1, $page)),
            null
        );

        return is_array($result) ? $result : $this->failed();
    }

    private function failed(): WP_Error
    {
        return new WP_Error(
            'quelora_comments_export_failed',
            __('Quelora Comments could not read this personal data. Run the export again.', 'quelora-comments')
        );
    }

    /**
     * One page of one group.
     *
     * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
     */
    public function export(string $group, string $email, int $page = 1): array|WP_Error
    {
        $limit = max(1, min('audio' === $group ? self::AUDIO_PAGE : self::PAGE, $this->page));
        try {
            $member = $this->members->byEmail($email);
            if (null === $member) {
                return ['data' => [], 'done' => true];
            }
            if ('profile' === $group) {
                return ['data' => $page > 1 ? [] : [$this->items->profile($member->profile)], 'done' => true];
            }
            [$rows, $items] = $this->items->page($group, $member->profile, max(0, $page - 1) * $limit, $limit);
        } catch (DatabaseError) {
            return $this->failed();
        }

        return ['data' => $items, 'done' => $rows < $limit];
    }
}
