<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Performance;

use DateTimeZone;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Tests\Integration\Api\Public\Posts\PostsTestCase;

/**
 * The query budget of the main public routes (docs/performance.md): how many statements a request runs on the
 * plugin's tables, without and with a persistent object cache (decision D70).
 *
 * Each route is measured twice, on a small thread and on one with many more commenters, likers, replies,
 * notifications and posts; both counts must be the same (no query per comment, author, like or post) and within the
 * route's budget. With a persistent cache, a read route is measured on its second request, when the first one filled
 * the cache. WordPress's own queries (options, users) are not counted: the page-view budget covers what the plugin
 * adds to them (PageQueryBudgetTest).
 *
 * A change that needs more queries raises the budget here and in docs/performance.md, with the reason.
 * `QUELORA_QUERY_REPORT=1` prints every count.
 */
final class QueryBudgetTest extends PostsTestCase
{
    /**
     * Budgets per route: [without a persistent object cache, with one].
     *
     * @var array<string, array{int, int}>
     */
    private const BUDGETS = [
        'GET config' => [0, 0],
        // The read limits (decision D140): without a persistent cache, one read and, at most, one upsert of the
        // address's row (about one read in ten below half of the limits, measured here with every read written).
        'GET thread (guest)' => [5, 1],
        'GET thread (member)' => [7, 5],
        'GET replies (member)' => [6, 4],
        'GET nested (member)' => [8, 4],
        'GET stats (guest)' => [1, 1],
        'GET stats (member)' => [4, 4],
        'GET profile (own)' => [14, 5],
        'GET profile (other member)' => [12, 3],
        'GET notifications' => [2, 2],
        'POST comment' => [12, 10],
        'POST reply' => [17, 15],
        'PUT comment like' => [16, 14],
        'PATCH comment edit' => [11, 8],
        'POST comment (refused)' => [4, 1],
    ];

    /**
     * What the gamification extension adds while it is on (specs/gamification.md §11.5), without a persistent cache:
     *
     * - each write that raises a domain event it listens to records it with one `INSERT IGNORE`, and an event that
     *   names a member the write did not load (a reply's parent author, a liked comment's author) reads that profile
     *   once by primary key after the commit;
     * - a response with profile objects (threads, replies, nested, profiles, a written comment) reads their frames,
     *   levels and name colors in one statement (§8.4; none with a persistent cache within a minute);
     * - a new comment, reply or edit reads the writer's length increases once (§9.2).
     *
     * @var array<string, int>
     */
    private const GAMIFICATION = [
        'GET thread (guest)' => 1,
        'GET thread (member)' => 1,
        'GET replies (member)' => 1,
        'GET nested (member)' => 1,
        'GET profile (own)' => 1,
        'GET profile (other member)' => 1,
        'POST comment' => 3,
        'POST reply' => 4,
        'PUT comment like' => 2,
        'PATCH comment edit' => 2,
    ];

    /**
     * Budgets of the gamification routes (specs/gamification.md §11.5), without a persistent cache.
     *
     * A claim: the write rate limit's two (the member's profile id and their recent rows, as on every member write);
     * the member's profile; the levels; in one transaction the member's locked row, what the claim checks (the quest
     * and its locked progress row, or the streak rule), the ledger row, the claim mark and the totals; then the new
     * state (the member's row, the streak rule, the active quests, their progress, the active effects).
     *
     * `GET me`: the member's profile id, the levels, then the state as in a claim's `newState` (five). The
     * leaderboard: the caller's language (task 7.10: the level names are translated), the list (one join) and the
     * levels, then for a caller who is not listed their row and their rank (one count). A member's public stats: the
     * caller's language, the member's profile id, their gamification row and the levels.
     *
     * The shop (task 7.4): the caller's language and the items for sale (the currency is in an autoloaded option);
     * the inventory: the member's profile id (with their language), their rows and those rows' items. A purchase,
     * equip or use: the write rate limit's two and the member's profile id, then in one transaction the member's
     * locked row and the locked inventory row; a purchase reads the item first and then debits, writes the row and
     * the `SPEND` ledger row; an equip reads the item, takes off the other item of the effect, puts this one on, sets
     * the frame (frames only: the 11th) and reads the row and its item back; a use reads the item, takes one and adds
     * the freeze.
     *
     * @var array<string, int>
     */
    private const GAMIFICATION_ROUTES = [
        'POST claim (quest)' => 15,
        'POST claim (streak)' => 13,
        'GET gamification me' => 7,
        'GET leaderboard' => 3,
        'GET leaderboard (userRank)' => 5,
        'GET user public' => 4,
        'GET shop' => 2,
        'GET inventory' => 3,
        'POST buy' => 9,
        'POST equip' => 11,
        'POST use' => 8,
    ];

