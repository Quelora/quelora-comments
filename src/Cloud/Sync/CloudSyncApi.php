<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\ResponseExpander;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The cloud routes the sync jobs call (specs/cloud-mode.md §7), with the site key:
 *
 * - nodes and profiles batch-upsert (§7.1, scope `sync`), the shapes of the older plugin's sync;
 * - post trash and restore, P4 and P5 (C7, scope `admin`): `{"cid", "entity"}`; a 404 means the post is not in the
 *   state the call leaves (already trashed or restored, or never synced), which is what the caller wanted;
 * - profile export and erasure (C6, scope `sync`), the contract of §7.2: `{"page"}` and `{"mode", "page"}`, answered
 *   in WordPress's exporter and eraser formats with `done`;
 * - the public thread of a post (§6.2, anonymous, `X-Client-Id`), for the SEO snapshot.
 *
 * Every failure is a CloudFailure (a public thread refused with `tenant_suspended` too, kind SUSPENDED); the job queue
 * retries.
 */
final class CloudSyncApi
{
    /**
     * @param CloudClient $client The client of the saved connection.
     */
    public function __construct(private CloudClient $client)
    {
    }

    /**
     * The `cid` the calls are for.
     */
    public function cid(): string
    {
        return $this->client->connection()->cid;
    }

    /**
     * Creates or updates posts: `{"nodeId": "post-<id>", "title", "description", "link", "tags", "categories",
     * "language"}` each.
     *
     * @param list<array<string, mixed>> $items
     * @throws CloudFailure
     */
    public function upsertPosts(array $items): void
    {
        $this->client->dashboard('POST', $this->syncPath('/nodes/batch-upsert'), ['items' => $items]);
    }

    /**
     * Creates or updates profiles (C6): `{"author", "given_name", "family_name", "email", "picture", "locale"}` each,
     * an empty string or a null `picture` clearing the stored value (CloudProfiles).
     *
     * @param list<array<string, mixed>> $items
     * @throws CloudFailure
     */
    public function upsertProfiles(array $items): void
    {
        $this->client->dashboard('POST', $this->syncPath('/profiles/batch-upsert'), ['items' => $items]);
    }

    /**
     * Moves the post to the cloud's trash (P4), or restores it (P5). Returns false when the cloud has no post in the
     * state the call changes (a 404).
     *
     * @param string $entity The post's `entity`.
     * @param bool   $trash  True to trash, false to restore.
     * @throws CloudFailure
     */
    public function setPostTrashed(string $entity, bool $trash): bool
    {
        try {
            $this->client->dashboard(
                'PATCH',
                $trash ? '/client/trash' : '/client/restore',
                ['cid' => $this->cid(), 'entity' => $entity]
            );
        } catch (CloudFailure $failure) {
            if (CloudFailure::REFUSED === $failure->kind && 404 === $failure->status) {
                return false;
            }
            throw $failure;
        }

        return true;
    }

    /**
     * One page of a profile's erasure (C6); returns whether the erasure is complete.
     *
     * @param string $author The profile's `author`.
     * @param string $mode   `anonymize` (a deleted account, D87) or `erase` (a personal data erasure, D85).
     * @param int    $page   From 1.
     * @throws CloudFailure
     */
    public function eraseProfile(string $author, string $mode, int $page): bool
    {
        return false !== ($this->erasePage($author, $mode, $page)['done'] ?? true);
    }

    /**
     * One page of a profile's erasure (C6), the cloud's answer as it came: `{"success", "items_removed",
     * "items_retained", "messages", "done"}`.
     *
     * @param string $author The profile's `author`.
     * @param string $mode   `anonymize` (D87) or `erase` (D85).
     * @param int    $page   From 1.
     * @return array<mixed>
     * @throws CloudFailure
     */
    public function erasePage(string $author, string $mode, int $page): array
    {
        return $this->client->dashboard(
            'POST',
            $this->syncPath('/profiles/' . rawurlencode($author) . '/erase'),
            ['mode' => $mode, 'page' => $page]
        )->body;
    }

    /**
     * One page of a profile's personal data export (C6), the cloud's answer as it came: `{"success", "data", "done"}`,
     * `data` in WordPress's exporter item format.
     *
     * @param string $author The profile's `author`.
     * @param int    $page   From 1.
     * @return array<mixed>
     * @throws CloudFailure
     */
    public function exportPage(string $author, int $page): array
    {
        return $this->client->dashboard(
            'POST',
            $this->syncPath('/profiles/' . rawurlencode($author) . '/export'),
            ['page' => $page]
        )->body;
    }

    /**
     * The first page of a post's public thread, newest first, as a guest reads it (`GET /posts/{entity}/thread`);
     * null when the cloud serves no such post (a 404: never synced, or in the cloud's trash).
     *
     * @param string $entity  The post's `entity`.
     * @param float  $timeout Seconds.
     * @return array<mixed>|null
     * @throws CloudFailure When the cloud did not answer, or answered another error.
     */
    public function thread(string $entity, float $timeout): ?array
    {
        $response = $this->client->publicGet(
            '/posts/' . rawurlencode($entity) . '/thread',
            [],
            ['sort' => 'newest'],
            $timeout
        );
        $status = $response->status;
        if (404 === $status) {
            return null;
        }
        if (403 === $status && self::suspended($response->body)) {
            // Bridge contract v1 §4: the public API serves nothing of a suspended tenant.
            throw new CloudFailure(
                CloudFailure::SUSPENDED,
                'http_403',
                403,
                '',
                CloudFailure::TENANT_SUSPENDED_CODE
            );
        }
        if (!$response->successful()) {
            $retry = $response->header('Retry-After');
            throw new CloudFailure(
                429 === $status || $status >= 500 ? CloudFailure::UNAVAILABLE : CloudFailure::REFUSED,
                'http_' . $status,
                $status,
                '',
                null,
                null !== $retry && ctype_digit(trim($retry)) ? (int) trim($retry) : null
            );
        }
        $body = ResponseExpander::decode($response->body);
        if (null === $body) {
            throw new CloudFailure(CloudFailure::UNAVAILABLE, 'invalid_response', $status);
        }

        return $body;
    }

    /**
     * Whether a refusal's body says the tenant is suspended (`{"code": "tenant_suspended"}`).
     */
    private static function suspended(string $body): bool
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) && CloudFailure::TENANT_SUSPENDED_CODE === ($decoded['code'] ?? null);
    }

    /**
     * A path of the sync routes of this `cid`.
     */
    private function syncPath(string $path): string
    {
        return '/client/' . rawurlencode($this->cid()) . '/v1' . $path;
    }
}
