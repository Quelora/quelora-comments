<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Engine\RelevelJob;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_REST_Response;

/**
 * The admin routes of task 7.6 (specs/gamification.md §6) through the real admin API: the settings and the switch,
 * the rules, the levels (a change queues the relevel job), the quests (a new target applies at once; a deletion
 * keeps what was claimed), the economy, and a member's ledger, adjustment, level and state. Every route is an
 * administrator's (`manage_options`); in cloud mode only the settings can be read.
 */
final class GamificationAdminTest extends GamificationTestCase
{
    public function test_the_settings_are_read_and_saved(): void
    {
        $read = $this->admin('GET', '/gamification/config');
        $this->assertSame(200, $read->get_status());
        $config = $this->body($read);
        $this->assertSame(
            ['_id', 'cid', 'enabled', 'currency', 'resetStrategy', 'updated_at', 'effects', '__v'],
            array_keys($config)
        );
        $this->assertSame(['local', true, 'NEVER'], [$config['cid'], $config['enabled'], $config['resetStrategy']]);
        $translations = $config['currency']['translations'];
        unset($config['currency']['translations']);
        $this->assertSame(['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙'], $config['currency']);
        // The shipped translations of the default name (§3.12), every language but the base text's own.
        $this->assertSame(['name' => 'Monedas', 'singularName' => 'Moneda'], $translations['es']);
        $this->assertArrayNotHasKey('en', $translations);
        $this->assertCount(11, $translations);

        $saved = $this->admin('PUT', '/gamification/config', [], [
            'currency' => ['name' => '  Gems ', 'symbol' => '💎'],
            'resetStrategy' => 'MONTHLY',
            'effects' => ['gifRequiresItem' => true],
            'cid' => 'ignored',
            'unknown' => 'ignored',
        ]);

        $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $body = $this->body($saved);
        $this->assertTrue($body['success']);
        // A write without `translations` keeps them.
        $this->assertSame($translations, $body['config']['currency']['translations']);
        $this->assertSame(['name' => 'Gems', 'singularName' => 'Coin', 'symbol' => '💎'], array_diff_key(
            $body['config']['currency'],
            ['translations' => true]
        ));
        $this->assertSame(['MONTHLY', ['gifRequiresItem' => true]], [
            $body['config']['resetStrategy'],
            $body['config']['effects'],
        ]);
        $this->assertSame($config['_id'], $body['config']['_id']);
        $this->assertSame($body['config'], $this->body($this->admin('GET', '/gamification/config')));
        $state = $this->body($this->read('/gamification/me', $this->user1['token']));
        $this->assertSame('Gems', $state['currency']['name']);
    }

    public function test_invalid_settings_change_nothing(): void
    {
        $before = get_option(GamificationConfig::OPTION);
        $cases = [
            'Invalid currency' => ['currency' => ['name' => '']],
            'Invalid currency ' => ['currency' => ['symbol' => str_repeat('x', 9)]],
            'Invalid currency  ' => ['currency' => 'Gems'],
            'Invalid resetStrategy' => ['resetStrategy' => 'WEEKLY'],
            'Invalid effects' => ['effects' => ['gifRequiresItem' => 'perhaps']],
            'Invalid enabled' => ['enabled' => 'perhaps', 'resetStrategy' => 'MONTHLY'],
        ];
        foreach ($cases as $message => $body) {
            $this->assertInvalid(trim($message), $this->admin('PUT', '/gamification/config', [], $body));
        }
        $this->assertSame($before, get_option(GamificationConfig::OPTION));
        $this->assertTrue($this->registry?->isEnabled(GamificationExtension::ID));
    }