    /**
     * The same reads with a persistent object cache, on their second request: the list and the public stats come
     * from the cache (60 s, one copy per language); the caller's language, row, rank and level do not, nor does the
     * member id the public stats are keyed by.
     *
     * @var array<string, int>
     */
    private const GAMIFICATION_CACHED = [
        'GET leaderboard' => 1,
        'GET leaderboard (userRank)' => 4,
        'GET user public' => 2,
    ];

    /**
     * Published posts beyond the scenario's two, for the stats request.
     *
     * @var list<PostRecord>
     */
    private array $extraPosts = [];

    private int $grown = 0;

    public function test_without_a_persistent_object_cache(): void
    {
        $this->assertNoPersistentCache();
        $this->assertWithinBudget(0, 'Without a persistent object cache');
    }

    public function test_with_a_persistent_object_cache(): void
    {
        $this->usePersistentCache();
        $this->assertWithinBudget(1, 'With a persistent object cache (in-memory double)');
    }

    public function test_with_the_extension_points_and_no_extension_on(): void
    {
        // As Plugin builds the routes: the shared extension points, empty while no extension is on.
        $this->extensions = new ExtensionPoints(static function (): void {
        });
        $this->newRequest();
        $this->assertNoPersistentCache();
        $this->assertWithinBudget(0, 'With the extension points and no extension on');
    }

    public function test_with_gamification_on(): void
    {
        $this->extensions = new ExtensionPoints(static function (): void {
        });
        $gamification = new GamificationExtension(
            $this->db(),
            new WordPressOptionStore(),
            $this->clock,
            ObjectIdGenerator::fromSystem(),
            static function (): void {
            },
            null,
            new Transaction($this->db(), true),
            static fn (): DateTimeZone => new DateTimeZone('UTC'),
            fn (): ObjectCache => $this->backend
        );
        foreach ($gamification->migrations() as $migration) {
            $migration->up();
        }
        $gamification->install();
        $gamification->register(new ExtensionHooks($this->extensions, GamificationExtension::ID));
        $this->newRequest();
        $this->assertNoPersistentCache();
        $this->assertWithinBudget(0, 'With gamification on', self::GAMIFICATION);
        $this->assertGamificationRoutesWithinBudget($gamification);
    }

    public function test_with_wordpress_object_cache_as_a_drop_in(): void
    {
        $this->useDropInCache();
        $this->assertWithinBudget(1, 'With WordPress\'s object cache as a drop-in');
    }

    /**
     * Measures every route on a small and on a large thread and checks the counts.
     *
     * @param int                $column 0 without a persistent cache, 1 with one.
     * @param string             $label  The cache, for the report.
     * @param array<string, int> $extra  Statements an extension that is on adds to a route's budget.
     */
    private function assertWithinBudget(int $column, string $label, array $extra = []): void
    {
        // The first REST request of the process registers WordPress's own routes; a member's first request copies
        // their WordPress avatar to their profile once.
        $this->dispatch('GET', '/health');
        $this->statements('GET', '/profile/get', ['Authorization' => 'Bearer ' . $this->user1['token']], 200);
        $this->grow(2);
        $small = $this->measureAll(1 === $column);
        $this->grow(12);
        $large = $this->measureAll(1 === $column);

        $report = [];
        $budget = static fn (string $route, array $budgets): int => $budgets[$column] + ($extra[$route] ?? 0);
        foreach (self::BUDGETS as $route => $budgets) {
            $report[] = sprintf(
                '%-28s %3d %3d  budget %d',
                $route,
                $small[$route],
                $large[$route],
                $budget($route, $budgets)
            );
        }
        $report = implode("\n", $report);
        if ('' !== (string) getenv('QUELORA_QUERY_REPORT')) {
            fwrite(STDERR, "\n$label:\n$report\n");
        }
        foreach (self::BUDGETS as $route => $budgets) {
            $this->assertSame($small[$route], $large[$route], "$route grows with the data.\n$report");
            $limit = $budget($route, $budgets);
            $this->assertLessThanOrEqual($limit, $large[$route], "$route is over its budget.\n$report");
        }
    }

