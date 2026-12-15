<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use stdClass;

/**
 * The members' and the administrators' gamification reads of task 7.6 against the reference cloud's answers
 * (tests/contract/fixtures/{public,admin}/gamification/, recorded read-only): the site and the member are set up as
 * recorded through the admin routes and one comment, then each case is compared as the other contract tests are.
 *
 * The documented differences (specs/gamification.md §5.2, §6.1) are applied to the response (public cases) or to the
 * expected body (admin cases) and checked before:
 * - the public level documents carry neither `cid` nor `__v` (the cloud leaked its storage fields);
 * - `streakClaimable` is true after the day's first activity: a daily streak reward can be claimed (G1);
 * - the cloud's ledger has a level up to the lowest level at the member's first earn; the plugin's has none
 *   (§4.6: reaching the lowest level from none is not a promotion);
 * - additive fields: `effects` in the config, `supported` in the rules, `perks` in the admin levels.
 *
 * The plugin seeds only the rules it supports (§3.12): the recorded values of the others are saved through
 * `PUT /admin/gamification/rules` first, which the comparison then also covers.
 */
final class GamificationContractTest extends GamificationTestCase
{
    /** The synthetic name and picture the fixtures give the member (the recorded one was the stack's own). */
    private const NAME = 'Fixture Member';
    private const PICTURE = 'https://example.test/avatars/fixture-member.png';

    public function set_up(): void
    {
        parent::set_up();
        $this->recordedScenario();
    }

    public function test_the_members_state_answers_as_recorded(): void
    {
        $this->assertRecorded('gamification/me', function (ContractResponse $response): void {
            $this->assertPublicLevels($response->body);
        });
    }

    public function test_the_leaderboards_answer_as_recorded(): void
    {
        $this->assertRecorded('gamification/leaderboard-monthly');
        $this->assertRecorded('gamification/leaderboard-lifetime');
    }

    public function test_the_public_stats_answer_as_recorded(): void
    {
        $this->assertRecorded('gamification/user-public');
        $this->assertRecorded('gamification/user-public-unknown');
    }

