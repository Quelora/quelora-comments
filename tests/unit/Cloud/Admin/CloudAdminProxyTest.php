<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Admin;

use Quelora\Comments\Cloud\Admin\AdminCall;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\Admin\CloudErrors;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The content routes of the cloud adapter (specs/cloud-mode.md §3.1, §3.2, §3.5): what goes to the cloud and what
 * the admin app gets back, against the cloud's recorded shapes.
 */
final class CloudAdminProxyTest extends CloudAdminTestCase
{
    private const POSTS = '/client/posts';

    public function testAProxyRouteGoesOutWithTheSitesCidAndComesBackLocal(): void
    {
        $answer = $this->call(CloudPolicy::M1, 'GET', '/client/reports', [], ['page' => '2', 'cid' => 'local']);

        $request = $this->lastRequest();
        self::assertSame(['GET', '/client/reports'], [$request['method'], $request['path']]);
        self::assertSame(['page' => '2', 'cid' => MockCloud::CID], $request['query']);
        self::assertSame(200, $answer->status);
        self::assertStringNotContainsString(MockCloud::CID, (string) json_encode($answer->body));
        self::assertSame('local', self::json($answer)['data']['reports'][2]['post']['cid']);
    }

    public function testTheCidIsAddedWhenTheAppSendsNone(): void
    {
        foreach ([[], ['cid' => ''], ['cid' => 'all'], ['cid' => 'null']] as $query) {
            $this->call(CloudPolicy::T1, 'GET', '/stats/get', [], $query + ['dateFrom' => '2026-12-01']);

            self::assertSame(MockCloud::CID, $this->lastRequest()['query']['cid']);
        }
        self::assertSame(['local'], self::json($this->call(CloudPolicy::T1, 'GET', '/stats/get'))['cids']);
    }

    public function testAnotherCidIsRefusedLocallyWithTheRoutesAnswer(): void
    {
        $cases = [
            [CloudPolicy::M1, 'GET', '/client/reports', [], ['cid' => 'QU-OTHER000-XXXXX'], null,
                ['success' => false, 'error' => 'Access denied']],
            [CloudPolicy::M3, 'PATCH', '/client/comments/(?P<commentId>[^/]+)/hide', ['commentId' => 'a'],
                ['cid' => MockCloud::CID], [], ['success' => false, 'error' => 'CID mismatch']],
            [CloudPolicy::P4, 'PATCH', '/client/trash', [], [], ['cid' => 'QU-OTHER000-XXXXX', 'entity' => 'e'],
                ['success' => false, 'error' => 'Access denied', 'message' => 'Access denied']],
            [CloudPolicy::P2, 'GET', '/client/post/(?P<cid>[A-Za-z0-9_-]+)/(?P<entity>[^/]+)/?',
                ['cid' => 'QU-OTHER000-XXXXX', 'entity' => 'e'], [], null,
                ['success' => false, 'error' => 'Access denied']],
        ];
        foreach ($cases as [$policy, $method, $template, $params, $query, $body, $expected]) {
            $answer = $this->call($policy, $method, $template, $params, $query, $body);

            self::assertSame([403, $expected], [$answer->status, $answer->body], $policy);
        }
        self::assertSame([], $this->cloud->requests, 'Nothing is sent for a refused cid.');
    }

    public function testProxyCidRewritesTheBodyAndThePath(): void
    {
        $this->call(CloudPolicy::P5, 'PATCH', '/client/restore', [], [], ['cid' => 'local', 'entity' => 'f1']);
        self::assertSame(['cid' => MockCloud::CID, 'entity' => 'f1'], $this->lastRequest()['body']);
        $this->cloud->requests = [];

        $this->call(
            CloudPolicy::P2,
            'GET',
            '/client/post/(?P<cid>[A-Za-z0-9_-]+)/(?P<entity>[^/]+)/?',
            ['cid' => 'local', 'entity' => 'f1f1f1f1f1f1f1f1f1f1f1f1'],
            ['title' => 'A title']
        );
        $request = $this->request(0);
        self::assertSame('/client/post/' . MockCloud::CID . '/f1f1f1f1f1f1f1f1f1f1f1f1', $request['path']);
        self::assertSame(['title' => 'A title', 'cid' => MockCloud::CID], $request['query']);
    }

