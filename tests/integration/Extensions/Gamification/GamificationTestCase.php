<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use DateTimeZone;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\Lock;
use Quelora\Comments\Infrastructure\Database\OptionLock;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use WP_REST_Response;

/**
 * The gamification extension turned on (its migration and defaults run, its points registered) on the contract
 * scenario of the public and moderation routes, as Plugin builds them: members write through the real routes, the
 * listener records after each commit, and tick() runs the `gamification-tick` job on the test clock.
 *
 * The site timezone is UTC unless a subclass sets $zone (it is read when the services are built, in set_up()).
 */
abstract class GamificationTestCase extends ModerationTestCase
{
    protected GamificationExtension $gamification;

    protected GamificationTables $gamificationTables;

    protected JobRegistry $jobTypes;

    protected string $zone = 'UTC';

    /** The registry that knows the extension, as Plugin builds it: its switch serves the settings routes. */
    protected ?ExtensionRegistry $registry = null;

    public function set_up(): void
    {
        $this->extensions = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        parent::set_up();
        $db = $this->db();
        $this->jobTypes = new JobRegistry();
        $this->gamification = new GamificationExtension(
            $db,
            new WordPressOptionStore(),
            $this->clock,
            ObjectIdGenerator::fromSystem(),
            function (string $line): void {
                $this->reports[] = $line;
            },
            new JobQueue(
                new JobRepository($db, new TableRegistry($db->prefix)),
                $this->jobTypes,
                ObjectIdGenerator::fromSystem(),
                $this->clock
            ),
            // The test suite runs each test in a transaction it rolls back: never commit it.
            new Transaction($db, true),
            fn (): DateTimeZone => new DateTimeZone($this->zone),
            fn (): ObjectCache => $this->backend,
            null,
            $this->assets()
        );
        $points = $this->extensions ?? $this->fail('No extension points.');
        $seconds = fn (): int => intdiv($this->clock->now, 1000);
        $this->registry = new ExtensionRegistry(
            new WordPressOptionStore(),
            $points,
            static fn (string $name): Lock => new OptionLock($db, $name, ExtensionRegistry::LOCK_TTL, $seconds),
            function (string $line): void {
                $this->reports[] = $line;
            },
            $seconds,
            [$this->gamification]
        );
        // As an administrator's first enable: the migration, the defaults, the switch.
        $this->registry->enable(GamificationExtension::ID);
        $hooks = new ExtensionHooks($points, GamificationExtension::ID);
        $this->gamification->register($hooks);
        foreach ($points->jobs() as $job) {
            $this->jobTypes->register($job->type, $job->handler, $job->maxAttempts);
        }
        $this->gamificationTables = new GamificationTables($db->prefix);
    }

    public function tear_down(): void
    {
        $this->assets()->removeAll();
        parent::tear_down();
    }

    /**
     * A member whose widget shows English, as the recorded cloud scenario's: the base texts, not their Spanish
     * translations (the column's default is Spanish).
     *
     * @return array{userId: int, token: string, profile: \Quelora\Comments\Domain\Profiles\ProfileRecord}
     */
    protected function user(string $name, string $given, string $family, int $comments): array
    {
        $user = parent::user($name, $given, $family, $comments);
        $this->setLanguage($user['profile']->id, 'en');

        return $user;
    }