    /**
     * Measures the gamification routes twice, the second time with more quests, progress rows, ledger rows and
     * ranked members, and checks the counts are the same and within their budgets; then the shared reads again with
     * a persistent object cache.
     */
    private function assertGamificationRoutesWithinBudget(GamificationExtension $gamification): void
    {
        $services = $gamification->services();
        $services->tick()->handle([], Deadline::in($this->clock, 20_000));
        $tables = new GamificationTables($this->db()->prefix);
        $member = ['Authorization' => 'Bearer ' . $this->user1['token']];
        $other = ['Authorization' => 'Bearer ' . $this->user2['token']];
        $profile = $this->user1['profile']->id;
        $public = '/gamification/user/' . $this->user2['profile']->author . '/public';
        // A second ranked member, below the first, so the leaderboard of one entry answers their rank.
        $this->rank([$this->user2['profile']->id], 1);
        $freeze = $this->shopItem($tables, 'STREAK_FREEZE', 'CONSUMABLE', '{}');
        $color = $this->shopItem($tables, 'NICKNAME_COLOR', 'PERMANENT', '{"value":"#112233"}');
        $colorRow = ObjectIdGenerator::fromSystem()->generate();
        $this->db()->insert($tables->name(GamificationTables::INVENTORIES), [
            '_id' => $colorRow,
            'profile_id' => $profile,
            'item_id' => $color,
            'quantity' => 1,
            'isActive' => 0,
            'metadata' => '{}',
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
        ]);
        $this->db()->update(
            $tables->name(GamificationTables::PROFILES),
            ['walletBalance' => 1000],
            ['profile_id' => $profile]
        );
        $rounds = [];
        foreach ([1, 6] as $quests) {
            // More items for sale and in the member's inventory.
            for ($i = 0; $i < $quests; ++$i) {
                $owned = $this->shopItem($tables, 'NICKNAME_COLOR', 'PERMANENT', '{"value":"#445566"}');
                $this->db()->insert($tables->name(GamificationTables::INVENTORIES), [
                    '_id' => ObjectIdGenerator::fromSystem()->generate(),
                    'profile_id' => $profile,
                    'item_id' => $owned,
                    'quantity' => 1,
                    'isActive' => 0,
                    'metadata' => '{}',
                    'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
                ]);
            }
            if (6 === $quests) {
                // Every member the scenario grew is ranked too.
                $this->rank($this->db()->get_col($this->db()->prepare(
                    'SELECT _id FROM %i',
                    $this->table(TableRegistry::PROFILES)
                )), 2);
            }
            $quest = '';
            for ($i = 0; $i < $quests; ++$i) {
                $quest = ObjectIdGenerator::fromSystem()->generate();
                $this->db()->insert($tables->name(GamificationTables::QUESTS), [
                    '_id' => $quest,
                    'title' => 'Budget quest',
                    'frequency' => 'INFINITE',
                    'criteria_actionType' => 'COMMENT_CREATED',
                    'criteria_targetCount' => 1,
                    'rewards_xp' => 10,
                    'rewards_coins' => 1,
                    'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
                ]);
                $this->db()->insert($tables->name(GamificationTables::QUEST_PROGRESSES), [
                    '_id' => ObjectIdGenerator::fromSystem()->generate(),
                    'profile_id' => $profile,
                    'quest_id' => $quest,
                    'periodId' => 'LIFETIME',
                    'currentCount' => 1,
                    'targetCount' => 1,
                    'updated_at' => SqlDateTime::fromMilliseconds($this->clock->now),
                ]);
            }
            $this->db()->update(
                $tables->name(GamificationTables::PROFILES),
                [
                    'streaks_lastActionDate' => gmdate('Y-m-d', intdiv($this->clock->now, 1000)),
                    'streaks_lastClaimDate' => null,
                ],
                ['profile_id' => $profile]
            );
            $rounds[] = [
                'POST claim (quest)' => $this->statements(
                    'POST',
                    '/gamification/claim',
                    $member,
                    200,
                    ['type' => 'quest', 'id' => $quest]
                ),
                'POST claim (streak)' => $this->statements(
                    'POST',
                    '/gamification/claim',
                    $member,
                    200,
                    ['type' => 'streak']
                ),
                'GET gamification me' => $this->statements('GET', '/gamification/me', $member, 200),
                'GET leaderboard' => $this->statements('GET', '/gamification/leaderboard', $member, 200),
                'GET leaderboard (userRank)' => $this->statements(
                    'GET',
                    '/gamification/leaderboard?limit=1',
                    $other,
                    200
                ),
                'GET user public' => $this->statements('GET', $public, $member, 200),
                'GET shop' => $this->statements('GET', '/gamification/shop', $member, 200),
                'GET inventory' => $this->statements('GET', '/gamification/inventory', $member, 200),
                'POST buy' => $this->statements('POST', '/gamification/buy', $member, 200, ['itemId' => $freeze]),
                'POST equip' => $this->statements(
                    'POST',
                    '/gamification/equip',
                    $member,
                    200,
                    ['inventoryId' => $colorRow]
                ),
                'POST use' => $this->statements('POST', '/gamification/use', $member, 200, [
                    'inventoryId' => (string) $this->db()->get_var($this->db()->prepare(
                        'SELECT _id FROM %i WHERE item_id = %s',
                        $tables->name(GamificationTables::INVENTORIES),
                        $freeze
                    )),
                ]),
            ];
        }
        $this->usePersistentCache();
        $cached = [];
        foreach (array_keys(self::GAMIFICATION_CACHED) as $route) {
            [$path, $headers] = match ($route) {
                'GET leaderboard' => ['/gamification/leaderboard', $member],
                'GET leaderboard (userRank)' => ['/gamification/leaderboard?limit=1', $other],
                default => [$public, $member],
            };
            $this->statements('GET', $path, $headers, 200);
            $cached[$route] = $this->statements('GET', $path, $headers, 200);
        }
        $report = '';
        foreach (self::GAMIFICATION_ROUTES as $route => $budget) {
            $report .= sprintf("%-28s %3d %3d  budget %d\n", $route, $rounds[0][$route], $rounds[1][$route], $budget);
        }
        foreach (self::GAMIFICATION_CACHED as $route => $budget) {
            $report .= sprintf("%-28s %3d      budget %d (persistent cache)\n", $route, $cached[$route], $budget);
        }
        if ('' !== (string) getenv('QUELORA_QUERY_REPORT')) {
            fwrite(STDERR, "\nGamification routes:\n$report");
        }
        foreach (self::GAMIFICATION_ROUTES as $route => $budget) {
            $this->assertSame($rounds[0][$route], $rounds[1][$route], "$route grows with the data.\n$report");
            $this->assertLessThanOrEqual($budget, $rounds[1][$route], "$route is over its budget.\n$report");
        }
        foreach (self::GAMIFICATION_CACHED as $route => $budget) {
            $this->assertLessThanOrEqual($budget, $cached[$route], "$route is over its cached budget.\n$report");
        }
    }

