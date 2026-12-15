<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

/**
 * An extension's part of a member's personal data (specs/gamification.md §11.1 item 8, §11.4): exported with the
 * plugin's own groups (Tools → Export Personal Data, an exporter of its own), and erased by the personal data eraser
 * (decision D85) and when the member's WordPress account is deleted (decision D107), before the profile itself is
 * anonymized. Other members' data is not touched.
 */
interface PersonalDataHandler
{
    /**
     * The exporter's name in WordPress's tools, translated.
     */
    public function exporterName(): string;

    /**
     * One page of the member's export, in WordPress's format: items with `group_id`, `group_label`, `item_id` and
     * `data` (a list of `name`/`value` pairs).
     *
     * @param string $profileId The member's profile `_id`.
     * @param int    $page      The page, from 1.
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $profileId, int $page): array;

    /**
     * Erases at most `$limit` of the member's rows and returns how many it handled: fewer than `$limit` means
     * nothing is left (ErasureStep). Each call reads what is left, so a repeated call after a failure resumes.
     *
     * @param string $profileId The member's profile `_id`.
     */
    public function erase(string $profileId, int $limit): int;
}
