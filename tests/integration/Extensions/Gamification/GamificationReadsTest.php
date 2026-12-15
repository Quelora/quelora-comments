<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use DateTimeZone;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\GamificationWidget;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Response;

/**
 * The members' reads of task 7.6 (specs/gamification.md §5.2, §5.3, §5.5) through the real routes: the state, the
 * leaderboard with its privacy rule (Q10) and the caller's own rank, a member's public stats, the caching of both
 * shared reads, and what the widget gets in `/config` and the page's configuration (§8.2). None of it exists while
 * the extension is off or the site is in cloud mode.
 */
final class GamificationReadsTest extends GamificationTestCase
{
    public function test_the_state_of_a_member_who_never_earned_is_the_zero_state(): void
    {
        $quest = $this->addQuest();
        $answer = $this->read('/gamification/me', $this->user2['token']);

        $this->assertSame(200, $answer->get_status());
        $this->assertSame('private, no-store', $answer->get_headers()['Cache-Control'] ?? null);
        $body = $this->body($answer);
        $this->assertSame(
            [false, 0, 0, 0, 0, 0, false],
            [
                $body['isGuest'],
                $body['walletBalance'],
                $body['lifetimePoints'],
                $body['monthlyPoints'],
                $body['progress'],
                $body['streak'],
                $body['streakClaimable'],
            ]
        );
        $this->assertSame(['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙'], $body['currency']);
        // What a member at 0 points sees (D126): the next level to reach and today's quests with nothing done.
        $this->assertSame(['Novice', 'Seed'], [$body['level']['name'], $body['nextLevel']['name']]);
        $this->assertSame(
            [[$quest, 0, 2, 'active']],
            array_map(
                static fn (array $item): array => [$item['id'], $item['progress'], $item['target'], $item['status']],
                $body['dailyQuests']
            )
        );
        $this->assertNull($this->profileRow($this->user2['profile']->id), 'A read writes nothing (G22).');
    }

    public function test_the_state_of_a_member_who_earned(): void
    {
        $this->postComment($this->user1['token'], 'Earns');
        $this->tick();

        $body = $this->body($this->read('/gamification/me', $this->user1['token']));

        $this->assertSame([2, 150, 150, 1, true], [
            $body['walletBalance'],
            $body['lifetimePoints'],
            $body['monthlyPoints'],
            $body['streak'],
            $body['streakClaimable'],
        ]);
        $this->assertSame(['Novice', 'Seed'], [$body['level']['name'], $body['nextLevel']['name']]);
        $this->assertArrayNotHasKey('cid', $body['level']);
    }

    public function test_every_read_needs_a_session(): void
    {
        foreach (['/gamification/me', '/gamification/leaderboard', $this->publicPath($this->user1)] as $path) {
            $this->assertSame(401, $this->read($path, null)->get_status(), $path);
        }
    }