    /**
     * An active shop item priced one coin; answers its `_id`.
     */
    private function shopItem(GamificationTables $tables, string $effect, string $type, string $metadata): string
    {
        $id = ObjectIdGenerator::fromSystem()->generate();
        $this->db()->insert($tables->name(GamificationTables::SHOP_ITEMS), [
            '_id' => $id,
            'name' => 'Budget item',
            'priceCoins' => 1,
            'type' => $type,
            'effectType' => $effect,
            'metadata' => $metadata,
            'category' => 'UTILITY',
            'active' => 1,
            'sort_order' => 0,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
        ]);

        return $id;
    }

    /**
     * Gives members gamification points this month (their row, created when missing).
     *
     * @param list<string> $profileIds
     */
    private function rank(array $profileIds, int $points): void
    {
        $profiles = (new GamificationTables($this->db()->prefix))->name(GamificationTables::PROFILES);
        $now = SqlDateTime::fromMilliseconds($this->clock->now);
        foreach ($profileIds as $profileId) {
            $this->db()->query($this->db()->prepare(
                'INSERT IGNORE INTO %i (_id, profile_id, lifetimePoints, monthlyPoints, monthly_period, updated_at) '
                . 'VALUES (%s, %s, %d, %d, %s, %s)',
                $profiles,
                ObjectIdGenerator::fromSystem()->generate(),
                $profileId,
                $points,
                $points,
                gmdate('Y-m', intdiv($this->clock->now, 1000)),
                $now
            ));
        }
    }

