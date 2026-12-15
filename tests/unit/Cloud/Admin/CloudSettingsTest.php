<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Admin;

use Quelora\Comments\Cloud\Admin\CloudSettings;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\MockCloudAdmin;

/**
 * The settings routes of the cloud adapter (specs/cloud-mode.md §3.3, §3.4, §3.2 S3–S5): the cloud client shown as
 * the local one with every secret masked, and saved by read-merge-write without losing what the screens do not show.
 */
final class CloudSettingsTest extends CloudAdminTestCase
{
    private const QUICK_SETUP = '/client/(?P<cid>[A-Za-z0-9_-]+)/quick-setup';

    private const TOXICITY = '/client/(?P<cid>[A-Za-z0-9_-]+)/test-toxicity';

    public function testTheClientIsTheLocalOneWithItsSecretsMasked(): void
    {
        $client = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0];

        self::assertSame('local', $client['cid']);
        self::assertSame('Mock site', $client['description']);
        self::assertSame(MockCloud::PUBLIC_API, $client['apiUrl']);
        self::assertSame('https://site.example.test', $client['siteUrl']);
        $config = $client['config'];
        self::assertSame(
            ['login', 'moderation', 'toxicity', 'translation', 'language', 'cors', 'captcha', 'authWidget', 'giphy',
                'entityConfig', 'followers', 'richContent', 'thread', 'profiles'],
            array_keys($config)
        );
        self::assertSame('********', $config['moderation']['apiKey']);
        self::assertSame('********', $config['toxicity']['providerDetails']['Perspective']['apiKey']);
        self::assertSame('', $config['toxicity']['providerDetails']['Detoxifi']['apiKey']);
        self::assertSame('********', $config['captcha']['secretKey']);
        self::assertSame('{}', $config['captcha']['credentialsJson']);
        self::assertSame('', $config['giphy']['apiKey']);
        self::assertSame(false, $config['login']['queloraSession']);
        self::assertSame([], $config['login']['providers']);
        self::assertSame(['enabled' => false, 'allowedOrigins' => []], $config['cors']);
        self::assertSame(['enabled' => true], $config['followers']);
        self::assertSame(CloudSettings::RICH_CONTENT_OFF, $config['richContent'], 'The cloud shows no embeds.');
        self::assertSame(
            ['display' => 'drawer', 'inlineMaxHeight' => 640],
            $config['thread'],
            'The local display setting (D146).'
        );
        self::assertFalse($config['profiles']['socialLinks']['enabled'], 'Local only, at its default (D145).');
        self::assertSame('.post', $config['entityConfig']['selector']);
        self::assertSame(0.7, $config['toxicity']['thresholds']['toxicity']);
        self::assertSame(0.8, $config['toxicity']['thresholds']['insult'], 'Defaults fill what the cloud lacks.');
        self::assertTrue($client['postConfig']['comments']['allowGif']);
        self::assertFalse($client['postConfig']['interaction']['allow_likes']);
        self::assertSame([], $client['enterpriseModules']);
        $vapid = $this->call(CloudPolicy::S1, 'GET', '/user/clients')->body['clients'][0]['vapid'];
        self::assertSame('{}', json_encode($vapid));
    }

    public function testModeratorsGetNoConfiguration(): void
    {
        $this->site->manage = false;

        $client = $this->call(CloudPolicy::S1, 'GET', '/user/clients')->body['clients'][0];

        self::assertSame('{}', json_encode($client['config']));
        self::assertSame('{}', json_encode($client['postConfig']));
        self::assertSame('Mock site', $client['description']);
    }

    public function testASaveKeepsWhatTheScreensDoNotShow(): void
    {
        $config = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0]['config'];
        $config['moderation']['prompt'] = 'A new prompt for "{text}".';
        $config['captcha']['enabled'] = true;
        $config['followers']['enabled'] = false;
        $config['richContent']['embeds']['youtube'] = true;
        $config['thread']['display'] = 'inline_desktop';
        $config['thread']['inlineMaxHeight'] = 1000;
        $config['profiles']['socialLinks']['enabled'] = true;
        $config['login']['jwtSecret'] = 'from-the-browser';
        $config['cors'] = ['enabled' => false, 'allowedOrigins' => []];

        $answer = $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => '  Renamed site ',
            'config' => $config,
            'postConfig' => ['interaction' => ['allow_shares' => false]],
        ]);

        self::assertSame(200, $answer->status);
        $saved = $this->cloud->admin->config;
        self::assertSame(MockCloudAdmin::JWT_SECRET, $saved['login']['jwtSecret'], 'The widget secret stays.');
        self::assertSame(['Google'], $saved['login']['providers']);
        self::assertFalse($saved['login']['queloraSession']);
        self::assertSame('https://site.example.test/wp-login.php', $saved['login']['loginUrl']);
        self::assertSame('x-secret', $saved['login']['providerDetails']['Google']['clientSecret']);
        self::assertSame(
            ['enabled' => true, 'allowedOrigins' => ['https://cloud-site.example.test', 'https://site.example.test']],
            $saved['cors']
        );
        self::assertSame(MockCloud::PROVIDER_KEY, $saved['moderation']['apiKey'], 'A masked secret is unmasked.');
        self::assertSame('A new prompt for "{text}".', $saved['moderation']['prompt']);
        self::assertSame(MockCloudAdmin::TOXICITY_KEY, $saved['toxicity']['providerDetails']['Perspective']['apiKey']);
        self::assertSame(['languages' => ['en']], $saved['toxicity']['configJson'], 'A key the form lacks stays.');
        self::assertSame(MockCloudAdmin::RECAPTCHA_CREDENTIALS, $saved['captcha']['credentialsJson']);
        self::assertSame(MockCloudAdmin::CAPTCHA_SECRET, $saved['captcha']['secretKey']);
        self::assertTrue($saved['captcha']['enabled']);
        self::assertSame('synthetic-geo', $saved['geolocation']['frontend']['apiKey'], 'Hidden modules stay.');
        self::assertArrayNotHasKey('followers', $saved);
        self::assertArrayNotHasKey('richContent', $saved, 'The cloud refuses modules it does not have.');
        self::assertArrayNotHasKey('thread', $saved);
        self::assertArrayNotHasKey('profiles', $saved, 'Local only (D145).');
        self::assertSame(
            ['display' => 'inline_desktop', 'inlineMaxHeight' => 1000],
            $this->site->thread,
            'Saved in the local settings (D146).'
        );
        self::assertSame('Renamed site', $this->cloud->admin->description);
        self::assertFalse($this->cloud->admin->postConfig['interaction']['allow_shares']);
        self::assertFalse($this->cloud->admin->postConfig['interaction']['allow_likes'], 'postConfig is merged.');
        self::assertTrue($this->cloud->admin->postConfig['comments']['allowGif']);

        $client = self::json($answer)['client'];
        self::assertSame(['success' => true, 'message' => 'Client updated successfully'], array_slice(
            self::json($answer),
            0,
            2
        ));
        self::assertSame('local', $client['cid']);
        self::assertSame('********', $client['config']['moderation']['apiKey']);
        self::assertSame(['enabled' => false, 'allowedOrigins' => []], $client['config']['cors']);
        self::assertSame(['display' => 'inline_desktop', 'inlineMaxHeight' => 1000], $client['config']['thread']);
        self::assertNull($client['resilience']);
        self::assertArrayNotHasKey('enterpriseModules', $client);
    }

    public function testAnUnknownThreadDisplayIsRefusedAndNothingIsSaved(): void
    {
        $config = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0]['config'];
        $config['thread']['display'] = 'sidebar';

        $answer = $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => 'Mock site',
            'config' => $config,
        ]);

        self::assertSame(400, $answer->status);
        self::assertSame(['display' => 'drawer', 'inlineMaxHeight' => 640], $this->site->thread);
        self::assertSame(0, $this->site->saves, 'The cloud was not called.');
    }

    public function testABoxHeightOutOfRangeIsRefusedAndNothingIsSaved(): void
    {
        $config = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0]['config'];
        $config['thread'] = ['display' => 'inline_desktop', 'inlineMaxHeight' => 200];

        $answer = $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => 'Mock site',
            'config' => $config,
        ]);

        self::assertSame(400, $answer->status);
        self::assertSame(
            "'inlineMaxHeight' field in thread must be an integer from 360 to 1200",
            self::json($answer)['error']
        );
        self::assertSame(['display' => 'drawer', 'inlineMaxHeight' => 640], $this->site->thread);
        self::assertSame(0, $this->site->saves, 'The cloud was not called.');
    }

    public function testAnEmptySecretClearsIt(): void
    {
        $config = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0]['config'];
        $config['moderation']['apiKey'] = '';
        $config['toxicity']['providerDetails']['Perspective']['apiKey'] = 'a-new-key';

        $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => 'Site',
            'config' => $config,
        ]);

        self::assertSame('', $this->cloud->admin->config['moderation']['apiKey']);
        $perspective = $this->cloud->admin->config['toxicity']['providerDetails']['Perspective'];
        self::assertSame('a-new-key', $perspective['apiKey']);
    }

    public function testTheLocalRulesRunFirst(): void
    {
        $cases = [
            [['cid' => 'local'], 400, 'Valid description is required'],
            [['cid' => 'QU-OTHER000-XXXXX', 'description' => 'x'], 403, 'Access denied to this client'],
            [['cid' => 'local', 'description' => str_repeat('x', 51)], 400, 'Description cannot exceed 50 characters'],
            [['cid' => 'local', 'description' => 'x', 'config' => ['nope' => []]], 400, 'Invalid config keys: nope'],
            [['cid' => 'local', 'description' => 'x', 'config' => ['captcha' => ['enabled' => true]]], 400,
                'captcha.siteKey must be a non-empty string with max length 250 when enabled'],
            [['cid' => 'local', 'description' => 'x', 'postConfig' => ['visibility' => 'secret']], 400,
                'Invalid value for visibility: secret'],
        ];
        foreach ($cases as [$body, $status, $error]) {
            $answer = $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], $body);

            self::assertSame([$status, ['success' => false, 'error' => $error]], [$answer->status, $answer->body]);
        }
        self::assertSame([], $this->cloud->requestsTo('/client/update-cid'), 'Nothing is sent to the cloud.');
    }

    public function testTheGeneralPostSettingsSaveOnlyThePostConfig(): void
    {
        $before = $this->cloud->admin->config;

        $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => 'Mock site',
            'postConfig' => ['limits' => ['comment_text' => 500]],
        ]);

        self::assertSame(500, $this->cloud->admin->postConfig['limits']['comment_text']);
        self::assertSame($before['moderation'], $this->cloud->admin->config['moderation']);
        self::assertSame($before['login']['jwtSecret'], $this->cloud->admin->config['login']['jwtSecret']);
    }

    public function testQuickSetupAppliesTheLocalRulesAndSavesThroughTheMerge(): void
    {
        $answer = $this->call(CloudPolicy::S3, 'PATCH', self::QUICK_SETUP, ['cid' => 'local'], [], [
            'siteName' => 'Wizard site',
            'language' => 'en',
            'config' => [
                'login' => ['queloraSession' => true, 'jwtSecret' => 'wizard'],
                'entityConfig' => ['selector' => 'article', 'interactionPlacement' => ['deterministic' => true]],
                'cors' => ['origins' => ['https://wizard.example.test']],
            ],
        ]);

        self::assertSame(200, $answer->status);
        self::assertSame([], $this->cloud->requestsTo('/quick-setup'), "The cloud's own quick setup is not called.");
        $saved = $this->cloud->admin->config;
        self::assertSame('Wizard site', $this->cloud->admin->description);
        self::assertSame(['en', false, ''], [
            $saved['language']['default'],
            $saved['language']['enabled'],
            $saved['language']['provider'],
        ], 'Only the default language changes.');
        self::assertTrue($saved['entityConfig']['interactionPlacement']['deterministic']);
        self::assertSame(MockCloudAdmin::JWT_SECRET, $saved['login']['jwtSecret']);
        self::assertFalse($saved['login']['queloraSession']);
        self::assertSame(MockCloud::PROVIDER_KEY, $saved['moderation']['apiKey']);
        self::assertTrue($this->site->setupDone);
        $body = self::json($answer);
        self::assertSame(['success', 'client'], array_keys($body));
        self::assertSame(['cid', 'description', 'siteUrl', 'config'], array_keys($body['client']));
        self::assertSame('********', $body['client']['config']['moderation']['apiKey']);
    }

    public function testQuickSetupRefusesAnotherClient(): void
    {
        $answer = $this->call(CloudPolicy::S3, 'PATCH', self::QUICK_SETUP, ['cid' => 'QU-OTHER000-XXXXX'], [], []);

        self::assertSame([403, ['success' => false, 'error' => 'Access denied to this client.']], [
            $answer->status,
            $answer->body,
        ]);
        self::assertSame([], $this->cloud->requests);
    }

    public function testTheProviderTestsGetTheStoredKeys(): void
    {
        $moderation = $this->call(CloudPolicy::S4, 'POST', '/client/moderation', [], [], [
            'cid' => 'local',
            'text' => 'Hello',
            'config' => ['enabled' => true, 'provider' => 'OpenAI', 'apiKey' => '********'],
        ]);
        $sent = $this->lastRequest()['body'];
        $toxicity = $this->call(CloudPolicy::S5, 'POST', self::TOXICITY, ['cid' => 'new_client'], [], [
            'text' => 'Hello',
            'toxicityConfig' => ['provider' => 'Perspective', 'providerDetails' => [
                'Perspective' => ['apiKey' => '********'],
                'Detoxifi' => ['apiKey' => '********'],
            ]],
        ]);
        $request = $this->lastRequest();

        self::assertSame(MockCloud::CID, $sent['cid']);
        self::assertSame(MockCloud::PROVIDER_KEY, $sent['config']['apiKey']);
        self::assertSame(
            ['success' => true, 'isApproved' => false, 'reason' => 'Comment Rejected.'],
            $moderation->body
        );
        self::assertSame('/client/' . MockCloud::CID . '/test-toxicity', $request['path']);
        self::assertSame(
            ['Perspective' => ['apiKey' => MockCloudAdmin::TOXICITY_KEY], 'Detoxifi' => ['apiKey' => '']],
            $request['body']['toxicityConfig']['providerDetails']
        );
        self::assertSame(200, $toxicity->status);
    }

    public function testTheCloudsKeyIsNotSentToANewUrl(): void
    {
        // Finding S-12: the mask stands for the cloud's stored key only with the URL it was saved with.
        $config = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0]['config'];
        $config['toxicity']['providerDetails']['Perspective']['url'] = 'https://elsewhere.example.test/analyze';
        $retype = ['success' => false, 'error' => 'Enter the API key again to use it with a new URL.'];

        $save = $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => 'Site',
            'config' => $config,
        ]);
        $test = $this->call(CloudPolicy::S5, 'POST', self::TOXICITY, ['cid' => 'local'], [], [
            'text' => 'Hello',
            'toxicityConfig' => $config['toxicity'],
        ]);

        self::assertSame([400, $retype], [$save->status, $save->body]);
        self::assertSame([400, $retype], [$test->status, $test->body]);
        foreach ($this->cloud->requests as $request) {
            self::assertNotSame('PUT', $request['method'], 'Nothing is saved.');
            self::assertStringNotContainsString('test-toxicity', $request['url'], 'The cloud is not asked.');
        }
    }

    public function testTheFormAndTheCloudAgreeOnEveryModuleAfterASave(): void
    {
        $before = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0];

        $this->call(CloudPolicy::S2, 'PUT', '/client/update-cid', [], [], [
            'cid' => 'local',
            'description' => $before['description'],
            'config' => $before['config'],
            'postConfig' => $before['postConfig'],
        ]);
        $after = self::json($this->call(CloudPolicy::S1, 'GET', '/user/clients'))['clients'][0];

        self::assertSame($before['config'], $after['config'], 'Saving what was shown changes nothing it shows.');
        self::assertSame($before['postConfig'], $after['postConfig']);
    }
}
