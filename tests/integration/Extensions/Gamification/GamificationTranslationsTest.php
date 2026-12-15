<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\Admin\TranslateController;
use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;
use WP_REST_Response;

/**
 * Translations of the texts an administrator writes (task 7.10, specs/gamification.md §3.13, decision D138): the
 * admin routes store them, members read each text in their widget's language or the base text, the defaults ship
 * translated, and the translate route fills a language through the comments' provider (Google's answers stubbed by
 * `pre_http_request`: nothing reaches the network).
 */
final class GamificationTranslationsTest extends ShopTestCase
{
    private const KEY = 'synthetic-google-key-0002';

    /** @var list<array<string, mixed>> The provider requests, decoded. */
    private array $requests = [];

    /** Whether the provider fails. */
    private bool $failing = false;

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
    }

    /**
     * The `pre_http_request` filter: Google's translate endpoint answers `[<target>] <text>`.
     *
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|WP_Error
     */
    public function answerProvider(mixed $preempt, array $args, string $url): false|array|WP_Error
    {
        if (!str_starts_with($url, 'https://translation.googleapis.com/')) {
            return $preempt;
        }
        $body = json_decode((string) ($args['body'] ?? ''), true);
        $this->requests[] = is_array($body) ? $body : [];
        if ($this->failing) {
            return new WP_Error('http_request_failed', 'Connection timed out');
        }
        $text = sprintf('[%s] %s', (string) ($body['target'] ?? ''), (string) ($body['q'] ?? ''));

        return [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) wp_json_encode(['data' => ['translations' => [['translatedText' => $text]]]]),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }

    public function test_quests_are_read_in_the_members_language_or_in_the_base_text(): void
    {
        $created = $this->admin('POST', '/gamification/quests', [], [
            'title' => 'Comment three times',
            'description' => 'Join the conversation',
            'frequency' => 'DAILY',
            'criteria' => ['actionType' => 'COMMENT_CREATED', 'targetCount' => 3],
            'rewards' => ['xp' => 30, 'coins' => 10],
            'translations' => [
                'fr' => ['title' => '  '],
                'es' => ['title' => ' Comenta tres veces ', 'description' => 'Únete a la conversación'],
                'he' => ['title' => '<b>הגב שלוש פעמים</b>'],
            ],
        ]);
        $this->assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $quest = $this->body($created)['quest'];
        $this->assertSame('Comment three times', $quest['title'], 'The admin document keeps the base text.');
        $this->assertSame([
            'es' => ['title' => 'Comenta tres veces', 'description' => 'Únete a la conversación'],
            'he' => ['title' => '<b>הגב שלוש פעמים</b>'],
        ], $quest['translations'], 'Trimmed, empty ones left out, in the widget order; the text stored as written.');

        $titles = fn (array $user): string => (string) array_column(
            $this->body($this->read('/gamification/me', $user['token']))['dailyQuests'],
            'title',
            'id'
        )[$quest['_id']];
        $this->setLanguage($this->user1['profile']->id, 'es');
        $this->assertSame('Comenta tres veces', $titles($this->user1));
        $this->setLanguage($this->user1['profile']->id, 'he');
        $this->assertSame('<b>הגב שלוש פעמים</b>', $titles($this->user1), 'Plain text: the widget escapes it.');
        $this->setLanguage($this->user1['profile']->id, 'de');
        $this->assertSame('Comment three times', $titles($this->user1), 'No German: the base text.');
        $this->setLanguage($this->user1['profile']->id, 'auto');
        $this->assertSame('Comment three times', $titles($this->user1), 'No language: the site language (en).');

        // A change without `translations` keeps them; `{}` removes them.
        $kept = $this->admin('PUT', '/gamification/quests/' . $quest['_id'], [], ['title' => 'Comment thrice']);
        $this->assertSame(200, $kept->get_status(), (string) wp_json_encode($kept->get_data()));
        $this->assertSame($quest['translations'], $this->body($kept)['quest']['translations']);
        $cleared = $this->admin('PUT', '/gamification/quests/' . $quest['_id'], [], ['translations' => []]);
        $this->assertSame([], $this->body($cleared)['quest']['translations']);
        $this->assertNull($this->db()->get_var($this->db()->prepare(
            'SELECT translations FROM %i WHERE _id = %s',
            $this->gamificationTables->name(GamificationTables::QUESTS),
            $quest['_id']
        )));
        $this->setLanguage($this->user1['profile']->id, 'es');
        $this->assertSame('Comment thrice', $titles($this->user1));
    }

    public function test_translations_are_validated_as_the_base_texts(): void
    {
        $quest = $this->addQuest();
        $level = $this->levelId('Seed');
        $item = $this->item(['name' => 'Freeze', 'effectType' => 'STREAK_FREEZE', 'type' => 'CONSUMABLE']);
        $cases = [
            'not an object' => 'Hola',
            'a list' => [['title' => 'Hola']],
            'a language the widget does not ship' => ['ko' => ['title' => '안녕']],
            'a field the kind does not translate' => ['es' => ['icon' => 'x']],
            'a text that is not a string' => ['es' => ['title' => ['Hola']]],
            'a title too long' => ['es' => ['title' => str_repeat('ñ', 101)]],
        ];
        foreach ($cases as $message => $translations) {
            $this->assertInvalid(
                'Invalid translations',
                $this->admin('PUT', '/gamification/quests/' . $quest, [], ['translations' => $translations]),
                $message
            );
        }
        $this->assertInvalid('Invalid translations', $this->admin('POST', '/gamification/levels', [], [
            '_id' => $level,
            'translations' => ['es' => ['name' => str_repeat('a', 65)]],
        ]));
        $this->assertInvalid('Invalid translations', $this->admin('PUT', '/gamification/shop/items/' . $item, [], [
            'translations' => ['es' => ['title' => 'Congelar']],
        ]));
        $this->assertInvalid('Invalid translations', $this->admin('PUT', '/gamification/config', [], [
            'currency' => ['translations' => ['es' => ['symbol' => '€']]],
        ]));
        $levels = $this->body($this->admin('GET', '/gamification/levels'));
        $this->assertSame(['name' => 'Semilla'], $levels[1]['translations']['es'], 'Nothing was changed.');
    }

    public function test_levels_items_and_the_currency_are_read_in_the_members_language(): void
    {
        // The defaults ship translated.
        $this->setLanguage($this->user1['profile']->id, 'es');
        $state = $this->body($this->read('/gamification/me', $this->user1['token']));
        $this->assertSame(['Novato', 'Semilla'], [$state['level']['name'], $state['nextLevel']['name']]);
        $this->assertSame(['name' => 'Monedas', 'singularName' => 'Moneda', 'symbol' => '🪙'], $state['currency']);

        // The administrator's own: a level renamed, its translations replaced; the currency's.
        $seed = $this->levelId('Seed');
        $saved = $this->admin('POST', '/gamification/levels', [], [
            '_id' => $seed,
            'name' => 'Sprout',
            'description' => 'Growing',
            'translations' => ['es' => ['name' => 'Brote', 'description' => 'Creciendo'], 'ja' => ['name' => '芽']],
        ]);
        $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $this->assertSame(
            ['es' => ['name' => 'Brote', 'description' => 'Creciendo'], 'ja' => ['name' => '芽']],
            $this->body($saved)['level']['translations']
        );
        $config = $this->admin('PUT', '/gamification/config', [], ['currency' => [
            'name' => 'Gems',
            'singularName' => 'Gem',
            'translations' => ['es' => ['name' => 'Gemas', 'singularName' => 'Gema'], 'de' => ['name' => 'Juwelen']],
        ]]);
        $this->assertSame(200, $config->get_status(), (string) wp_json_encode($config->get_data()));
        $this->assertSame(
            ['de' => ['name' => 'Juwelen'], 'es' => ['name' => 'Gemas', 'singularName' => 'Gema']],
            $this->body($config)['config']['currency']['translations']
        );
        $state = $this->body($this->read('/gamification/me', $this->user1['token']));
        $this->assertSame(['Brote', 'Creciendo'], [$state['nextLevel']['name'], $state['nextLevel']['description']]);
        $this->assertSame(['Gemas', 'Gema'], [$state['currency']['name'], $state['currency']['singularName']]);
        $this->setLanguage($this->user1['profile']->id, 'de');
        $state = $this->body($this->read('/gamification/me', $this->user1['token']));
        $this->assertSame(['Sprout', 'Growing'], [$state['nextLevel']['name'], $state['nextLevel']['description']]);
        $this->assertSame(['Juwelen', 'Gem'], [$state['currency']['name'], $state['currency']['singularName']]);

        // The shop, a purchase and the inventory.
        $item = $this->item([
            'name' => 'Streak freeze',
            'description' => 'Keeps your streak',
            'effectType' => 'STREAK_FREEZE',
            'type' => 'CONSUMABLE',
            'translations' => ['de' => ['name' => 'Serienschutz']],
        ]);
        $this->assertSame(['Serienschutz'], $this->shopNames($this->user1['token']));
        $this->fund($this->user1, 20);
        $bought = $this->body($this->buy($this->user1['token'], $item));
        $this->assertSame(['Serienschutz', 'Keeps your streak', 'Juwelen'], [
            $bought['item']['name'],
            $bought['item']['description'],
            $bought['currency']['name'],
        ]);
        $this->assertSame('Serienschutz', $this->inventory($this->user1['token'])[0]['item_id']['name']);
        $this->setLanguage($this->user1['profile']->id, 'it');
        $this->assertSame(['Streak freeze'], $this->shopNames($this->user1['token']));
        $this->assertSame('Streak freeze', $this->inventory($this->user1['token'])[0]['item_id']['name']);
    }

    public function test_the_leaderboard_and_public_stats_are_cached_per_language(): void
    {
        $this->usePersistentCache();
        $this->postComment($this->user1['token'], 'Earning');
        $this->tick();
        $public = '/gamification/user/' . $this->user1['profile']->author . '/public';

        $level = fn (array $user): string => (string) $this->body(
            $this->read('/gamification/leaderboard', $user['token'])
        )['leaderboard'][0]['level']['name'];
        $stats = fn (array $user): string => (string) $this->body(
            $this->read($public, $user['token'])
        )['level']['name'];
        $this->assertSame('Novice', $level($this->user1));
        $this->assertSame('Novice', $stats($this->user1));
        $this->setLanguage($this->user2['profile']->id, 'ja');
        $this->assertSame('見習い', $level($this->user2));
        $this->assertSame('見習い', $stats($this->user2));
        $this->assertSame('Novice', $level($this->user1), 'The English list is still the English one.');
        $this->assertSame('Novice', $stats($this->user1));
    }

    public function test_the_translate_route_fills_a_language_through_the_comments_provider(): void
    {
        // The site's language, whatever an earlier test left in WordPress's locale.
        add_filter('locale', static fn (): string => 'en_US');
        $status = $this->admin('GET', TranslateController::PATH);
        $this->assertSame(200, $status->get_status());
        $this->assertSame(
            ['success' => true, 'available' => false, 'languages' => [
                'ar', 'de', 'en', 'es', 'fr', 'he', 'hi', 'it', 'ja', 'pt', 'ru', 'zh',
            ], 'siteLanguage' => 'en'],
            $this->body($status)
        );
        $body = ['kind' => 'quest', 'target' => 'es', 'texts' => ['title' => 'Comment twice', 'description' => '']];
        $refused = $this->admin('POST', TranslateController::PATH, [], $body);
        $this->assertInvalid(TranslateController::NOT_SET_UP, $refused);
        $this->assertSame([], $this->requests);

        $this->saveGoogle();
        $this->assertTrue($this->body($this->admin('GET', TranslateController::PATH))['available']);
        $translated = $this->admin('POST', TranslateController::PATH, [], $body);
        $this->assertSame(200, $translated->get_status(), (string) wp_json_encode($translated->get_data()));
        $this->assertSame(
            ['success' => true, 'target' => 'es', 'texts' => ['title' => '[es] Comment twice']],
            $this->body($translated),
            'Only the texts given; an empty one is not sent.'
        );
        $this->assertSame([['q' => 'Comment twice', 'target' => 'es', 'format' => 'text']], $this->requests);
        $this->assertSame(0, $this->rowsIn(GamificationTables::QUESTS), 'Nothing is stored.');

        // Two fields, two requests; the answer made plain text and cut to the field.
        $this->requests = [];
        $answer = $this->body($this->admin('POST', TranslateController::PATH, [], [
            'kind' => 'currency',
            'target' => 'ja',
            'texts' => ['name' => '<i>Gems</i>', 'singularName' => str_repeat('g', 32)],
        ]));
        $this->assertSame(
            ['name' => '[ja] Gems', 'singularName' => '[ja] ' . str_repeat('g', 27)],
            $answer['texts']
        );
        $this->assertCount(2, $this->requests);

        $cases = [
            'Invalid kind' => ['kind' => 'badge'] + $body,
            'Invalid language' => ['target' => 'ko'] + $body,
            'Invalid language ' => ['target' => 'es-AR'] + $body,
            'Invalid texts' => ['texts' => ['title' => '  ']] + $body,
            'Invalid texts ' => ['texts' => ['icon' => 'star']] + $body,
            'Invalid texts  ' => ['texts' => ['title' => str_repeat('t', 101)]] + $body,
            'Invalid texts   ' => ['texts' => 'Comment twice'] + $body,
        ];
        foreach ($cases as $message => $case) {
            $answer = $this->admin('POST', TranslateController::PATH, [], $case);
            $this->assertInvalid(trim($message), $answer, $message);
        }

        $this->failing = true;
        $failed = $this->admin('POST', TranslateController::PATH, [], $body);
        $message = TranslateController::FAILED;
        $this->assertSame(
            [502, ['success' => false, 'message' => $message, 'error' => $message]],
            [$failed->get_status(), $this->body($failed)]
        );
        $logged = implode("\n", $this->reports);
        $this->assertStringContainsString('gamification translation failed', $logged);
        $this->assertStringNotContainsString(self::KEY, $logged);
        $this->assertStringNotContainsString('Comment twice', $logged);

        // Comment translation off: not available, whatever the key.
        $this->saveGoogle(['enabled' => false]);
        $this->assertFalse($this->body($this->admin('GET', TranslateController::PATH))['available']);

        $this->assertSame(403, $this->admin('POST', TranslateController::PATH, [], $body, 'moderator')->get_status());
        update_option(OptionNames::MODE, 'cloud');
        $this->assertSame(501, $this->admin('POST', TranslateController::PATH, [], $body)->get_status());
    }

    public function test_the_defaults_a_site_has_get_their_translations_once(): void
    {
        global $wpdb;
        // As before task 7.10 (the column itself is added in GamificationTranslationsMigrationTest: an ALTER TABLE
        // would commit the scenario): no translations, the second level renamed.
        $levels = $this->gamificationTables->name(GamificationTables::LEVELS);
        $wpdb->query($wpdb->prepare('UPDATE %i SET translations = NULL', $levels));
        $wpdb->update($levels, ['name' => 'Sprout'], ['_id' => $this->levelId('Seed')]);
        $config = get_option(GamificationConfig::OPTION);
        $this->assertIsArray($config);
        unset($config['currency']['translations']);
        update_option(GamificationConfig::OPTION, $config);
        $this->migrateAgain();

        $this->assertSame(3, (int) get_option(OptionNames::extensionSchema(GamificationExtension::ID)));
        $translationsOf = static fn (string $name): mixed => json_decode((string) $wpdb->get_var($wpdb->prepare(
            'SELECT translations FROM %i WHERE name = %s',
            $levels,
            $name
        )), true);
        $this->assertSame(DefaultTranslations::level(0, 'Novice', 'en'), $translationsOf('Novice'));
        $this->assertSame(['name' => 'Oráculo'], $translationsOf('Oracle')['es']);
        $this->assertNull($translationsOf('Sprout'), 'A renamed level is the administrator\'s: not translated.');
        $config = get_option(GamificationConfig::OPTION);
        $this->assertSame(DefaultTranslations::currency('Coins', 'en'), $config['currency']['translations']);

        // Again: only what has none is filled; what has some is left alone, the currency renamed too.
        $wpdb->update($levels, ['name' => 'Seed'], ['_id' => $this->levelId('Sprout')]);
        $wpdb->update($levels, ['translations' => '{"es":{"name":"Principiante"}}'], ['name' => 'Novice']);
        $config['currency'] = ['name' => 'Gems', 'singularName' => 'Gem', 'symbol' => '💎'];
        update_option(GamificationConfig::OPTION, $config);
        $this->migrateAgain();
        $this->assertSame(DefaultTranslations::level(1, 'Seed', 'en'), $translationsOf('Seed'));
        $this->assertSame(['es' => ['name' => 'Principiante']], $translationsOf('Novice'));
        $this->assertArrayNotHasKey('translations', get_option(GamificationConfig::OPTION)['currency']);
    }

    /**
     * Runs the extension's migrations from version 2, as an update from before task 7.10 does.
     */
    private function migrateAgain(): void
    {
        update_option(OptionNames::extensionSchema(GamificationExtension::ID), 2);
        $this->registry?->disable(GamificationExtension::ID);
        $this->registry?->enable(GamificationExtension::ID);
    }

    /**
     * Saves the comments' translation module with Google Translate and a key.
     *
     * @param array<string, mixed> $module
     */
    private function saveGoogle(array $module = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'translation' => $module + ['enabled' => true, 'provider' => 'Google Translate', 'apiKey' => self::KEY],
        ]);
    }

    private function assertInvalid(string $message, WP_REST_Response $answer, string $label = ''): void
    {
        $this->assertSame(
            [400, ['success' => false, 'message' => $message, 'error' => $message]],
            [$answer->get_status(), $this->body($answer)],
            $label . ' ' . (string) wp_json_encode($answer->get_data())
        );
    }
}