    public function testPathParametersAreEncoded(): void
    {
        $this->call(CloudPolicy::U2, 'GET', '/client/users/(?P<author>[^/]+)/stats', ['author' => 'a b/c']);

        self::assertStringEndsWith(
            '/client/users/a%20b%2Fc/stats?cid=' . MockCloud::CID,
            $this->cloud->requests[0]['url']
        );
    }

    public function testWordPressQueryParametersStayHome(): void
    {
        $this->call(CloudPolicy::U1, 'GET', '/client/users', [], [
            'rest_route' => '/x',
            '_wpnonce' => 'n',
            'page' => '1',
        ]);

        self::assertSame(['page' => '1', 'cid' => MockCloud::CID], $this->lastRequest()['query']);
    }

    public function testOnlyScalarQueryValuesGoOut(): void
    {
        $this->call(CloudPolicy::U1, 'GET', '/client/users', [], [
            'search' => ['$ne' => ''],
            'role' => ['a', 'b'],
            'page' => '2',
            'limit' => 10,
        ]);

        self::assertSame(['page' => '2', 'limit' => '10', 'cid' => MockCloud::CID], $this->lastRequest()['query']);
    }

    public function testThePostListGetsTheLocalAliases(): void
    {
        $answer = $this->call(CloudPolicy::P1, 'GET', self::POSTS, [], ['sort' => 'commentsCount', 'page' => '1']);

        self::assertSame('commentCount', $this->lastRequest()['query']['sort']);
        $posts = self::json($answer)['data']['posts'];
        self::assertNotSame([], $posts);
        foreach ($posts as $post) {
            self::assertIsInt($post['commentsCount']);
            self::assertArrayHasKey('deleted_at', $post);
            self::assertSame('local', $post['cid']);
        }
        self::assertSame('local', self::json($answer)['data']['pagination']['filters']['cid']);
    }

    public function testTheTrashSortsByTheTrashDate(): void
    {
        $answer = $this->call(CloudPolicy::P1, 'GET', self::POSTS, [], ['deleted' => 'true', 'sort' => 'deleted_at']);

        self::assertSame('deletion.movedToTrashAt', $this->lastRequest()['query']['sort']);
        $post = self::json($answer)['data']['posts'][0];
        self::assertSame($post['deletion']['movedToTrashAt'], $post['deleted_at']);
        self::assertNotNull($post['deleted_at']);
    }

    public function testThePostFormSeesTheEffectiveConfiguration(): void
    {
        $answer = $this->call(
            CloudPolicy::P2,
            'GET',
            '/client/post/(?P<cid>[A-Za-z0-9_-]+)/(?P<entity>[^/]+)/?',
            ['cid' => 'local', 'entity' => 'f1f1f1f1f1f1f1f1f1f1f1f1']
        );

        $data = self::json($answer)['data'];
        self::assertSame(200, $answer->status);
        // The post's own values (recorded) win; what the cloud did not send comes from the site's defaults.
        self::assertTrue($data['config']['interaction']['allow_likes']);
        self::assertSame('General', $data['config']['category'], 'A null category keeps the site value.');
        self::assertSame(200, $data['config']['limits']['comment_text']);
        self::assertTrue($data['config']['comments']['allowGif'], "The cloud's site defaults are the base.");
        self::assertFalse($data['config']['liveMode']['isLiveActive']);
        self::assertSame(0, $data['commentsCount']);
        self::assertSame('local', $data['cid']);
    }

    public function testThePostSaveForwardsOnlyTheWhitelistedFields(): void
    {
        $this->call(CloudPolicy::P3, 'PUT', '/client/upsert-post', [], [], [
            'cid' => 'local',
            'entity' => 'f1f1f1f1f1f1f1f1f1f1f1f1',
            'config' => ['visibility' => 'public'],
            'description' => 'Text',
            '_id' => 'f0',
            'likesCount' => 900,
            'deletion' => ['status' => 'trash'],
            'title' => 'Kept by the cloud',
        ]);

        self::assertSame(
            [
                'cid' => MockCloud::CID,
                'entity' => 'f1f1f1f1f1f1f1f1f1f1f1f1',
                'config' => ['visibility' => 'public'],
                'description' => 'Text',
            ],
            $this->lastRequest()['body']
        );
    }