    public function test_the_leaderboard_ranks_by_points_and_answers_the_callers_rank(): void
    {
        $this->earn($this->user1, 2);
        $this->earn($this->user2, 1);

        $both = $this->leaderboard($this->user2, ['limit' => '10']);
        $this->assertSame(
            [[1, $this->user1['profile']->author, 300], [2, $this->user2['profile']->author, 150]],
            $this->ranks($both['leaderboard'])
        );
        $this->assertArrayNotHasKey('userRank', $both, 'A listed caller has no userRank.');
        $entry = $both['leaderboard'][0];
        $this->assertSame(['_id', 'author', 'name', 'picture'], array_keys($entry['profile']));
        $this->assertSame(['_id' => $this->levelId('Novice'), 'name' => 'Novice'], $entry['level']);

        $first = $this->leaderboard($this->user2, ['limit' => '1']);
        $this->assertSame([[1, $this->user1['profile']->author, 300]], $this->ranks($first['leaderboard']));
        $this->assertSame([[2, $this->user2['profile']->author, 150]], $this->ranks([$first['userRank']]));

        // The monthly board counts this month's points only; the lifetime one all of them.
        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::PROFILES),
            ['monthly_period' => '2000-01'],
            ['profile_id' => $this->user1['profile']->id]
        );
        $monthly = $this->leaderboard($this->user1, ['period' => 'monthly']);
        $this->assertSame([[1, $this->user2['profile']->author, 150]], $this->ranks($monthly['leaderboard']));
        $this->assertArrayNotHasKey('userRank', $monthly, 'No points this month: not ranked.');
        $lifetime = $this->leaderboard($this->user1, ['period' => 'lifetime']);
        $this->assertSame(
            [[1, $this->user1['profile']->author, 300], [2, $this->user2['profile']->author, 150]],
            $this->ranks($lifetime['leaderboard'])
        );
    }

    public function test_private_banned_and_erased_members_are_left_out(): void
    {
        $this->earn($this->user1, 2);
        $this->earn($this->user2, 1);
        $profiles = $this->table(TableRegistry::PROFILES);
        $onlyme = ['settings_privacy_showActivity' => 'onlyme'];

        $this->db()->update($profiles, $onlyme, ['_id' => $this->user1['profile']->id]);
        $board = $this->leaderboard($this->user1, ['period' => 'lifetime']);
        $this->assertSame([[1, $this->user2['profile']->author, 150]], $this->ranks($board['leaderboard']));
        $this->assertArrayNotHasKey('userRank', $board, 'A private member is not ranked, even for themselves.');

        $everyone = ['settings_privacy_showActivity' => 'everyone'];
        $this->db()->update($profiles, $everyone, ['_id' => $this->user1['profile']->id]);
        $this->db()->update($profiles, ['isBanned' => 1], ['_id' => $this->user2['profile']->id]);
        $this->assertSame(
            [[1, $this->user1['profile']->author, 300]],
            $this->ranks($this->leaderboard($this->user1, ['period' => 'lifetime'])['leaderboard'])
        );

        $this->db()->update($profiles, ['isDeleted' => 1, 'isBanned' => 0], ['_id' => $this->user2['profile']->id]);
        $this->assertSame(
            [[1, $this->user1['profile']->author, 300]],
            $this->ranks($this->leaderboard($this->user1, ['period' => 'lifetime'])['leaderboard'])
        );
    }

    public function test_the_limit_is_clamped(): void
    {
        $this->earn($this->user1, 1);
        $this->earn($this->user2, 1);

        $this->assertCount(1, $this->leaderboard($this->user1, ['limit' => '0'])['leaderboard']);
        $this->assertCount(1, $this->leaderboard($this->user1, ['limit' => '-5'])['leaderboard']);
        $this->assertCount(2, $this->leaderboard($this->user1, ['limit' => '500'])['leaderboard']);
        $this->assertCount(2, $this->leaderboard($this->user1, ['limit' => 'ten'])['leaderboard']);
        // An unknown period is the monthly one.
        $this->assertCount(2, $this->leaderboard($this->user1, ['period' => 'weekly'])['leaderboard']);
    }

    public function test_the_list_is_cached_a_minute_with_a_persistent_cache_and_the_rank_is_not(): void
    {
        $this->usePersistentCache();
        $this->earn($this->user1, 2);
        $this->assertCount(1, $this->leaderboard($this->user1)['leaderboard']);

        $this->earn($this->user2, 1);
        $cached = $this->leaderboard($this->user2);
        $this->assertCount(1, $cached['leaderboard'], 'The list is the cached one.');
        $this->assertSame([[2, $this->user2['profile']->author, 150]], $this->ranks([$cached['userRank']]));

        $this->clock->advance(61_000);
        $this->assertCount(2, $this->leaderboard($this->user2)['leaderboard']);
    }

    public function test_the_public_stats_of_a_member(): void
    {
        $this->earn($this->user1, 1);

        $answer = $this->read($this->publicPath($this->user1), $this->user2['token']);

        $this->assertSame(200, $answer->get_status());
        $this->assertSame([
            'userId' => $this->user1['profile']->author,
            'level' => ['icon' => '⭐', 'name' => 'Novice'],
            'streak' => 1,
            'lifetimePoints' => 150,
            'activeFrame' => null,
        ], $this->body($answer));

        // A member who never earned: the lowest level and nothing else.
        $this->assertSame(
            ['userId' => $this->user2['profile']->author, 'level' => ['icon' => '⭐', 'name' => 'Novice'],
                'streak' => 0, 'lifetimePoints' => 0, 'activeFrame' => null],
            $this->body($this->read($this->publicPath($this->user2), $this->user1['token']))
        );

        $unknown = $this->read('/gamification/user/' . str_repeat('0', 64) . '/public', $this->user1['token']);
        $this->assertSame(
            [404, ['message' => 'User stats not found']],
            [$unknown->get_status(), $unknown->get_data()]
        );
    }

    public function test_the_public_stats_of_a_private_or_banned_member_are_their_own(): void
    {
        $this->earn($this->user1, 1);
        $profiles = $this->table(TableRegistry::PROFILES);
        $path = $this->publicPath($this->user1);
        $notFound = [404, ['message' => 'User stats not found']];

        $onlyme = ['settings_privacy_showActivity' => 'onlyme'];
        $this->db()->update($profiles, $onlyme, ['_id' => $this->user1['profile']->id]);
        $answer = $this->read($path, $this->user2['token']);
        $this->assertSame($notFound, [$answer->get_status(), $answer->get_data()], 'Activity shown to nobody.');
        $this->assertSame(150, $this->body($this->read($path, $this->user1['token']))['lifetimePoints'], 'The owner.');

        $this->db()->update(
            $profiles,
            ['settings_privacy_showActivity' => 'followers', 'isBanned' => 1],
            ['_id' => $this->user1['profile']->id]
        );
        $answer = $this->read($path, $this->user2['token']);
        $this->assertSame($notFound, [$answer->get_status(), $answer->get_data()], 'Banned.');

        $this->db()->update($profiles, ['isBanned' => 0], ['_id' => $this->user1['profile']->id]);
        $this->assertSame(200, $this->read($path, $this->user2['token'])->get_status(), 'Followers only: shown.');
    }

    public function test_the_public_stats_are_cached_a_minute_with_a_persistent_cache(): void
    {
        $this->usePersistentCache();
        $this->earn($this->user1, 1);
        $path = $this->publicPath($this->user1);
        $this->assertSame(150, $this->body($this->read($path, $this->user2['token']))['lifetimePoints']);

        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::PROFILES),
            ['lifetimePoints' => 300],
            ['profile_id' => $this->user1['profile']->id]
        );
        $this->assertSame(150, $this->body($this->read($path, $this->user2['token']))['lifetimePoints']);
        $this->clock->advance(61_000);
        $this->assertSame(300, $this->body($this->read($path, $this->user2['token']))['lifetimePoints']);
    }

    public function test_there_are_no_reads_while_off_or_in_cloud_mode(): void
    {
        $paths = ['/gamification/me', '/gamification/leaderboard', $this->publicPath($this->user1)];
        update_option(OptionNames::MODE, 'cloud');
        foreach ($paths as $path) {
            $this->assertNoRoute($this->read($path, $this->user1['token']), "cloud: $path");
        }

        update_option(OptionNames::MODE, 'local');
        $this->extensions = null;
        foreach ($paths as $path) {
            $this->assertNoRoute($this->read($path, $this->user1['token']), "off: $path");
        }
    }

    public function test_the_widget_gets_the_chunk_only_when_the_build_has_it(): void
    {
        $dir = untrailingslashit(get_temp_dir()) . '/quelora-gamification-' . wp_generate_password(8, false);
        $chunk = $dir . '/widget/extensions/gamification.js';
        $url = 'https://example.test/wp-content/plugins/quelora-comments/widget/extensions/gamification.js?ver=1.2.3';
        $points = $this->withWidget(new GamificationWidget(
            $chunk,
            static fn (): string => $url,
            static fn (): string => 'https://example.test/wp-content/uploads/quelora-comments',
            static fn (): string => $dir . '/uploads'
        ));
        $before = $this->body($this->dispatch('GET', '/config'));
        $this->assertSame([], $before['plugins']['ui'], 'No chunk in the build: nothing listed, nothing requested.');

        wp_mkdir_p(dirname($chunk));
        file_put_contents($chunk, 'export default {};');
        try {
            $this->newRequest();
            $after = $this->body($this->dispatch('GET', '/config'));
        } finally {
            unlink($chunk);
        }
        $this->assertSame(
            [['name' => 'Gamification', 'path' => $url]],
            $after['plugins']['ui']
        );
        $this->assertSame($before['plugins']['worker'], $after['plugins']['worker']);
        $this->assertNotSame($before['configVersion'], $after['configVersion'], 'A new body, a new configVersion.');

        $this->assertSame(
            ['assetBaseUrl' => 'https://example.test/wp-content/uploads/quelora-comments'],
            $points->filterPageConfig([], false)
        );
        $this->assertSame([], $points->filterPageConfig([], true), 'Cloud mode: the cloud\'s configuration.');
        update_option(OptionNames::MODE, 'cloud');
        $this->assertSame(['plugins' => ['ui' => []]], $points->filterConfig(['plugins' => ['ui' => []]]));
    }

    /**
     * Builds the extension again with a widget, as Plugin does, and serves the next requests with it alone.
     */
    private function withWidget(GamificationWidget $widget): ExtensionPoints
    {
        $points = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        $extension = new GamificationExtension(
            $this->db(),
            new WordPressOptionStore(),
            $this->clock,
            ObjectIdGenerator::fromSystem(),
            static function (): void {
            },
            null,
            new Transaction($this->db(), true),
            static fn (): DateTimeZone => new DateTimeZone('UTC'),
            null,
            $widget
        );
        $extension->register(new ExtensionHooks($points, GamificationExtension::ID));
        $this->extensions = $points;
        $this->newRequest();

        return $points;
    }

    /**
     * Gives a member the given number of comments' worth of points (150 XP and 2 coins each).
     *
     * @param array{token: string} $user
     */
    private function earn(array $user, int $comments): void
    {
        for ($i = 0; $i < $comments; ++$i) {
            $this->postComment($user['token'], 'Earning ' . $i);
        }
        $this->tick();
    }

    /**
     * The leaderboard a member reads.
     *
     * @param array{token: string}  $user
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function leaderboard(array $user, array $query = []): array
    {
        $answer = $this->read('/gamification/leaderboard', $user['token'], $query);
        $this->assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));

        return $this->body($answer);
    }

    /**
     * Entries as [rank, author, points].
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array{int, string, int}>
     */
    private function ranks(array $entries): array
    {
        return array_map(
            static fn (array $entry): array => [$entry['rank'], $entry['profile']['author'], $entry['points']],
            $entries
        );
    }

    /**
     * The public stats route of a member.
     *
     * @param array{profile: ProfileRecord} $user
     */
    private function publicPath(array $user): string
    {
        return '/gamification/user/' . $user['profile']->author . '/public';
    }

    private function assertNoRoute(WP_REST_Response $answer, string $label): void
    {
        $this->assertSame(
            [404, 'rest_no_route'],
            [$answer->get_status(), $answer->get_data()['code'] ?? null],
            $label
        );
    }
}
