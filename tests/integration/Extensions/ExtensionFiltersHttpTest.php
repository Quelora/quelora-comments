<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ProfileDecorator;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Public\Profiles\ProfilesTestCase;
use WP_Error;
use WP_REST_Response;

/**
 * The points an extension changes the public routes with (specs/gamification.md §11.1 items 3, 5, 6, 7), through
 * the routes Plugin builds: its own route, the `/config` filter, the profile decorator after the caches, and the
 * comment length and GIF filters. Without an extension the same routes answer as before (the contract tests).
 */
final class ExtensionFiltersHttpTest extends ProfilesTestCase
{
    private string $errorLog = '';

    private string $previousErrorLog = '';

    private const LOCKED = 'GIFs are locked';

    /** @var list<list<string>> The ids each decorator call got. */
    private array $decorated = [];

    /** @var list<array{int, int, bool}> What the length filter was called with. */
    private array $limits = [];

    public function test_the_config_filter_adds_a_plugin_entry_and_moves_the_config_version(): void
    {
        $before = $this->config();
        $this->withExtension(static function (ExtensionHooks $hooks): void {
            $hooks->filterConfig(static function (array $body): array {
                $body['plugins']['ui'][] = ['id' => 'recorder', 'enabled' => true];

                return $body;
            });
        });

        $after = $this->config();

        $this->assertSame([], $before['plugins']['ui']);
        $this->assertSame([['id' => 'recorder', 'enabled' => true]], $after['plugins']['ui']);
        $this->assertNotSame($before['configVersion'], $after['configVersion']);
        unset($before['configVersion'], $after['configVersion'], $before['plugins']['ui'], $after['plugins']['ui']);
        $this->assertSame($before, $after);
    }

    public function test_an_extension_route_is_served_with_the_core_pipeline(): void
    {
        $this->withExtension(static function (ExtensionHooks $hooks): void {
            $hooks->publicRoutes(static fn (): array => [new RecorderPingController()]);
        });

        $response = $this->dispatch('GET', '/recorder/ping');
        $missing = $this->dispatch('GET', '/recorder/ping', ['X-Client-Id' => null]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(['pong' => true], $this->body($response));
        $this->assertSame(400, $missing->get_status(), 'The client header check of the pipeline runs first.');
    }

    public function test_profiles_are_decorated_in_threads_replies_and_profile_reads(): void
    {
        // Cached first, as a guest's earlier read would leave it.
        $this->dispatch('GET', '/posts/' . $this->post->entity . '/thread');
        $this->withExtension(function (ExtensionHooks $hooks): void {
            $hooks->decorateProfiles($this->decorator());
        });

        $thread = $this->body($this->dispatch('GET', '/posts/' . $this->post->entity . '/thread'));
        $this->newRequest();
        $replies = $this->body($this->dispatch(
            'GET',
            '/posts/' . $this->post->entity . '/replies/' . $this->vars['COMMENT_ID'] . '?sort=oldest',
            $this->bearer($this->user1)
        ));
        $this->newRequest();
        $profile = $this->body($this->dispatch(
            'GET',
            '/profile/' . $this->vars['AUTHOR_2'] . '/get',
            $this->bearer($this->user1)
        ));

        foreach ($thread['comments']['list'] as $comment) {
            $this->assertSame('L-' . $comment['profile']['_id'], $comment['profile']['levelName']);
        }
        $this->assertNotEmpty($replies['comments']['list']);
        foreach ($replies['comments']['list'] as $reply) {
            $this->assertSame('L-' . $reply['profile']['_id'], $reply['profile']['levelName']);
        }
        $this->assertSame('L-' . $this->user2['profile']->id, $profile['profile']['levelName']);
        $this->assertCount(3, $this->decorated, 'One decorator call per response.');
        $this->assertSame(
            array_values(array_unique($this->decorated[0])),
            $this->decorated[0],
            'Each profile once per call.'
        );
    }

    public function test_a_written_comment_is_decorated(): void
    {
        $this->withExtension(function (ExtensionHooks $hooks): void {
            $hooks->decorateProfiles($this->decorator());
        });

        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            $this->bearer($this->user1),
            ['text' => 'Hola']
        );

        $this->assertSame(201, $response->get_status());
        $this->assertSame(
            'L-' . $this->user1['profile']->id,
            $this->body($response)['comment']['profile']['levelName']
        );
    }

    public function test_the_length_filter_changes_a_members_limit(): void
    {
        $this->withExtension(function (ExtensionHooks $hooks): void {
            $hooks->filterCommentLimit(function (int $limit, int $userId, bool $isReply): int {
                $this->limits[] = [$limit, $userId, $isReply];

                return $userId === $this->user1['userId'] ? 300 : $limit;
            });
        });
        $long = str_repeat('a', 250);

        $mine = $this->write($this->user1, $long);
        $this->newRequest();
        $theirs = $this->write($this->user2, $long);
        $this->newRequest();
        $tooLong = $this->write($this->user1, str_repeat('a', 301));
        $this->newRequest();
        $reply = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            $this->bearer($this->user1),
            ['text' => $long]
        );