    public function testProfilesAreReducedToTheLocalProjection(): void
    {
        $ban = self::json(
            $this->call(CloudPolicy::M5, 'PATCH', '/client/users/(?P<author>[^/]+)/ban', ['author' => 'x'])
        );
        $users = self::json($this->call(CloudPolicy::U1, 'GET', '/client/users'));

        foreach ([$ban['data'], $users['data']['users'][0]] as $profile) {
            foreach (['password', 'trust', 'geoHistory', 'blockedCount', 'isDeleted', '__v'] as $field) {
                self::assertArrayNotHasKey($field, $profile);
            }
            self::assertSame([], $profile['pushSubscriptions']);
            self::assertNull($profile['location']);
            self::assertSame('local', $profile['cid']);
            self::assertArrayNotHasKey('_id', $profile['settings']['privacy']);
        }
        self::assertTrue($ban['data']['isBanned']);
        self::assertSame('User banned', $ban['message']);
        self::assertArrayHasKey('pagination', $users['data']);
    }

    public function testAnUnknownPolicyIsRefused(): void
    {
        $answer = $this->call('Z9', 'GET', '/client/logs');

        self::assertSame([501, ['success' => false, 'error' => CloudAdminProxy::NOT_AVAILABLE]], [
            $answer->status,
            $answer->body,
        ]);
        self::assertSame([], $this->cloud->requests);
    }