    public function test_the_switch_turns_the_extension_off_and_on_through_the_registry(): void
    {
        $off = $this->admin('PUT', '/gamification/config', [], ['enabled' => false]);
        $this->assertSame(200, $off->get_status());
        $this->assertFalse($this->body($off)['config']['enabled']);
        $this->assertFalse($this->registry?->isEnabled(GamificationExtension::ID));
        $this->assertFalse($this->body($this->admin('GET', '/gamification/config'))['enabled']);

        // A site that never turned it on: the cloud's answer for a missing document (§6.2), then the first enable.
        delete_option(GamificationConfig::OPTION);
        $never = $this->body($this->admin('GET', '/gamification/config'));
        $this->assertSame([
            'cid' => 'local',
            'enabled' => false,
            'currency' => ['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙', 'translations' => []],
            'resetStrategy' => 'NEVER',
        ], $never);

        $on = $this->admin('PUT', '/gamification/config', [], ['enabled' => true, 'resetStrategy' => 'YEARLY']);

        $this->assertSame(200, $on->get_status(), (string) wp_json_encode($on->get_data()));
        $this->assertTrue($this->registry?->isEnabled(GamificationExtension::ID));
        $config = $this->body($on)['config'];
        $this->assertSame([true, 'YEARLY'], [$config['enabled'], $config['resetStrategy']]);
        $this->assertArrayHasKey('_id', $config);
        $this->assertSame(['enabled' => true], get_option(OptionNames::EXTENSIONS)[GamificationExtension::ID] ?? null);
    }

    public function test_cloud_mode_reads_the_settings_and_refuses_everything_else(): void
    {
        update_option(OptionNames::MODE, 'cloud');

        $this->assertSame(200, $this->admin('GET', '/gamification/config')->get_status());
        $this->assertInvalid(
            'Gamification is managed by the cloud while the site is in cloud mode',
            $this->admin('PUT', '/gamification/config', [], ['enabled' => false])
        );
        $this->assertTrue($this->registry?->isEnabled(GamificationExtension::ID));
        $routes = [['GET', '/gamification/rules'], ['GET', '/gamification/levels'], ['POST', '/gamification/quests']];
        foreach ($routes as [$method, $path]) {
            $answer = $this->admin($method, $path, [], 'GET' === $method ? null : []);
            $this->assertSame(501, $answer->get_status(), "$method $path");
        }
    }

    public function test_only_administrators_reach_the_routes(): void
    {
        foreach (['/gamification/config', '/gamification/rules', '/gamification/economy'] as $path) {
            $this->assertSame(403, $this->admin('GET', $path, [], null, 'moderator')->get_status(), $path);
            $this->assertSame(401, $this->admin('GET', $path, [], null, 'guest')->get_status(), $path);
        }
        $this->assertSame(
            403,
            $this->admin('PUT', '/gamification/config', [], ['enabled' => false], null, self::NO_NONCE)->get_status()
        );
        $this->assertTrue($this->registry?->isEnabled(GamificationExtension::ID));
    }

    public function test_the_rules_list_every_action_type_and_save_whitelisted_fields(): void
    {
        $rulesTable = $this->gamificationTables->name(GamificationTables::RULES);
        $this->db()->delete($rulesTable, ['actionType' => 'VIDEO_WATCHED']);

        $rules = $this->body($this->admin('GET', '/gamification/rules'));

        $this->assertSame(ActionType::RULE_TYPES, array_column($rules, 'actionType'));
        $this->assertSame(
            ['actionType' => 'VIDEO_WATCHED', 'xpReward' => 0, 'coinReward' => 0, 'dailyLimit' => 0, 'active' => false,
                'cid' => 'local', 'supported' => false],
            $rules[16]
        );
        $this->assertTrue($rules[0]['supported']);

        $saved = $this->admin('PUT', '/gamification/rules', [], [
            'actionType' => 'COMMENT_CREATED',
            'xpReward' => 10,
            'coinReward' => 1,
            'dailyLimit' => 3,
            'active' => false,
            'qualityCheck' => ['enabled' => true, 'contentType' => 'COMMENT', 'minScore' => 0.5],
            '_id' => 'ignored',
            'cid' => 'ignored',
        ]);
        $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $rule = $this->body($saved)['rule'];
        $this->assertSame(
            [10, 1, 3, false],
            [$rule['xpReward'], $rule['coinReward'], $rule['dailyLimit'], $rule['active']]
        );
        $this->assertSame(['enabled' => true, 'contentType' => 'COMMENT', 'minScore' => 0.5], $rule['qualityCheck']);

        // An inactive rule earns nothing.
        $this->postComment($this->user1['token'], 'Earns nothing');
        $this->tick();
        $this->assertSame([0, 0], $this->totals($this->user1['profile']->id));

        // A missing rule is created.
        $created = $this->admin('PUT', '/gamification/rules', [], ['actionType' => 'VIDEO_WATCHED', 'xpReward' => 5]);
        $this->assertSame(200, $created->get_status());
        $rule = $this->body($created)['rule'];
        $this->assertSame([5, 0], [$rule['xpReward'], $rule['coinReward']]);

        $this->assertInvalid(
            'Invalid action type',
            $this->admin('PUT', '/gamification/rules', [], ['actionType' => 'NOPE'])
        );
        $this->assertInvalid(
            'Invalid xpReward',
            $this->admin('PUT', '/gamification/rules', [], ['actionType' => 'COMMENT_CREATED', 'xpReward' => -1])
        );
    }

