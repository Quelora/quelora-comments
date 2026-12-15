<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Privacy;

use Closure;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Extensions\PersonalDataHandler;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use wpdb;

/**
 * A member's gamification data in WordPress's personal data tools (specs/gamification.md §11.4), through the core's
 * privacy point (§11.1 item 8): its own exporter, `quelora-comments-ext-gamification`, and a step of the personal data
 * eraser (D85) and of the removal of a deleted account's data (D107).
 *
 * The export lists, a page of PAGE items at a time, the member's points and coins (balances, points, level, streaks),
 * their items (name, quantity, whether in use), their quest progress (quest, period, count, status, claimed) and their
 * history (date, type, source, coins, points, description). The erasure deletes, in bounded batches, the member's
 * queued events, quest progress, items, history and points row; other members' rows are not touched, and the images
 * of the shop are not the member's. Once nothing is left the leaderboard and the member's cached profile fields are
 * dropped, so the member leaves the leaderboard at once.
 */
final class GamificationPersonalData extends TableAccess implements PersonalDataHandler
{
    /** Items per page of the export. */
    public const PAGE = 100;

    /** The tables erased, in order: the points row last, so a page that stops early finds the member again. */
    private const ERASED = [
        GamificationTables::EVENTS,
        GamificationTables::QUEST_PROGRESSES,
        GamificationTables::INVENTORIES,
        GamificationTables::LEDGERS,
        GamificationTables::PROFILES,
    ];

    /** @var Closure(): string */
    private Closure $month;

    /** @var Closure(): void */
    private Closure $erased;

    /**
     * @param Closure(): string $month  The site's current month (`YYYY-MM`): stored monthly points of another month
     *                                  are 0.
     * @param Closure(): void   $erased Called once a member's data is gone: drops the cached leaderboard and fields.
     * @param int               $page   Items per export page.
     */
    public function __construct(
        wpdb $db,
        GamificationTables $tables,
        Closure $month,
        Closure $erased,
        private int $page = self::PAGE
    ) {
        parent::__construct($db, $tables);
        $this->month = $month;
        $this->erased = $erased;
    }

