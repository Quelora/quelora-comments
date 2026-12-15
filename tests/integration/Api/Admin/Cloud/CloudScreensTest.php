<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Cloud;

use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\MockCloudAdmin;

/**
 * Each screen of the admin app in cloud mode (stage 5.2, specs/cloud-mode.md §3.2), as the routes it calls, against
 * the mock cloud: the answers keep the local shapes and `local` as the `cid`, the cloud gets the site's `cid`, nothing
 * of the community is written locally and no secret reaches the browser.
 */
final class CloudScreensTest extends CloudModeTestCase
{
    private const ENTITY = 'f1f1f1f1f1f1f1f1f1f10001';

    private const ID = 'f0f0f0f0f0f0f0f000000001';

    private const OTHER = 'QU-OTHER000-XXXXX';

    private const AUTHOR = 'abababababababababababababababababababababababababababababababab';

    /** @var array<string, int> */
    private array $rows = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->logIn('administrator');
        $this->rows = self::communityRows();
    }

    public function tear_down(): void
    {
        $this->assertSame($this->rows, self::communityRows(), 'Cloud mode writes no community data locally.');
        parent::tear_down();
    }

    public function test_the_dashboard(): void
    {
        $clients = $this->call('GET', '/user/clients');
        $stats = $this->call('GET', '/stats/get', null, ['cid' => 'local']);

        $client = $this->body($clients)['clients'][0];
        $this->assertSame(['local', 'Mock site'], [$client['cid'], $client['description']]);
        $this->assertSame('********', $client['config']['moderation']['apiKey']);
        $this->assertSame(200, $stats->get_status());
        $this->assertSame(['local'], $this->body($stats)['cids']);
        $this->assertSame($this->siteCid, $this->lastQuery()['cid']);
        $this->assertSame(['GET /user/clients', 'GET /stats/get'], $this->cloudCalls());
        $this->assertNoSecret($clients, $stats);
    }

    public function test_the_posts_and_the_trash(): void
    {
        $list = $this->call('GET', '/client/posts', null, ['page' => '1', 'limit' => '10', 'sort' => 'commentsCount']);
        $sort = $this->lastQuery()['sort'];
        $trash = $this->call('GET', '/client/posts', null, ['deleted' => 'true', 'sort' => 'deleted_at']);
        $trashSort = $this->lastQuery()['sort'];
        $trashed = $this->call('PATCH', '/client/trash', ['cid' => 'local', 'entity' => self::ENTITY]);
        $sent = $this->lastBody();
        $restored = $this->call('PATCH', '/client/restore', ['cid' => 'local', 'entity' => self::ENTITY]);
        $refused = $this->call('PATCH', '/client/trash', ['cid' => self::OTHER, 'entity' => self::ENTITY]);

        $this->assertSame(200, $list->get_status());
        $posts = $this->body($list)['data']['posts'];
        $this->assertNotSame([], $posts);
        foreach ($posts as $post) {
            $this->assertIsInt($post['commentsCount'], 'The local alias of the comment count.');
            $this->assertSame('local', $post['cid']);
        }
        $this->assertSame(['commentCount', 'deletion.movedToTrashAt'], [$sort, $trashSort]);
        $this->assertSame(200, $trash->get_status());
        $this->assertSame([200, 200], [$trashed->get_status(), $restored->get_status()]);
        $this->assertSame(['cid' => $this->siteCid, 'entity' => self::ENTITY], $sent);
        $this->assertSame(
            [403, ['success' => false, 'error' => 'Access denied', 'message' => 'Access denied']],
            [$refused->get_status(), $refused->get_data()]
        );
        $this->assertSame(
            ['GET /client/posts', 'GET /client/posts', 'PATCH /client/trash', 'PATCH /client/restore'],
            $this->cloudCalls()
        );
        $this->assertNoSecret($list, $trash, $trashed, $restored);
    }

    public function test_the_comments_of_a_post(): void
    {
        $comments = $this->call('GET', '/client/posts/' . self::ID . '/', null, ['page' => '1', 'limit' => '10']);
        $hide = $this->call('PATCH', '/client/comments/' . self::ID . '/hide', null, ['cid' => 'local']);
        $unhide = $this->call('PATCH', '/client/comments/' . self::ID . '/unhide', null, ['cid' => 'local']);
        $ban = $this->call('PATCH', '/client/users/' . self::AUTHOR . '/ban', null, ['cid' => 'local']);
        $unban = $this->call('PATCH', '/client/users/' . self::AUTHOR . '/unban', null, ['cid' => 'local']);
        $mismatch = $this->call('PATCH', '/client/comments/' . self::ID . '/hide', null, ['cid' => self::OTHER]);

        $this->assertSame(200, $comments->get_status());
        $this->assertArrayHasKey('comments', $this->body($comments)['data']);
        $this->assertSame([200, 200, 200, 200], [
            $hide->get_status(),
            $unhide->get_status(),
            $ban->get_status(),
            $unban->get_status(),
        ]);
        $profile = $this->body($ban)['data'];
        $this->assertSame('local', $profile['cid']);
        $this->assertArrayNotHasKey('password', $profile);
        $this->assertArrayNotHasKey('trust', $profile);
        $this->assertSame([null, []], [$profile['location'], $profile['pushSubscriptions']]);
        $this->assertSame([403, ['success' => false, 'error' => 'CID mismatch']], [
            $mismatch->get_status(),
            $mismatch->get_data(),
        ]);
        $this->assertSame([
            'GET /client/posts/' . self::ID,
            'PATCH /client/comments/' . self::ID . '/hide',
            'PATCH /client/comments/' . self::ID . '/unhide',
            'PATCH /client/users/' . self::AUTHOR . '/ban',
            'PATCH /client/users/' . self::AUTHOR . '/unban',
        ], $this->cloudCalls());
        $this->assertNoSecret($comments, $hide, $unhide, $ban, $unban);
    }

    public function test_the_reports(): void
    {
        $reports = $this->call('GET', '/client/reports', null, ['cid' => 'local', 'page' => '1', 'limit' => '10']);
        $resolve = $this->call('PATCH', '/client/reports/' . self::ID . '/resolve', ['action' => 'dismiss']);

        $this->assertSame([200, 200], [$reports->get_status(), $resolve->get_status()]);
        $this->assertArrayHasKey('reports', $this->body($reports)['data']);
        $this->assertSame($this->siteCid, $this->lastQuery()['cid']);
        $this->assertSame(['action' => 'dismiss'], $this->lastBody());
        $this->assertNoSecret($reports, $resolve);
    }

    public function test_the_profiles(): void
    {
        $users = $this->call('GET', '/client/users', null, ['cid' => 'local', 'page' => '1', 'limit' => '10']);
        $stats = $this->call('GET', '/client/users/' . self::AUTHOR . '/stats', null, ['cid' => 'local']);
        $list = $this->call('GET', '/client/users/' . self::AUTHOR . '/comments-list', null, ['cid' => 'local']);

        $this->assertSame([200, 200, 200], [$users->get_status(), $stats->get_status(), $list->get_status()]);
        $profiles = $this->body($users)['data']['users'];
        $this->assertNotSame([], $profiles);
        foreach ($profiles as $profile) {
            $this->assertSame('local', $profile['cid']);
            $this->assertArrayNotHasKey('password', $profile);
            $this->assertSame([], $profile['pushSubscriptions']);
        }
        $this->assertArrayHasKey('stats', $this->body($stats)['data']);
        $this->assertArrayHasKey('comments', $this->body($list)['data']);
        $this->assertNoSecret($users, $stats, $list);
    }

    public function test_the_analytics(): void
    {
        $posts = $this->call('GET', '/stats/get/posts/list', null, ['cid' => 'local', 'sortBy' => 'created_at']);
        $post = $this->call('GET', '/stats/get/post/' . self::ENTITY, null, ['cid' => 'local']);
        $moderation = $this->call('GET', '/stats/get/moderation-analytics', null, ['cid' => 'local']);

        $this->assertSame([200, 200, 200], [$posts->get_status(), $post->get_status(), $moderation->get_status()]);
        $this->assertSame(['local'], $this->body($posts)['cids']);
        $this->assertArrayHasKey('interactionTotals', $this->body($post));
        $this->assertArrayHasKey('totals', $this->body($moderation));
        $this->assertSame([
            'GET /stats/get/posts/list',
            'GET /stats/get/post/' . self::ENTITY,
            'GET /stats/get/moderation-analytics',
        ], $this->cloudCalls());
        $this->assertNoSecret($posts, $post, $moderation);
    }

    public function test_the_settings_keep_what_the_screens_do_not_show(): void
    {
        $client = $this->body($this->call('GET', '/user/clients'))['clients'][0];
        $client['config']['moderation']['prompt'] = 'Judge "{text}" kindly.';
        $client['config']['login']['jwtSecret'] = 'typed-in-the-browser';

        $saved = $this->call('PUT', '/client/update-cid', [
            'cid' => 'local',
            'description' => 'Renamed site',
            'config' => $client['config'],
            'postConfig' => $client['postConfig'],
        ]);
        $moderation = $this->call('POST', '/client/moderation', [
            'cid' => 'local',
            'text' => 'Hello',
            'config' => $client['config']['moderation'],
        ]);
        $sentKey = $this->lastBody()['config']['apiKey'];
        $toxicity = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Hello',
            'toxicityConfig' => $client['config']['toxicity'],
        ]);

        $this->assertSame(200, $saved->get_status());
        $config = $this->cloud->admin->config;
        $this->assertSame(MockCloudAdmin::JWT_SECRET, $config['login']['jwtSecret'], 'login.jwtSecret is kept.');
        $this->assertFalse($config['login']['queloraSession']);
        $this->assertSame(wp_login_url(), $config['login']['loginUrl']);
        $this->assertContains(self::siteOrigin(), $config['cors']['allowedOrigins']);
        $this->assertContains('https://cloud-site.example.test', $config['cors']['allowedOrigins']);
        $this->assertSame('synthetic-geo', $config['geolocation']['frontend']['apiKey'], 'Modules not shown stay.');
        $this->assertSame(MockCloud::PROVIDER_KEY, $config['moderation']['apiKey'], 'The masked key is kept.');
        $this->assertSame('Judge "{text}" kindly.', $config['moderation']['prompt']);
        $this->assertArrayNotHasKey('followers', $config);
        $this->assertSame('Renamed site', $this->cloud->admin->description);
        $this->assertSame('local', $this->body($saved)['client']['cid']);
        $this->assertSame([200, 200], [$moderation->get_status(), $toxicity->get_status()]);
        $this->assertSame(MockCloud::PROVIDER_KEY, $sentKey, 'The provider test uses the stored key.');
        $this->assertNoSecret($saved, $moderation, $toxicity);
    }

    public function test_an_invalid_setting_is_refused_before_the_cloud_is_called(): void
    {
        $invalid = $this->call('PUT', '/client/update-cid', [
            'cid' => 'local',
            'description' => 'Site',
            'config' => ['captcha' => ['enabled' => true]],
        ]);

        $this->assertSame(400, $invalid->get_status());
        $this->assertFalse($invalid->get_data()['success']);
        $this->assertSame([], $this->cloud->requestsTo('/client/update-cid'));
    }

    public function test_the_setup_wizard(): void
    {
        $setup = new SetupState(new WordPressOptionStore());
        $setup->markPending();

        $answer = $this->call('PATCH', '/client/local/quick-setup', [
            'siteName' => 'Wizard site',
            'language' => 'en',
            'config' => ['entityConfig' => ['interactionPlacement' => ['deterministic' => true]]],
        ]);

        $this->assertSame(200, $answer->get_status());
        $this->assertSame(['success', 'client'], array_keys($this->body($answer)));
        $this->assertSame('local', $this->body($answer)['client']['cid']);
        $this->assertSame('Wizard site', $this->cloud->admin->description);
        $this->assertSame('en', $this->cloud->admin->config['language']['default']);
        $this->assertTrue($this->cloud->admin->config['entityConfig']['interactionPlacement']['deterministic']);
        $this->assertSame(MockCloudAdmin::JWT_SECRET, $this->cloud->admin->config['login']['jwtSecret']);
        $this->assertTrue($setup->isConfigured(), 'The wizard is done locally too.');
        $this->assertSame([], $this->cloud->requestsTo('/quick-setup'));
        $this->assertNoSecret($answer);
    }

    public function test_the_editor_panel_of_a_post_the_user_may_edit(): void
    {
        $author = $this->logIn('author');
        $id = self::factory()->post->create(['post_status' => 'publish', 'post_author' => $author]);
        $entity = EntityId::fromPostId($id);
        $this->rows = self::communityRows();

        $form = $this->call('GET', '/client/post/local/' . $entity . '/');
        $formCall = $this->cloudCalls()[0];
        $save = $this->call('PUT', '/client/upsert-post', [
            'cid' => 'local',
            'entity' => $entity,
            'config' => ['interaction' => ['allow_likes' => false]],
            'title' => 'Not forwarded',
            'link' => 'https://elsewhere.example.test/',
        ]);

        $this->assertSame(200, $form->get_status());
        $this->assertSame('GET /client/post/' . $this->siteCid . '/' . $entity, $formCall);
        $config = $this->body($form)['data']['config'];
        $this->assertTrue($config['interaction']['allow_likes'], "The post's own settings win.");
        $this->assertTrue($config['comments']['allowGif'], "The cloud's site defaults fill what the post lacks.");
        $this->assertSame(200, $save->get_status());
        $this->assertSame(['cid', 'entity', 'config'], array_keys($this->lastBody()), 'Only the whitelist is sent.');
        $this->assertSame($this->siteCid, $this->lastBody()['cid']);
        $this->assertNoSecret($form, $save);
    }

    public function test_the_editor_panel_of_another_authors_post_is_refused_before_the_cloud(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        $id = self::factory()->post->create(['post_status' => 'publish', 'post_author' => $other]);
        $entity = EntityId::fromPostId($id);
        $this->logIn('author');
        $this->rows = self::communityRows();

        $form = $this->call('GET', '/client/post/local/' . $entity . '/');
        $save = $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => []]);

        foreach ([$form, $save] as $response) {
            $this->assertSame(403, $response->get_status());
            $this->assertSame('rest_forbidden', $response->get_data()['code']);
        }
        $this->assertSame([], $this->cloud->requests);
    }

    public function test_a_save_without_a_valid_entity_never_reaches_the_cloud(): void
    {
        $this->logIn('author');
        $this->rows = self::communityRows();

        $cases = [
            'not an id' => [['cid' => 'local', 'entity' => 'not-an-id', 'config' => []], 400, 'Invalid entity ID.'],
            'an array' => [['cid' => 'local', 'entity' => ['$ne' => null], 'config' => []], 400, 'Invalid entity ID.'],
            'none' => [['cid' => 'local', 'config' => []], 400, 'Invalid entity ID.'],
            'no cid' => [['entity' => 'not-an-id', 'config' => []], 400, 'CID missing'],
            'another cid' => [['cid' => 'other', 'entity' => 'not-an-id', 'config' => []], 403, 'Access denied'],
        ];
        foreach ($cases as $case => [$body, $status, $message]) {
            $save = $this->call('PUT', '/client/upsert-post', $body);

            $this->assertSame($status, $save->get_status(), $case);
            $this->assertSame($message, $this->body($save)['message'] ?? null, $case);
        }
        $this->assertSame([], $this->cloud->requests);
    }

    public function test_a_save_sends_the_entity_the_rights_check_used(): void
    {
        $author = $this->logIn('author');
        $id = self::factory()->post->create(['post_status' => 'publish', 'post_author' => $author]);
        $entity = EntityId::fromPostId($id);
        $this->rows = self::communityRows();

        $save = $this->call('PUT', '/client/upsert-post', [
            'cid' => 'local',
            'entity' => strtoupper($entity),
            'config' => [],
        ]);

        $this->assertSame(200, $save->get_status());
        $this->assertSame($entity, $this->lastBody()['entity']);
    }

    public function test_a_cloud_outage_is_a_503_with_retry_after(): void
    {
        $this->cloud->failWith(429, '{"message":"Too many requests"}', ['Retry-After' => '9']);

        $answer = $this->call('GET', '/client/reports', null, ['cid' => 'local']);

        $this->assertSame(503, $answer->get_status());
        $this->assertSame('quelora_cloud_unavailable', $answer->get_data()['code']);
        $this->assertSame('9', $answer->get_headers()['Retry-After'] ?? null);
    }
}