    public function test_level_changes_queue_the_relevel_and_keep_thresholds_unique(): void
    {
        $levels = $this->body($this->admin('GET', '/gamification/levels'));
        $this->assertCount(7, $levels);
        $this->assertSame(
            ['_id', 'cid', 'name', 'minPoints', 'order', 'perks', 'created_at', 'translations', '__v'],
            array_keys($levels[0])
        );

        $created = $this->admin('POST', '/gamification/levels', [], [
            'name' => 'Rookie',
            'description' => 'First steps',
            'minPoints' => 100,
            'perks' => ['badge' => 'rookie'],
        ]);

        $this->assertSame(200, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $level = $this->body($created)['level'];
        $this->assertSame(['Rookie', 'First steps', 100, 7, ['badge' => 'rookie']], [
            $level['name'],
            $level['description'],
            $level['minPoints'],
            $level['order'],
            $level['perks'],
        ]);
        $this->assertSame(1, $this->relevelJobs());

        $this->assertInvalid(
            'Another level has the same minPoints',
            $this->admin('POST', '/gamification/levels', [], ['name' => 'Twin', 'minPoints' => 100])
        );
        $this->assertInvalid(
            'Invalid frame image',
            $this->admin('POST', '/gamification/levels', [], [
                '_id' => $level['_id'],
                'avatarFrameUrl' => '/gamification/' . str_repeat('a', 32) . '.png',
            ])
        );
        $this->assertInvalid(
            'Invalid level name',
            $this->admin('POST', '/gamification/levels', [], ['minPoints' => 5])
        );
        $missing = $this->admin('POST', '/gamification/levels', [], ['_id' => str_repeat('0', 24), 'name' => 'X']);
        $this->assertSame([404, 'Level not found'], [$missing->get_status(), $this->body($missing)['message']]);

        $this->assertSame(1, $this->relevelJobs(), 'A refused change queues nothing.');

        $renamed = $this->admin('POST', '/gamification/levels', [], ['_id' => $level['_id'], 'name' => 'Beginner']);
        $this->assertSame('Beginner', $this->body($renamed)['level']['name']);
        $this->assertSame(100, $this->body($renamed)['level']['minPoints']);
        $this->assertSame(1, $this->relevelJobs(), 'A change while a run waits queues no other: it reads them all.');

        $this->finishRelevelJobs();
        $deleted = $this->admin('DELETE', '/gamification/levels/' . $level['_id']);
        $this->assertSame(['success' => true], $this->body($deleted));
        $this->assertCount(7, $this->body($this->admin('GET', '/gamification/levels')));
        $this->assertSame(1, $this->relevelJobs());

        $this->finishRelevelJobs();
        $this->assertSame(['success' => true], $this->body($this->admin('DELETE', '/gamification/levels/unknown')));
        $this->assertSame(0, $this->relevelJobs(), 'Deleting nothing queues nothing.');
    }

    public function test_quests_are_created_changed_and_deleted(): void
    {
        $created = $this->admin('POST', '/gamification/quests', [], [
            'title' => 'Comment three times',
            'icon' => 'chat',
            'frequency' => 'DAILY',
            'criteria' => ['actionType' => 'COMMENT_CREATED', 'targetCount' => 3],
            'rewards' => ['xp' => 30, 'coins' => 10, 'badgeId' => 'ignored'],
        ]);

        $this->assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $quest = $this->body($created)['quest'];
        $this->assertSame(['actionType' => 'COMMENT_CREATED', 'targetCount' => 3], $quest['criteria']);
        $this->assertSame([30, 10], [$quest['rewards']['xp'], $quest['rewards']['coins']]);
        $this->assertArrayNotHasKey('badgeId', $quest['rewards']);
        $this->assertSame([$quest], $this->body($this->admin('GET', '/gamification/quests')));

        // Two comments: not done at 3; done at once when the target becomes 2 (G12).
        $this->postComment($this->user1['token'], 'One');
        $this->postComment($this->user1['token'], 'Two');
        $this->tick();
        $claim = ['type' => 'quest', 'id' => $quest['_id']];
        $this->assertSame(400, $this->claim($this->user1['token'], $claim)->get_status());
        $changed = $this->admin('PUT', '/gamification/quests/' . $quest['_id'], [], [
            'criteria' => ['actionType' => 'COMMENT_CREATED', 'targetCount' => 2],
        ]);
        $this->assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
        $this->assertSame(2, $this->body($changed)['quest']['criteria']['targetCount']);
        $this->assertSame(30, $this->body($changed)['quest']['rewards']['xp'], 'Fields left out keep their values.');
        $this->assertSame(200, $this->claim($this->user1['token'], $claim)->get_status());

        // Another member's unclaimed progress goes with the quest; the claimed row stays.
        $this->postComment($this->user2['token'], 'Progress');
        $this->tick();
        $deleted = $this->admin('DELETE', '/gamification/quests/' . $quest['_id']);
        $this->assertSame(['success' => true, 'message' => 'Quest deleted'], $this->body($deleted));
        $this->assertSame([], $this->progressOf($this->user2['profile']->id, $quest['_id']));
        $this->assertCount(1, $this->progressOf($this->user1['profile']->id, $quest['_id']));
        $this->assertSame([], $this->body($this->admin('GET', '/gamification/quests')));

        $this->assertInvalid('Invalid title', $this->admin('POST', '/gamification/quests', [], ['title' => '']));
        $this->assertInvalid('Invalid criteria.actionType', $this->admin('POST', '/gamification/quests', [], [
            'title' => 'Streaks',
            'criteria' => ['actionType' => 'STREAK_BONUS'],
        ]));
        $missing = $this->admin('PUT', '/gamification/quests/' . str_repeat('0', 24), [], ['title' => 'X']);
        $this->assertSame([404, 'Quest not found'], [$missing->get_status(), $this->body($missing)['message']]);
    }

    public function test_the_economy_sums_the_coins_by_site_day(): void
    {
        $this->postComment($this->user1['token'], 'Mints two');
        $this->postComment($this->user2['token'], 'Mints two more');
        $this->tick();
        $this->adjust($this->user1['profile']->id, -1);

        $stats = $this->body($this->admin('GET', '/gamification/economy'))['stats'];

        $this->assertSame([3, 300], [$stats['totalCirculation'], $stats['totalLifetimeMinted']]);
        $this->assertSame(
            ['minted_period' => 4, 'burned_period' => 1, 'transactions_period' => 3],
            $stats['flowStats']
        );
        $this->assertCount(31, $stats['dailyStats']);
        $today = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->assertSame(['date' => $today, 'minted' => 4, 'burned' => 1], $stats['dailyStats'][30]);

        $range = $this->admin('GET', '/gamification/economy', ['from' => $today, 'to' => $today]);
        $range = $this->body($range)['stats'];
        $this->assertCount(1, $range['dailyStats']);
        $this->assertInvalid('Date range too long', $this->admin('GET', '/gamification/economy', [
            'from' => '2020-01-01',
            'to' => $today,
        ]));
        $this->assertInvalid('Invalid date range', $this->admin('GET', '/gamification/economy', ['from' => 'soon']));
    }

    public function test_a_members_ledger_adjustment_level_and_state(): void
    {
        $profile = $this->user1['profile']->id;
        $author = $this->user1['profile']->author;

        // An adjustment of a member who never earned creates their row.
        $this->adjust($profile, 25, 'Welcome gift');
        $this->assertSame([25, 0], $this->totals($profile));
        $this->assertSame([['ADJUSTMENT', 'ADMIN', 25, 0]], $this->ledger($profile));

        $seed = $this->levelId('Seed');
        $assigned = $this->admin('POST', '/gamification/level/assign', [], [
            'profileId' => $profile,
            'levelId' => $seed,
            'reason' => 'Contest winner',
        ]);
        $this->assertSame(['success' => true], $this->body($assigned));
        $row = $this->profileRow($profile) ?? [];
        $this->assertSame([100_000, $seed], [(int) $row['lifetimePoints'], $row['currentLevel']]);

        $ledger = $this->body($this->admin('GET', '/gamification/ledger/' . $author, ['limit' => '2']));
        $this->assertSame(['total' => 3, 'page' => 1, 'limit' => 2, 'pages' => 2], $ledger['pagination']);
        $this->assertSame(
            ['Level Up: Seed', 'Level Changed manually: Contest winner'],
            array_column($ledger['data'], 'description')
        );
        $member = $ledger['data'][0]['profile_id'];
        $this->assertSame(['_id', 'name', 'picture'], array_keys($member));
        $this->assertSame([$profile, $this->user1['profile']->name], [$member['_id'], $member['name']]);
        $byId = $this->body($this->admin('GET', '/gamification/ledger/' . $profile, ['page' => '2', 'limit' => '2']));
        $this->assertSame(['Welcome gift'], array_column($byId['data'], 'description'));

        // Assigning the level a member is in changes nothing.
        $this->admin('POST', '/gamification/level/assign', [], ['profileId' => $profile, 'levelId' => $seed]);
        $this->assertCount(3, $this->ledger($profile));

        $status = $this->body($this->admin('GET', '/gamification/status/' . $author));
        $this->assertTrue($status['success']);
        $this->assertSame([25, 100_000, 'Seed'], [
            $status['status']['walletBalance'],
            $status['status']['lifetimePoints'],
            $status['status']['level']['name'],
        ]);

        $unknown = str_repeat('0', 24);
        $status = $this->admin('GET', '/gamification/status/' . $unknown);
        $this->assertSame([404, ['message' => 'User not found']], [$status->get_status(), $this->body($status)]);
        $this->assertSame(404, $this->admin('GET', '/gamification/ledger/' . $unknown)->get_status());
        $adjustment = ['profileId' => $unknown, 'amount' => 5];
        $this->assertSame(404, $this->admin('POST', '/gamification/adjustment', [], $adjustment)->get_status());
        $this->assertInvalid(
            'Invalid amount',
            $this->admin('POST', '/gamification/adjustment', [], ['profileId' => $profile, 'amount' => 0])
        );
        $assign = ['profileId' => $profile, 'levelId' => $unknown];
        $assignUnknown = $this->admin('POST', '/gamification/level/assign', [], $assign);
        $this->assertSame(
            [404, 'Level not found'],
            [$assignUnknown->get_status(), $this->body($assignUnknown)['message']]
        );
    }

    /**
     * An administrator's coin adjustment.
     */
    private function adjust(string $profileId, int $amount, ?string $description = null): void
    {
        $body = ['profileId' => $profileId, 'amount' => $amount];
        if (null !== $description) {
            $body['description'] = $description;
        }
        $answer = $this->admin('POST', '/gamification/adjustment', [], $body);
        $this->assertSame(['success' => true], $this->body($answer), (string) wp_json_encode($answer->get_data()));
    }

    /**
     * Pending `gamification-relevel` jobs.
     */
    private function relevelJobs(): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status = %s',
            $db->prefix . TableRegistry::JOBS,
            RelevelJob::TYPE,
            JobStatus::PENDING
        ));
    }

    /**
     * Marks the waiting `gamification-relevel` jobs done, as the runner would after running them.
     */
    private function finishRelevelJobs(): void
    {
        $db = $this->db();
        $db->query($db->prepare(
            'UPDATE %i SET status = %s WHERE type = %s AND status = %s',
            $db->prefix . TableRegistry::JOBS,
            JobStatus::SUCCESS,
            RelevelJob::TYPE,
            JobStatus::PENDING
        ));
    }

    private function assertInvalid(string $message, WP_REST_Response $answer): void
    {
        $this->assertSame(
            [400, ['success' => false, 'message' => $message, 'error' => $message]],
            [$answer->get_status(), $this->body($answer)],
            (string) wp_json_encode($answer->get_data())
        );
    }
}