    public function test_the_admin_reads_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('gamification/config', static function (Fixture $fixture): void {
            $fixture->responseBody->effects = (object) ['gifRequiresItem' => false];
            // The shipped translations of the default currency (task 7.10), kept when it was renamed.
            $currency = DefaultTranslations::currency('Coins', 'en');
            $fixture->responseBody->currency->translations = self::shipped($currency);
        });
        $this->assertAdminRecorded('gamification/rules', static function (Fixture $fixture): void {
            foreach ($fixture->responseBody as $rule) {
                $rule->supported = in_array($rule->actionType, [
                    'COMMENT_CREATED',
                    'REPLY_CREATED',
                    'LIKE_RECEIVED',
                    'LIKE_GIVEN',
                    'POST_SHARED',
                    'USER_MENTIONED',
                    'STREAK_BONUS',
                ], true);
            }
        });
        $this->assertAdminRecorded('gamification/levels', static function (Fixture $fixture): void {
            foreach ($fixture->responseBody as $order => $level) {
                $level->perks = new stdClass();
                // The shipped translations of the default names (task 7.10), kept when the first was renamed.
                $english = DefaultTranslations::LEVELS[$order]['en'];
                $level->translations = self::shipped(DefaultTranslations::level($order, $english, 'en'));
            }
        });
        $this->assertAdminRecorded('gamification/quests');
        $this->assertAdminRecorded('gamification/economy');
        $this->assertAdminRecorded('gamification/ledger', static function (Fixture $fixture): void {
            // The cloud logged reaching the lowest level at the first earn as a level up; the plugin does not (§4.6).
            $levelUp = array_shift($fixture->responseBody->data);
            self::assertSame('LEVEL_UP_REWARD', $levelUp->type);
            $fixture->responseBody->pagination->total = 1;
            // The placeholders of the remaining row, numbered again as the normalizer numbers one row.
            $earn = $fixture->responseBody->data[0];
            $placeholders = [$earn->_id, $earn->profile_id->_id, $earn->reference_id];
            self::assertSame(['<oid:4>', '<oid:2>', '<oid:5>'], $placeholders);
            [$earn->_id, $earn->reference_id] = ['<oid:1>', '<oid:3>'];
        });
        $status = $this->sendAdmin('gamification/status');
        // Checks the differences on the plugin's answer (and undoes them on that copy only).
        $this->assertPublicLevels($status->body->status);
        $this->assertAdminRecorded('gamification/status', static function (Fixture $fixture): void {
            // The expected body with the differences applied: the plugin's answer as it is.
            $fixture->responseBody->status->streakClaimable = true;
            foreach (['level', 'nextLevel'] as $key) {
                unset($fixture->responseBody->status->{$key}->cid, $fixture->responseBody->status->{$key}->__v);
            }
        });
        $this->assertAdminRecorded('gamification/status-unknown');
    }

    /**
     * The recorded site and member: the currency Gambetas, the default levels described as "Level N: <name>" with
     * the first named Novicio, and a member whose only activity is one comment of today.
     */
    private function recordedScenario(): void
    {
        $saved = $this->admin('PUT', '/gamification/config', [], [
            'currency' => ['name' => 'Gambetas', 'singularName' => 'Gambeta', 'symbol' => '⚽'],
        ]);
        $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $levels = $this->body($this->admin('GET', '/gamification/levels'));
        foreach ($levels as $order => $level) {
            $name = 0 === $order ? 'Novicio' : (string) $level['name'];
            $changed = $this->admin('POST', '/gamification/levels', [], [
                '_id' => $level['_id'],
                'name' => $name,
                'description' => sprintf('Level %d: %s', $order, $name),
            ]);
            $this->assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
        }
        // The rules the reference stack seeds and the plugin does not (the types it does not support, §3.12).
        $stored = array_column($this->body($this->admin('GET', '/gamification/rules')), '_id', 'actionType');
        $recorded = Fixture::fromFile(dirname(__DIR__, 3) . '/contract/fixtures/admin/gamification/rules.json');
        foreach ($recorded->responseBody as $rule) {
            if (isset($stored[$rule->actionType])) {
                continue;
            }
            $saved = $this->admin('PUT', '/gamification/rules', [], [
                'actionType' => $rule->actionType,
                'xpReward' => $rule->xpReward,
                'coinReward' => $rule->coinReward,
                'dailyLimit' => $rule->dailyLimit,
                'active' => $rule->active,
                'reputation' => $rule->reputation,
                'qualityCheck' => (array) $rule->qualityCheck,
            ]);
            $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        }
        $this->postComment($this->user1['token'], 'The recorded comment');
        $this->tick();
        // After the member's first request, which copies their WordPress avatar to the profile.
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['name' => self::NAME, 'picture' => self::PICTURE],
            ['_id' => $this->user1['profile']->id]
        );
        $this->newRequest();
    }

    /**
     * Translations as the response body carries them, objects.
     *
     * @param array<string, array<string, string>> $translations
     */
    private static function shipped(array $translations): stdClass
    {
        $decoded = json_decode((string) wp_json_encode($translations));
        self::assertInstanceOf(stdClass::class, $decoded);

        return $decoded;
    }

    /**
     * Applies the public documents' differences to a state the plugin answered, after checking them: no `cid` or
     * `__v` in the levels, and the day's streak reward claimable (G1).
     */
    private function assertPublicLevels(stdClass $state): void
    {
        $this->assertTrue($state->streakClaimable, 'A daily streak reward can be claimed (G1).');
        $state->streakClaimable = false;
        foreach (['level', 'nextLevel'] as $key) {
            $this->assertObjectNotHasProperty('cid', $state->{$key});
            $this->assertObjectNotHasProperty('__v', $state->{$key});
            $state->{$key}->cid = '<cid>';
            $state->{$key}->__v = 0;
        }
    }
}
