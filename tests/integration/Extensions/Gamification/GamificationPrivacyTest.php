<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Closure;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\Gamification\Api\MemberReadsController;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\PersonalDataHandler;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use WP_Error;

/**
 * Members' gamification data in WordPress's personal data tools (specs/gamification.md §11.4): the export lists
 * their points, items, quests and history; the eraser removes every row of theirs, events included, before the
 * profile goes, drops the cached leaderboard and leaves the other members' rows alone; `profile.erased` sweeps what
 * was written meanwhile.
 */
final class GamificationPrivacyTest extends ShopTestCase
{
    private const EXPORTER = 'quelora-comments-ext-' . GamificationExtension::ID;

    /** The member's tables, events included. */
    private const MEMBER_TABLES = [
        GamificationTables::PROFILES,
        GamificationTables::LEDGERS,
        GamificationTables::INVENTORIES,
        GamificationTables::QUEST_PROGRESSES,
        GamificationTables::EVENTS,
    ];

    private string $email = '';

    private string $quest = '';

    private string $frameItem = '';

    public function set_up(): void
    {
        parent::set_up();
        $this->quest = $this->addQuest(['title' => 'Comment twice']);
        $this->frameItem = $this->frame('Gold frame', 10);
        foreach ([$this->user1, $this->user2] as $user) {
            $profileId = $this->fund($user, 50);
            $this->assertSame(200, $this->buy($user['token'], $this->frameItem)->get_status());
            $row = $this->rowOf($user['token'], $this->frameItem);
            $this->assertSame(200, $this->act('equip', $user['token'], $row)->get_status());
            $this->assertNotNull($this->profileRow($profileId));
        }
        $this->email = (string) get_userdata($this->user1['userId'])->user_email;
    }

    public function test_the_export_lists_points_items_quests_and_history(): void
    {
        $items = $this->exported($this->email);

        $groups = array_count_values(array_column($items, 'group_id'));
        $this->assertSame(1, $groups['quelora-comments-gamification-points'] ?? 0);
        $this->assertSame(1, $groups['quelora-comments-gamification-items'] ?? 0);
        $this->assertSame(1, $groups['quelora-comments-gamification-quests'] ?? 0);
        $profileId = (string) $this->user1['profile']->id;
        $this->assertSame(count($this->ledger($profileId)), $groups['quelora-comments-gamification-history'] ?? 0);

        $byGroup = [];
        foreach ($items as $item) {
            $byGroup[$item['group_id']][] = array_column($item['data'], 'value', 'name');
        }
        $points = $byGroup['quelora-comments-gamification-points'][0];
        [$coins, $lifetime] = $this->totals($profileId);
        $this->assertSame((string) $coins, $points['Coins']);
        $this->assertSame((string) $lifetime, $points['Points']);
        $this->assertNotSame('', $points['Level']);
        $item = $byGroup['quelora-comments-gamification-items'][0];
        $this->assertSame(['Gold frame', '1', 'Yes'], [$item['Item'], $item['Quantity'], $item['In use']]);
        $this->assertSame('Comment twice', $byGroup['quelora-comments-gamification-quests'][0]['Quest']);
        $this->assertSame('1 / 2', $byGroup['quelora-comments-gamification-quests'][0]['Progress']);
        foreach ($byGroup['quelora-comments-gamification-history'] as $entry) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC$/', $entry['Date']);
        }