    public function testARefusedKeyIsAGatewayError(): void
    {
        $connection = new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(str_repeat('B', 43))),
            Secret::of(MockCloud::WIDGET_SECRET)
        );

        $answer = $this->proxy($connection)->answer(new AdminCall(CloudPolicy::T1, 'GET', '/stats/get', [], [], null));

        self::assertSame(502, $answer->status);
        self::assertSame('quelora_cloud_auth', self::json($answer)['code']);
        self::assertSame(['status' => 502], self::json($answer)['data']);
    }

    public function testASuspendedTenantIsItsOwnErrorNotARefusedKey(): void
    {
        $this->cloud->suspended = true;

        $answer = $this->call(CloudPolicy::T1, 'GET', '/stats/get');

        self::assertSame(403, $answer->status);
        self::assertSame([
            'code' => 'quelora_cloud_suspended',
            'message' => CloudErrors::SUSPENDED_MESSAGE,
            'data' => ['status' => 403],
        ], self::json($answer));
        self::assertTrue((new CloudStatus($this->options))->tenantSuspended());
    }

    public function testAnAnsweredRouteRecordsTheTenantAsActiveAgain(): void
    {
        $status = new CloudStatus($this->options);
        $status->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 60);

        $answer = $this->call(CloudPolicy::T1, 'GET', '/stats/get');

        self::assertSame(200, $answer->status);
        self::assertFalse($status->tenantSuspended());
    }

    public function testAnAnsweredRouteLeavesAReadOnlyTenantReadOnly(): void
    {
        $this->cloud->readOnly = true;
        $status = new CloudStatus($this->options);
        $status->recordTenant(CloudStatus::TENANT_READ_ONLY, self::NOW - 60);

        $answer = $this->call(CloudPolicy::T1, 'GET', '/stats/get');

        self::assertSame(200, $answer->status, 'The admin and moderation routes stay open (contract v1 §7 item 18).');
        self::assertTrue($status->tenantReadOnly(), 'The answer says nothing of the plan (D154).');
    }

    public function testAReadOnlyRefusalIsItsOwnError(): void
    {
        $answer = CloudErrors::answer(new CloudFailure(
            CloudFailure::READ_ONLY,
            'http_403',
            403,
            'No plan',
            'tenant_read_only'
        ));

        self::assertSame(403, $answer->status);
        self::assertSame([
            'code' => 'quelora_cloud_read_only',
            'message' => CloudErrors::READ_ONLY_MESSAGE,
            'data' => ['status' => 403],
        ], self::json($answer));
    }

    public function testARefusalBeforeAnyCallLeavesTheTenantAsItWas(): void
    {
        $status = new CloudStatus($this->options);
        $status->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 60);

        $answer = $this->call(CloudPolicy::T1, 'GET', '/stats/get', [], ['cid' => 'QU-OTHER-SITE']);

        self::assertSame(403, $answer->status);
        self::assertSame([], $this->cloud->requests);
        self::assertTrue($status->tenantSuspended());
    }

    public function testTodaysCloudRefusesTheIntegrationToken(): void
    {
        $this->cloud = new MockCloud(self::NOW);
        $this->options->values['quelora_comments_cloud_dev'] = '{"allowIntegrationJwt":true}';
        $legacy = new CloudConnection(MockCloud::CID, MockCloud::DASHBOARD, MockCloud::PUBLIC_API, null, Secret::of(
            MockCloud::WIDGET_SECRET
        ));
        $call = new AdminCall(CloudPolicy::T1, 'GET', '/stats/get', [], [], null);

        $stopgap = $this->developmentProxy($legacy)->answer($call);
        $noKey = $this->proxy($legacy)->answer($call);

        // With the development stopgap, today's dashboard API answers 401 (no C1-min); without it, nothing is sent.
        self::assertSame([502, 'quelora_cloud_auth'], [$stopgap->status, self::json($stopgap)['code']]);
        self::assertSame([502, 'quelora_cloud_auth'], [$noKey->status, self::json($noKey)['code']]);
        self::assertCount(1, $this->cloud->requests);
    }

    public function testTheDevelopmentStopgapSignsWithTheWidgetSecret(): void
    {
        $this->cloud = (new MockCloud(self::NOW))->withIntegrationAdmin();
        $this->options->values['quelora_comments_cloud_dev'] = '{"allowIntegrationJwt":true}';
        $connection = new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            null,
            Secret::of(MockCloud::WIDGET_SECRET)
        );

        $answer = $this->developmentProxy($connection)->answer(
            new AdminCall(CloudPolicy::T1, 'GET', '/stats/get', [], [], null)
        );

        self::assertSame(200, $answer->status);
    }

    public function testAnOutageIsUnavailableWithTheCloudsRetryAfter(): void
    {
        $this->cloud->failWith(429, '{"success":false,"error":"Too many requests"}', ['Retry-After' => '30']);

        $answer = $this->call(CloudPolicy::T1, 'GET', '/stats/get');

        self::assertSame(503, $answer->status);
        self::assertSame('quelora_cloud_unavailable', self::json($answer)['code']);
        self::assertSame(['Retry-After' => '30'], $answer->headers);
    }

    public function testACloudRefusalKeepsItsStatusAndText(): void
    {
        $this->cloud->failWith(404, '{"message":"Post not found"}');
        $missing = $this->call(CloudPolicy::P4, 'PATCH', '/client/trash', [], [], ['cid' => 'local', 'entity' => 'f']);
        $this->cloud->failWith(404, '<!DOCTYPE html><pre>Cannot GET</pre>');
        $html = $this->call(CloudPolicy::T4, 'GET', '/stats/get/moderation-analytics');

        self::assertSame([404, ['success' => false, 'error' => 'Post not found']], [$missing->status, $missing->body]);
        self::assertSame([404, ['success' => false, 'error' => 'Quelora Cloud refused the request.']], [
            $html->status,
            $html->body,
        ]);
    }

    public function testWithoutAConnectionNothingIsCalled(): void
    {
        $answer = (new CloudAdminProxy(null, $this->site))->answer(
            new AdminCall(CloudPolicy::T1, 'GET', '/stats/get', [], [], null)
        );

        self::assertSame(502, $answer->status);
        self::assertSame([], $this->cloud->requests);
    }

    private function developmentProxy(CloudConnection $connection): CloudAdminProxy
    {
        $clients = new CloudClients(
            $this->cloud,
            new CloudSigner(
                static fn (): int => self::NOW,
                static fn (): string => 'https://site.example.test'
            ),
            new CloudStatus($this->options),
            new CloudDevOverrides($this->options, static fn (): string => 'local'),
            static fn (): float => (float) self::NOW
        );

        return new CloudAdminProxy($clients->of($connection), $this->site);
    }
}