    /**
     * Counts the statements of every route, as fresh requests.
     *
     * @param bool $warm Whether to fill the cache with a first request before measuring a read.
     * @return array<string, int>
     */
    private function measureAll(bool $warm): array
    {
        // The guest read's worst case: a sampled read limiter writes on some reads only, an exact one on every read.
        add_filter(ReadLimiter::SAMPLE_FILTER, static fn (): int => 1);
        $member = ['Authorization' => 'Bearer ' . $this->user1['token']];
        $entity = $this->post->entity;
        $entities = array_map(
            static fn (PostRecord $post): string => $post->entity,
            array_merge([$this->post, $this->post2], $this->extraPosts)
        );
        $stats = '/posts/stats?entities=' . rawurlencode((string) wp_json_encode($entities));
        $reads = [
            'GET config' => ['/config', []],
            'GET thread (guest)' => ['/posts/' . $entity . '/thread?sort=newest', []],
            'GET thread (member)' => ['/posts/' . $entity . '/thread?sort=newest', $member],
            'GET replies (member)' => [
                '/posts/' . $entity . '/replies/' . $this->vars['COMMENT_ID'] . '?sort=oldest',
                $member,
            ],
            'GET nested (member)' => [
                '/posts/' . $entity . '/nested?sort=oldest&commentId=' . $this->vars['COMMENT_ID']
                . '&replyId=' . $this->vars['NESTED_REPLY_ID'],
                $member,
            ],
            'GET stats (guest)' => [$stats, []],
            'GET stats (member)' => [$stats, $member],
            'GET profile (own)' => ['/profile/get', $member],
            'GET profile (other member)' => ['/profile/' . $this->user2['profile']->author . '/get', $member],
            'GET notifications' => ['/profile/following/activities', $member],
        ];
        $counts = [];
        foreach ($reads as $route => [$path, $headers]) {
            if ($warm) {
                $this->statements('GET', $path, $headers, 200);
            }
            $counts[$route] = $this->statements('GET', $path, $headers, 200);
        }
        $counts['POST comment'] = $this->statements('POST', '/comments/' . $entity . '/comment', $member, 201, [
            'text' => 'A comment for the query budget',
        ]);
        $counts['POST reply'] = $this->statements(
            'POST',
            '/comments/' . $entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/reply',
            $member,
            201,
            ['text' => 'A reply for the query budget']
        );
        $target = $this->comment('LIKED_' . $this->grown, $this->user2, 'A comment to like', -60000);
        $counts['PUT comment like'] = $this->statements(
            'PUT',
            '/comments/' . $entity . '/comment/' . $target . '/like',
            $member,
            200
        );
        $own = $this->comment('EDITED_' . $this->grown, $this->user1, 'A comment to edit', -60000);
        $counts['PATCH comment edit'] = $this->statements(
            'PATCH',
            '/comments/' . $entity . '/comment/' . $own . '/edit',
            $member,
            200,
            ['text' => 'An edit for the query budget']
        );
        // Refused by the pipeline (no text): no row, so counted as a rate event without a persistent cache (D88).
        $counts['POST comment (refused)'] = $this->statements(
            'POST',
            '/comments/' . $entity . '/comment',
            $member,
            500,
            ['text' => '']
        );

        return $counts;
    }

    /**
     * Statements a request runs on the plugin's tables, as a new HTTP request after the previous one.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $body
     */
    private function statements(string $method, string $path, array $headers, int $status, ?array $body = null): int
    {
        // Past the 2 s write window of the member's previous request.
        $this->clock->advance(3000);
        $this->newRequest();
        $tables = $this->db()->prefix . 'quelora_';
        $count = 0;
        $spy = static function (string $query) use ($tables, &$count): string {
            if (str_contains($query, $tables)) {
                ++$count;
            }

            return $query;
        };
        add_filter('query', $spy);
        try {
            $response = $this->dispatch($method, $path, $headers, $body);
        } finally {
            remove_filter('query', $spy);
        }
        $this->assertSame($status, $response->get_status(), "$method $path");

        return $count;
    }

    /**
     * Adds members who comment, reply, like the post and the comment, and reply to user 1 (a notification each),
     * and published posts for the stats request.
     */
    private function grow(int $members): void
    {
        $entity = $this->post->entity;
        for ($i = 0; $i < $members; ++$i) {
            $n = $this->grown++;
            $member = $this->user('budget' . $n, 'Budget', 'Member', 1);
            $this->comment('BUDGET_' . $n, $member, 'A comment by a budget member', -20 * 60000 + $n * 1000, [
                'likes' => 1,
            ]);
            $this->like($this->user1['profile'], 'comment', $this->vars['BUDGET_' . $n]);
            $this->extraPosts[] = $this->publishedPost('Budget post ' . $n);
            $headers = ['Authorization' => 'Bearer ' . $member['token']];
            foreach (
                [
                    ['PUT', '/posts/' . $entity . '/like', null, 200],
                    ['PUT', '/comments/' . $entity . '/comment/' . $this->vars['COMMENT_ID'] . '/like', null, 200],
                    [
                        'POST',
                        '/comments/' . $entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
                        ['text' => 'A reply to the first member'],
                        201,
                    ],
                    [
                        'POST',
                        '/comments/' . $entity . '/comment/' . $this->vars['REPLY_ID_2'] . '/reply',
                        ['text' => 'A nested reply'],
                        201,
                    ],
                ] as [$method, $path, $body, $status]
            ) {
                $this->clock->advance(3000);
                $this->newRequest();
                $this->assertSame($status, $this->dispatch($method, $path, $headers, $body)->get_status(), $path);
            }
        }
    }
}