    /**
     * Sets the interface language a member's widget shows (`settings.interface.defaultLanguage`).
     */
    protected function setLanguage(string $profileId, string $language): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_interface_defaultLanguage' => $language],
            ['_id' => $profileId]
        );
    }

    /**
     * The image folder of the tests: the site's uploads, files copied rather than moved (they are not uploads).
     */
    protected function assets(): AssetFolder
    {
        return new AssetFolder(
            static fn (): string => untrailingslashit((string) wp_upload_dir(null, false)['basedir'])
                . '/quelora-comments',
            false
        );
    }

    protected function settingsControllers(): array
    {
        // The first request of set_up() comes before the registry.
        return $this->registry?->settingsControllers() ?? [];
    }

    /**
     * A member's read of a gamification route through the public API, as a new request.
     *
     * @param array<string, string> $query
     */
    protected function read(string $path, ?string $token, array $query = []): WP_REST_Response
    {
        $this->newRequest();
        $headers = null === $token ? [] : ['Authorization' => 'Bearer ' . $token];

        $path .= [] === $query ? '' : '?' . http_build_query($query);

        return $this->dispatch('GET', $path, $headers);
    }

    /**
     * Runs the tick job once, as the queue would.
     */
    protected function tick(): void
    {
        $this->gamification->services()->tick()->handle([], Deadline::in($this->clock, 20_000));
    }

    /**
     * A member's write through the public API, as a new request past the write window.
     *
     * @param array<string, mixed>|null $body
     */
    protected function write(string $method, string $path, string $token, ?array $body = null): WP_REST_Response
    {
        $this->clock->advance(3000);
        $this->newRequest();

        return $this->dispatch($method, $path, ['Authorization' => 'Bearer ' . $token], $body);
    }

    /**
     * Creates a comment (or a reply to `$parent`) as a member; returns its `_id`.
     */
    protected function postComment(string $token, string $text, ?string $parent = null): string
    {
        $path = '/comments/' . $this->post->entity . '/comment' . (null === $parent ? '' : '/' . $parent . '/reply');
        $response = $this->write('POST', $path, $token, ['text' => $text]);
        $this->assertSame(201, $response->get_status(), (string) wp_json_encode($response->get_data()));

        return (string) $this->body($response)['comment']['_id'];
    }

    /**
     * Toggles a member's like of a comment.
     */
    protected function toggleLike(string $token, string $commentId): void
    {
        $path = '/comments/' . $this->post->entity . '/comment/' . $commentId . '/like';
        $response = $this->write('PUT', $path, $token);
        $this->assertSame(200, $response->get_status());
    }

    /**
     * A moderator's hide or unhide of a comment.
     */
    protected function moderate(string $commentId, string $action): void
    {
        // Events of one subject are applied in occurred_at order; two at the same millisecond have no order.
        $this->clock->advance(3000);
        $response = $this->admin('PATCH', '/client/comments/' . $commentId . '/' . $action, ['cid' => self::CID]);
        $this->assertSame(200, $response->get_status());
    }

    /**
     * A member's gamification row, or null.
     *
     * @return array<string, mixed>|null
     */
    protected function profileRow(string $profileId): ?array
    {
        $db = $this->db();
        $row = $db->get_row($db->prepare(
            'SELECT * FROM %i WHERE profile_id = %s',
            $this->gamificationTables->name(GamificationTables::PROFILES),
            $profileId
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /**
     * A member's coins and XP: [walletBalance, lifetimePoints].
     *
     * @return array{int, int}
     */
    protected function totals(string $profileId): array
    {
        $row = $this->profileRow($profileId);

        return null === $row ? [0, 0] : [(int) $row['walletBalance'], (int) $row['lifetimePoints']];
    }

    /**
     * A member's ledger as [type, source, coins, xp] in insertion order.
     *
     * @return list<array{string, string, int, int}>
     */
    protected function ledger(string $profileId): array
    {
        $db = $this->db();
        $rows = $db->get_results($db->prepare(
            'SELECT type, source, amount, xpAmount FROM %i WHERE profile_id = %s ORDER BY _id',
            $this->gamificationTables->name(GamificationTables::LEDGERS),
            $profileId
        ), ARRAY_A);

        return array_map(
            static fn (array $row): array => [
                (string) $row['type'],
                (string) $row['source'],
                (int) $row['amount'],
                (int) $row['xpAmount'],
            ],
            is_array($rows) ? $rows : []
        );
    }

    /**
     * Changes a stored rule.
     *
     * @param array<string, int> $values Columns of the rule.
     */
    protected function setRule(string $actionType, array $values): void
    {
        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::RULES),
            $values,
            ['actionType' => $actionType]
        );
    }

    /**
     * Rows of a table of the extension.
     */
    protected function rowsIn(string $base): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare('SELECT COUNT(*) FROM %i', $this->gamificationTables->name($base)));
    }

    /**
     * Adds a quest; returns its `_id`.
     *
     * @param array<string, mixed> $values Columns over the defaults: a daily quest of 2 comments paying 10 coins
     *                                     and 30 XP.
     */
    protected function addQuest(array $values = []): string
    {
        $id = ObjectIdGenerator::fromSystem()->generate();
        $this->db()->insert(
            $this->gamificationTables->name(GamificationTables::QUESTS),
            $values + [
                '_id' => $id,
                'title' => 'Comment twice',
                'icon' => 'star',
                'frequency' => 'DAILY',
                'active' => 1,
                'criteria_actionType' => 'COMMENT_CREATED',
                'criteria_targetCount' => 2,
                'rewards_xp' => 30,
                'rewards_coins' => 10,
                'sort_order' => 0,
                'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
            ]
        );

        return $id;
    }

    /**
     * A member's claim through the public API, as a new request.
     *
     * @param array<string, mixed> $body
     */
    protected function claim(string $token, array $body): WP_REST_Response
    {
        return $this->write('POST', '/gamification/claim', $token, $body);
    }

    /**
     * A member's progress rows of a quest: [periodId, currentCount, isClaimed] by period.
     *
     * @return list<array{string, int, int}>
     */
    protected function progressOf(string $profileId, string $questId): array
    {
        $db = $this->db();
        $rows = $db->get_results($db->prepare(
            'SELECT periodId, currentCount, isClaimed FROM %i WHERE profile_id = %s AND quest_id = %s '
            . 'ORDER BY periodId',
            $this->gamificationTables->name(GamificationTables::QUEST_PROGRESSES),
            $profileId,
            $questId
        ), ARRAY_A);

        return array_map(
            static fn (array $row): array => [
                (string) $row['periodId'],
                (int) $row['currentCount'],
                (int) $row['isClaimed'],
            ],
            is_array($rows) ? $rows : []
        );
    }

    /**
     * The id of a level by name.
     */
    protected function levelId(string $name): string
    {
        $db = $this->db();

        return (string) $db->get_var($db->prepare(
            'SELECT _id FROM %i WHERE name = %s',
            $this->gamificationTables->name(GamificationTables::LEVELS),
            $name
        ));
    }
}