        $this->assertSame(201, $mine->get_status());
        $this->assertSame(500, $theirs->get_status());
        $this->assertSame(['message' => 'Text must not exceed 200 characters.'], $this->body($theirs));
        $this->assertSame(['message' => 'Text must not exceed 300 characters.'], $this->body($tooLong));
        $this->assertSame(201, $reply->get_status());
        $this->assertSame([200, $this->user1['userId'], false], $this->limits[0]);
        $this->assertSame([200, $this->user1['userId'], true], end($this->limits));
    }

    public function test_the_gif_check_refuses_a_comment_with_a_gif(): void
    {
        $this->lockGifsForTheFirstUser();

        $refused = $this->write($this->user1, 'Mira ![GIF](giphy|abc123)');
        $this->newRequest();
        $plain = $this->write($this->user1, 'Sin GIF');
        $this->newRequest();
        $allowed = $this->write($this->user2, 'Mira ![GIF](giphy|abc123)');

        $this->assertSame(403, $refused->get_status());
        $this->assertSame(['message' => self::LOCKED], $this->body($refused));
        $this->assertSame(201, $plain->get_status());
        $this->assertSame(201, $allowed->get_status());
    }

    public function test_the_gif_check_refuses_the_gif_routes(): void
    {
        $this->lockGifsForTheFirstUser();
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['giphy' => ['apiKey' => 'synthetic-giphy-key-0002', 'searchUrl' => '', 'trendingUrl' => '']]);
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => true]]);
        $asked = 0;
        add_filter('pre_http_request', static function () use (&$asked): WP_Error {
            ++$asked;

            return new WP_Error('offline', 'No network in tests');
        });

        $this->quietErrorLog();
        $refused = $this->dispatch('GET', '/giphy/trending', $this->bearer($this->user1));
        $this->newRequest();
        $search = $this->dispatch('GET', '/giphy/search?q=cat', $this->bearer($this->user1));
        $this->newRequest();
        $guest = $this->dispatch('GET', '/giphy/trending');

        $this->assertSame(403, $refused->get_status());
        $this->assertSame(['message' => self::LOCKED], $this->body($refused));
        $this->assertSame(403, $search->get_status());
        $this->assertNotSame(403, $guest->get_status(), 'The check let the visitor through.');
        $this->assertSame(1, $asked, 'Only the allowed request reached Giphy.');
    }

    /**
     * Registers a test extension with these points and builds the routes again.
     *
     * @param \Closure(ExtensionHooks): void $points
     */
    private function withExtension(\Closure $points): void
    {
        $this->extensions = new ExtensionPoints(function (string $line): void {
            $this->reports[] = $line;
        });
        $points(new ExtensionHooks($this->extensions, 'recorder'));
        $this->newRequest();
    }

    private function lockGifsForTheFirstUser(): void
    {
        // The site offers GIFs (decision D132), so only the extension's check decides.
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['giphy' => ['apiKey' => 'synthetic-giphy-key-0002', 'searchUrl' => '', 'trendingUrl' => '']]);
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => true]]);
        $this->withExtension(function (ExtensionHooks $hooks): void {
            $hooks->checkGifs(fn (?int $userId): ?string => $userId === $this->user1['userId'] ? self::LOCKED : null);
        });
    }

    private function decorator(): ProfileDecorator
    {
        $calls = &$this->decorated;

        return new class ($calls) implements ProfileDecorator {
            /**
             * @param list<list<string>> $calls
             */
            public function __construct(private array &$calls)
            {
            }

            public function decorate(array $profileIds): array
            {
                $this->calls[] = $profileIds;
                $fields = [];
                foreach ($profileIds as $id) {
                    $fields[$id] = ['levelName' => 'L-' . $id];
                }

                return $fields;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $this->newRequest();
        $response = $this->dispatch('GET', '/config');
        $this->assertSame(200, $response->get_status());

        return $this->body($response);
    }

    /**
     * @param array{userId: int, token: string} $user
     */
    private function write(array $user, string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            $this->bearer($user),
            ['text' => $text]
        );
    }

    /**
     * @param array{token: string} $user
     * @return array<string, string>
     */
    private function bearer(array $user): array
    {
        return ['Authorization' => 'Bearer ' . $user['token']];
    }

    /**
     * Sends the server's error log to a file of the test until it ends: the failure this test causes is logged.
     */
    private function quietErrorLog(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'qlc-ext-log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
    }

    public function tear_down(): void
    {
        if ('' !== $this->errorLog) {
            ini_set('error_log', $this->previousErrorLog);
            unlink($this->errorLog);
            $this->errorLog = '';
        }
        parent::tear_down();
    }
}
