<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Sync\CloudSyncApi;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The cloud routes of the sync (specs/cloud-mode.md §7): their paths, bodies and the site key, against the mock
 * cloud's shapes.
 */
final class CloudSyncApiTest extends CloudSyncTestCase
{
    public function testPostsGoToTheNodesBatchUpsertKeyedByTheirEntity(): void
    {
        $item = [
            'nodeId' => 'post-7',
            'title' => 'Seven',
            'description' => 'Excerpt',
            'link' => 'https://site.example.test/seven',
            'tags' => ['a'],
            'categories' => ['b'],
            'language' => 'en_US',
        ];

        (new CloudSyncApi($this->client()))->upsertPosts([$item]);

        self::assertSame(['POST /client/' . MockCloud::CID . '/v1/nodes/batch-upsert'], $this->calls());
        self::assertSame(['items' => [$item]], $this->body(0));
        $entity = substr(hash('sha256', 'post-7'), 0, 24);
        self::assertSame('Seven', $this->cloud->nodes[$entity]['title'] ?? null, 'The cloud hashes as the plugin.');
        self::assertStringStartsWith('Bearer ', $this->cloud->requests[0]['headers']['Authorization']);
        self::assertSame(MockCloud::CID, $this->cloud->requests[0]['headers']['X-Client-Id']);
    }

    public function testProfilesGoToTheProfilesBatchUpsert(): void
    {
        $item = ['author' => str_repeat('b', 64), 'given_name' => 'Ana', 'email' => 'ana@example.test'];

        $api = new CloudSyncApi($this->client());
        $api->upsertProfiles([$item]);

        self::assertSame(MockCloud::CID, $api->cid());
        self::assertSame(['POST /client/' . MockCloud::CID . '/v1/profiles/batch-upsert'], $this->calls());
        self::assertSame(['items' => [$item]], $this->body(0));
    }

    public function testTrashAndRestoreNameTheCidAndTheEntity(): void
    {
        $api = new CloudSyncApi($this->client());
        $api->upsertPosts([['nodeId' => 'post-8', 'title' => 'Eight']]);
        $entity = substr(hash('sha256', 'post-8'), 0, 24);

        self::assertTrue($api->setPostTrashed($entity, true));
        self::assertSame('trash', $this->cloud->nodes[$entity]['status']);
        self::assertTrue($api->setPostTrashed($entity, false));
        self::assertSame('active', $this->cloud->nodes[$entity]['status']);

        self::assertSame('PATCH /client/trash', $this->calls()[1]);
        self::assertSame(['cid' => MockCloud::CID, 'entity' => $entity], $this->body(1));
        self::assertSame('PATCH /client/restore', $this->calls()[2]);
    }

    public function testAPostNotInTheStateTheCallChangesIsDone(): void
    {
        $api = new CloudSyncApi($this->client());
        $api->upsertPosts([['nodeId' => 'post-9']]);
        $entity = substr(hash('sha256', 'post-9'), 0, 24);

        self::assertFalse($api->setPostTrashed($entity, false), 'Not in the trash: 404.');
        self::assertTrue($api->setPostTrashed($entity, true));
        self::assertFalse($api->setPostTrashed($entity, true), 'Already in the trash: 404.');
    }

    public function testTheEraseRouteIsAGapOfTheCloud(): void
    {
        try {
            (new CloudSyncApi($this->client()))->eraseProfile(str_repeat('c', 64), 'anonymize', 1);
            self::fail('The cloud has no erase route (C6).');
        } catch (CloudFailure $failure) {
            self::assertSame(CloudFailure::REFUSED, $failure->kind);
            self::assertSame(404, $failure->status);
        }
    }

    public function testTheEraseFollowsTheC6Contract(): void
    {
        $this->cloud->withProfileErase()->erasePages = 2;
        $author = str_repeat('d', 64);
        $api = new CloudSyncApi($this->client());

        self::assertFalse($api->eraseProfile($author, 'anonymize', 1));
        self::assertTrue($api->eraseProfile($author, 'anonymize', 2));

        self::assertSame('POST /client/' . MockCloud::CID . '/v1/profiles/' . $author . '/erase', $this->calls()[0]);
        self::assertSame(['mode' => 'anonymize', 'page' => 1], $this->body(0));
        self::assertSame('anonymize', $this->cloud->erased[$author]);
    }

    public function testTheExportFollowsTheC6Contract(): void
    {
        $this->cloud->withProfileErase();
        $author = str_repeat('e', 64);
        $item = [
            'group_id' => 'g',
            'group_label' => 'G',
            'item_id' => 'i',
            'data' => [['name' => 'n', 'value' => 'v']],
        ];
        $this->cloud->exports[$author] = [$item];

        $answer = (new CloudSyncApi($this->client()))->exportPage($author, 1);

        self::assertSame([$item], $answer['data'] ?? null);
        self::assertTrue($answer['done'] ?? null);
        self::assertSame('POST /client/' . MockCloud::CID . '/v1/profiles/' . $author . '/export', $this->calls()[0]);
        self::assertSame(['page' => 1], $this->body(0));
    }

    public function testTheThreadIsReadAnonymouslyWithinItsBudget(): void
    {
        $entity = substr(hash('sha256', 'post-8'), 0, 24);
        $this->cloud->nodes[$entity] = ['status' => 'active'];
        $api = new CloudSyncApi($this->client());

        $body = $api->thread($entity, 1.5);

        self::assertSame(0, $body['comments']['total'] ?? null, 'The compressed body, expanded.');
        $request = $this->cloud->requests[0];
        self::assertSame(MockCloud::PUBLIC_API . '/posts/' . $entity . '/thread?sort=newest', $request['url']);
        self::assertSame(1.5, $request['timeout']);
        self::assertSame(MockCloud::CID, array_change_key_case($request['headers'])['x-client-id'] ?? null);
        self::assertArrayNotHasKey('authorization', array_change_key_case($request['headers']));
        self::assertNull($api->thread(str_repeat('0', 24), 1.5), 'A post the cloud does not serve: 404.');
    }

    public function testAThreadOutageIsTemporaryAndOtherRefusalsAreNot(): void
    {
        $entity = substr(hash('sha256', 'post-9'), 0, 24);
        $path = '/posts/' . $entity . '/thread';
        $api = new CloudSyncApi($this->client());
        $answers = [
            '503 {}' => CloudFailure::UNAVAILABLE,
            '429 {}' => CloudFailure::UNAVAILABLE,
            '400 {}' => CloudFailure::REFUSED,
        ];
        foreach ($answers as $answer => $kind) {
            $this->cloud->publicOutage[$path] = $answer;
            try {
                $api->thread($entity, 1.5);
                self::fail($answer . ' fails.');
            } catch (CloudFailure $failure) {
                self::assertSame($kind, $failure->kind, $answer);
            }
        }
    }

    public function testARevokedKeyIsAnAuthFailure(): void
    {
        $this->cloud->revokeKey();

        try {
            (new CloudSyncApi($this->client()))->upsertPosts([['nodeId' => 'post-1']]);
            self::fail('Refused.');
        } catch (CloudFailure $failure) {
            self::assertSame(CloudFailure::AUTH, $failure->kind);
            self::assertSame('site_key_revoked', $failure->cloudCode);
        }
    }
}
