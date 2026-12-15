<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Site;

use Closure;
use Quelora\Comments\Infrastructure\Http\Access\AccessSettings;
use Quelora\Comments\Infrastructure\Http\Access\BlockEntry;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\Access\InvalidBlockEntry;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimits;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Settings → Access protection (task 6.9, decision D140): the read limits and the block list of the public API.
 * Only `manage_options` users, in every mode (policy local: the site's own options).
 *
 * - `GET /settings/access`: the state below.
 * - `PUT /settings/access/read-limits` `{"perMinute": int, "perHour": int}`: 0 or 10 to 1,000,000 each; 400
 *   `invalid_value` otherwise.
 * - `POST /settings/access/block-list` `{"value": "203.0.113.0/24", "note": "…"}`: adds an entry (BlockList::add());
 *   400 `invalid_address`, `duplicate` or `list_full` with the reason's text.
 * - `DELETE /settings/access/block-list?value=…`: removes it; 404 `not_found` when it is not listed.
 *
 * Every success answers the state: `{"success": true, "readLimits": {…}, "defaults": {…}, "blockList": [{"value",
 * "note", "addedAt"}], "counting": "object-cache" | "apcu" | "database", "yourAddress": "…"}`, plus `entry` after
 * an addition. `yourAddress` is the address the public API sees for this administrator, so the screen can warn
 * before it is blocked.
 */
final class AccessController extends AdminController
{
    /** @var Closure(): string */
    private Closure $counting;

    /** @var Closure(): string */
    private Closure $clientIp;

    /**
     * @param AccessSettings    $settings  The option.
     * @param BlockList         $blockList The block list service.
     * @param Closure(): string $counting  Where the read counts live (ReadLimiter::mode()).
     * @param Closure(): string $clientIp  The current client address as the public API sees it (ClientIp::current).
     */
    public function __construct(
        private AccessSettings $settings,
        private BlockList $blockList,
        Closure $counting,
        Closure $clientIp
    ) {
        $this->counting = $counting;
        $this->clientIp = $clientIp;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/settings/access',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->state(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                '/settings/access/read-limits',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->saveLimits($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/settings/access/block-list',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->block($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                '/settings/access/block-list',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->unblock($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function saveLimits(WP_REST_Request $request): WP_REST_Response
    {
        $limits = ReadLimits::fromArray(Input::body($request));
        if (null === $limits) {
            return self::refusal(400, 'invalid_value', sprintf(
                'perMinute and perHour must be 0 (no limit) or whole numbers from %1$d to %2$d.',
                ReadLimits::MINIMUM,
                ReadLimits::MAXIMUM
            ));
        }
        $this->settings->saveReadLimits($limits);

        return $this->state();
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function block(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $value = is_string($body['value'] ?? null) ? $body['value'] : '';
        $note = is_string($body['note'] ?? null) ? sanitize_text_field($body['note']) : '';
        try {
            $entry = $this->blockList->add($value, $note);
        } catch (InvalidBlockEntry $refused) {
            return self::refusal(400, $refused->reason, $refused->getMessage());
        }

        return $this->state(['entry' => self::entry($entry)]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function unblock(WP_REST_Request $request): WP_REST_Response
    {
        if (!$this->blockList->remove(Input::query($request, 'value') ?? '')) {
            return self::refusal(404, 'not_found', 'This address or range is not on the block list.');
        }

        return $this->state();
    }

    /**
     * The state every success answers.
     *
     * @param array<string, mixed> $extra Fields added to it.
     */
    private function state(array $extra = []): WP_REST_Response
    {
        return $this->json([
            'success' => true,
            'readLimits' => $this->settings->readLimits()->toArray(),
            'defaults' => ReadLimits::defaults()->toArray(),
            'blockList' => array_map([self::class, 'entry'], $this->blockList->entries()),
            'counting' => ($this->counting)(),
            'yourAddress' => ($this->clientIp)(),
        ] + $extra);
    }

    /**
     * @return array{value: string, note: string, addedAt: string|null}
     */
    private static function entry(BlockEntry $entry): array
    {
        return [
            'value' => $entry->value,
            'note' => $entry->note,
            'addedAt' => $entry->added > 0 ? gmdate('Y-m-d\TH:i:s\Z', $entry->added) : null,
        ];
    }

    private static function refusal(int $status, string $code, string $error): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $error], $status);
    }
}