        $this->assertSame([], $this->exported('nobody@example.org'));
    }

    public function test_the_eraser_removes_every_row_of_the_member_and_only_theirs(): void
    {
        $member = (string) $this->user1['profile']->id;
        $other = (string) $this->user2['profile']->id;
        $before = $this->rowsOf($other);
        foreach (self::MEMBER_TABLES as $table) {
            $this->assertGreaterThan(0, $this->countRows($table, $member), "{$table}: the member has rows");
        }
        // A persistent cache keeps the leaderboard's version between requests: its bump is what drops it.
        $this->usePersistentCache();
        $leaderboard = $this->leaderboardVersion();

        // Pages of 2: the rows take several calls, and the profile goes last.
        $responses = $this->erased($this->email, 2);

        $this->assertGreaterThan(1, count($responses));
        $this->assertTrue(end($responses)['items_removed']);
        foreach (self::MEMBER_TABLES as $table) {
            $this->assertSame(0, $this->countRows($table, $member), "{$table}: nothing of the member is left");
        }
        $this->assertSame($before, $this->rowsOf($other), "The other member's rows stay.");
        $this->assertNotSame($leaderboard, $this->leaderboardVersion());
        $this->assertSame(0, $this->countRowsOfCore($member), 'The profile is anonymized, not removed.');
    }

    public function test_profile_erased_sweeps_rows_written_during_the_erasure(): void
    {
        $member = (string) $this->user1['profile']->id;
        // An extension erased after this one: while it runs, a late row of the member lands in the ledger.
        RecordingExtension::into($this->extensions, function (ExtensionHooks $hooks) use ($member): void {
            $hooks->personalData(new class (function () use ($member): void {
                $this->lateLedgerRow($member);
            }) implements PersonalDataHandler {
                public function __construct(private Closure $late)
                {
                }

                public function exporterName(): string
                {
                    return 'Late';
                }

                public function export(string $profileId, int $page): array
                {
                    return ['data' => [], 'done' => true];
                }

                public function erase(string $profileId, int $limit): int
                {
                    ($this->late)();

                    return 0;
                }
            });
        });

        $this->erased($this->email, 100);

        $this->assertSame(0, $this->countRows(GamificationTables::LEDGERS, $member), 'profile.erased swept it.');
    }

    public function test_a_deleted_account_drops_the_cached_leaderboard(): void
    {
        // A persistent cache keeps the leaderboard's version between requests: its bump is what drops it.
        $this->usePersistentCache();
        $leaderboard = $this->leaderboardVersion();

        $this->extensions?->deliver(new DomainEvent(
            '6a00000000000000000ff002',
            DomainEvent::ACCOUNT_DELETED,
            '2026-01-02 03:04:05.000',
            null,
            new EventMember((string) $this->user1['profile']->id, false, null)
        ));

        $this->assertNotSame($leaderboard, $this->leaderboardVersion());
        $this->assertSame([], $this->reports);
    }

    /**
     * The leaderboard's cache version, as the next request reads it.
     */
    private function leaderboardVersion(): string
    {
        return (new CacheService($this->backend))->version(MemberReadsController::LEADERBOARD_TAG);
    }

    /**
     * Every export item of the extension's exporter for an address.
     *
     * @return list<array<string, mixed>>
     */
    private function exported(string $email): array
    {
        $exporters = $this->tools(100)->addExporters([]);
        $this->assertIsArray($exporters);
        $this->assertArrayHasKey(self::EXPORTER, $exporters);
        $items = [];
        for ($page = 1; $page <= 50; ++$page) {
            $response = $exporters[self::EXPORTER]['callback']($email, $page);
            $this->assertNotInstanceOf(WP_Error::class, $response);
            $this->assertIsArray($response);
            $items = array_merge($items, $response['data']);
            if ($response['done']) {
                return $items;
            }
        }
        $this->fail('The exporter never finished.');
    }

    /**
     * Runs the personal data eraser to its end with batches of `$batch`.
     *
     * @return list<array<string, mixed>>
     */
    private function erased(string $email, int $batch): array
    {
        $erasers = $this->tools($batch)->addErasers([]);
        $this->assertIsArray($erasers);
        $responses = [];
        for ($page = 1; $page <= 100; ++$page) {
            $response = call_user_func($erasers[PrivacyTools::ERASER]['callback'], $email, $page);
            $this->assertNotInstanceOf(WP_Error::class, $response);
            $this->assertIsArray($response);
            $responses[] = $response;
            if ($response['done']) {
                return $responses;
            }
        }
        $this->fail('The eraser never finished.');
    }

    /**
     * The privacy tools Plugin builds, with the extension's points of this test.
     */
    private function tools(int $batch): PrivacyTools
    {
        $db = $this->db();

        return Plugin::privacyTools(
            $db,
            new TableRegistry($db->prefix),
            $this->clock,
            new Transaction($db, true),
            $this->backend,
            $batch,
            100,
            $this->extensions
        );
    }

    /**
     * A member's rows of every table, for comparison.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsOf(string $profileId): array
    {
        $db = $this->db();
        $rows = [];
        foreach (self::MEMBER_TABLES as $table) {
            $found = $db->get_results($db->prepare(
                'SELECT * FROM %i WHERE profile_id = %s ORDER BY _id',
                $this->gamificationTables->name($table),
                $profileId
            ), ARRAY_A);
            $rows[$table] = is_array($found) ? $found : [];
        }

        return $rows;
    }

    /**
     * Profiles with this id that are not marked deleted.
     */
    private function countRowsOfCore(string $profileId): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE _id = %s AND isDeleted = 0',
            $db->prefix . 'quelora_profiles',
            $profileId
        ));
    }

    /**
     * A ledger row of the member written after the extension's erasure step.
     */
    public function lateLedgerRow(string $profileId): void
    {
        $this->db()->insert($this->gamificationTables->name(GamificationTables::LEDGERS), [
            '_id' => '6a00000000000000000ff001',
            'profile_id' => $profileId,
            'amount' => 1,
            'xpAmount' => 1,
            'type' => 'EARN',
            'source' => 'COMMENT_CREATED',
            'created_at' => '2026-01-02 03:04:05.000',
        ]);
    }
}