    public function exporterName(): string
    {
        return __('Quelora Comments points and items', 'quelora-comments');
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function export(string $profileId, int $page): array
    {
        $limit = max(1, $this->page);
        $offset = max(0, $page - 1) * $limit;
        $groups = [
            'profile' => null === $this->profile($profileId) ? 0 : 1,
            'items' => $this->count(GamificationTables::INVENTORIES, $profileId),
            'quests' => $this->count(GamificationTables::QUEST_PROGRESSES, $profileId),
            'history' => $this->count(GamificationTables::LEDGERS, $profileId),
        ];
        $items = [];
        $start = 0;
        foreach ($groups as $group => $count) {
            $from = max($offset, $start);
            $to = min($offset + $limit, $start + $count);
            if ($from < $to) {
                array_push($items, ...$this->items($group, $profileId, $from - $start, $to - $from));
            }
            $start += $count;
        }

        return ['data' => $items, 'done' => $offset + $limit >= $start];
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function erase(string $profileId, int $limit): int
    {
        $wpdb = $this->db;
        $handled = 0;
        foreach (self::ERASED as $base) {
            $left = $limit - $handled;
            if ($left <= 0) {
                return $handled;
            }
            $table = $this->table($base);
            $handled += $this->write(
                $wpdb->prepare('DELETE FROM %i WHERE profile_id = %s LIMIT %d', $table, $profileId, $left),
                $table,
                'erase from'
            );
        }
        if ($handled < $limit) {
            ($this->erased)();
        }

        return $handled;
    }

    /**
     * The items of one group, `$count` of them from `$offset`.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function items(string $group, string $profileId, int $offset, int $count): array
    {
        $wpdb = $this->db;
        $items = [];
        switch ($group) {
            case 'profile':
                $row = $this->profile($profileId);
                if (null !== $row) {
                    $monthly = ($this->month)() === $row['monthly_period'] ? (string) $row['monthlyPoints'] : '0';
                    $items[] = $this->item('points', (string) $row['_id'], [
                        __('Coins', 'quelora-comments') => (string) $row['walletBalance'],
                        __('Points', 'quelora-comments') => (string) $row['lifetimePoints'],
                        __('Points this month', 'quelora-comments') => $monthly,
                        __('Level', 'quelora-comments') => self::text($row['levelName']),
                        __('Current streak (days)', 'quelora-comments') => (string) $row['streaks_current'],
                        __('Longest streak (days)', 'quelora-comments') => (string) $row['streaks_longest'],
                        __('Last active day', 'quelora-comments') => self::text($row['streaks_lastActionDate']),
                        __('Last streak reward', 'quelora-comments') => self::text($row['streaks_lastClaimDate']),
                        __('Streak freezes', 'quelora-comments') => (string) $row['streaks_freezeInventory'],
                        __('Updated', 'quelora-comments') => self::date($row['updated_at']),
                    ]);
                }
                break;
            case 'items':
                $table = $this->table(GamificationTables::INVENTORIES);
                $rows = $this->rows(
                    $wpdb->prepare(
                        'SELECT i._id, i.quantity, i.isActive, i.created_at, s.name FROM %i i LEFT JOIN %i s '
                        . 'ON s._id = i.item_id WHERE i.profile_id = %s ORDER BY i._id LIMIT %d OFFSET %d',
                        $table,
                        $this->table(GamificationTables::SHOP_ITEMS),
                        $profileId,
                        $count,
                        $offset
                    ),
                    $table
                );
                foreach ($rows as $row) {
                    $items[] = $this->item('items', (string) $row['_id'], [
                        __('Item', 'quelora-comments') => self::text($row['name']),
                        __('Quantity', 'quelora-comments') => (string) $row['quantity'],
                        __('In use', 'quelora-comments') => self::yes($row['isActive']),
                        __('Date', 'quelora-comments') => self::date($row['created_at']),
                    ]);
                }
                break;
            case 'quests':
                $table = $this->table(GamificationTables::QUEST_PROGRESSES);
                $rows = $this->rows(
                    $wpdb->prepare(
                        'SELECT p._id, p.periodId, p.currentCount, p.targetCount, p.status, p.isClaimed, p.claimedAt, '
                        . 'p.updated_at, q.title FROM %i p LEFT JOIN %i q ON q._id = p.quest_id '
                        . 'WHERE p.profile_id = %s ORDER BY p._id LIMIT %d OFFSET %d',
                        $table,
                        $this->table(GamificationTables::QUESTS),
                        $profileId,
                        $count,
                        $offset
                    ),
                    $table
                );
                foreach ($rows as $row) {
                    $claimed = null === $row['claimedAt'] ? null : self::date($row['claimedAt']);
                    $items[] = $this->item('quests', (string) $row['_id'], [
                        __('Quest', 'quelora-comments') => self::text($row['title']),
                        __('Period', 'quelora-comments') => (string) $row['periodId'],
                        __('Progress', 'quelora-comments') => $row['currentCount'] . ' / ' . $row['targetCount'],
                        __('Completed', 'quelora-comments') => self::yes('COMPLETED' === $row['status']),
                        __('Reward claimed', 'quelora-comments') => self::yes($row['isClaimed']),
                        __('Claimed', 'quelora-comments') => $claimed,
                        __('Updated', 'quelora-comments') => self::date($row['updated_at']),
                    ]);
                }
                break;
            default:
                $table = $this->table(GamificationTables::LEDGERS);
                $rows = $this->rows(
                    $wpdb->prepare(
                        'SELECT _id, amount, xpAmount, type, source, description, created_at FROM %i '
                        . 'WHERE profile_id = %s ORDER BY created_at, _id LIMIT %d OFFSET %d',
                        $table,
                        $profileId,
                        $count,
                        $offset
                    ),
                    $table
                );
                foreach ($rows as $row) {
                    $items[] = $this->item('history', (string) $row['_id'], [
                        __('Date', 'quelora-comments') => self::date($row['created_at']),
                        __('Type', 'quelora-comments') => (string) $row['type'],
                        __('Source', 'quelora-comments') => (string) $row['source'],
                        __('Coins', 'quelora-comments') => (string) $row['amount'],
                        __('Points', 'quelora-comments') => (string) $row['xpAmount'],
                        __('Description', 'quelora-comments') => self::text($row['description']),
                    ]);
                }
        }

        return $items;
    }

    /**
     * The member's points row with the name of their level.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    private function profile(string $profileId): ?array
    {
        $wpdb = $this->db;
        $table = $this->table(GamificationTables::PROFILES);

        return $this->row(
            $wpdb->prepare(
                'SELECT g.*, l.name AS levelName FROM %i g LEFT JOIN %i l ON l._id = g.currentLevel '
                . 'WHERE g.profile_id = %s',
                $table,
                $this->table(GamificationTables::LEVELS),
                $profileId
            ),
            $table
        );
    }

    /**
     * The member's rows of a table.
     *
     * @throws DatabaseError
     */
    private function count(string $base, string $profileId): int
    {
        $wpdb = $this->db;
        $table = $this->table($base);
        $row = $this->row(
            $wpdb->prepare('SELECT COUNT(*) AS n FROM %i WHERE profile_id = %s', $table, $profileId),
            $table
        );

        return (int) ($row['n'] ?? 0);
    }

    /**
     * One item of WordPress's export: empty values left out.
     *
     * @param array<string, string|null> $values Name => value.
     * @return array<string, mixed>
     */
    private function item(string $group, string $id, array $values): array
    {
        $data = [];
        foreach ($values as $name => $value) {
            if (null !== $value && '' !== $value) {
                $data[] = ['name' => (string) $name, 'value' => $value];
            }
        }

        return [
            'group_id' => 'quelora-comments-gamification-' . $group,
            'group_label' => match ($group) {
                'points' => __('Points and coins', 'quelora-comments'),
                'items' => __('Shop items', 'quelora-comments'),
                'quests' => __('Quests', 'quelora-comments'),
                default => __('Points and coins history', 'quelora-comments'),
            },
            'group_description' => match ($group) {
                'points' => __('The member\'s points, coins, level and streak in the comments.', 'quelora-comments'),
                'items' => __('The items the member bought with coins.', 'quelora-comments'),
                'quests' => __('The member\'s progress in the quests of the comments.', 'quelora-comments'),
                default => __('Every change of the member\'s points and coins.', 'quelora-comments'),
            },
            'item_id' => 'quelora-comments-gamification-' . $group . '-' . $id,
            'data' => $data,
        ];
    }

    private static function text(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }

    private static function yes(mixed $value): string
    {
        return (bool) $value ? __('Yes', 'quelora-comments') : __('No', 'quelora-comments');
    }

    /**
     * A stored date (`datetime(3)`, UTC) to the second, as the core's export writes it.
     */
    private static function date(mixed $stored): string
    {
        return substr((string) $stored, 0, 19) . ' UTC';
    }
}
