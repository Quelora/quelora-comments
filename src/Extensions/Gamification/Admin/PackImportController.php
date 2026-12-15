<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Extensions\Gamification\Packs\PackImport;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Extensions\Gamification\Packs\PackRefused;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Pack import (specs/gamification.md §6.13, §7), `manage_options`, while the extension is on and the site local:
 *
 * - `GET /gamification/shop/import`: `{"success": true, "import": <the current import or null>, "packs": […]}`,
 *   the packs imported with a `pack` block (§7.1).
 * - `POST /gamification/shop/import`, the pack as the multipart field `pack` (the cloud's route; within the host's
 *   upload limit): `202 {"success": true, "importId", "status": "queued", "import"}`.
 * - `POST /gamification/shop/import/uploads` `{"size", "name"}`: starts an upload in slices, `201 {"success": true,
 *   "import"}` (its `maxChunk` is the largest slice the site takes).
 * - `POST /gamification/shop/import/uploads/chunk?offset=N`, the slice as the raw body: `{"success": true,
 *   "received", "size"}`; a wrong offset answers `409` with `received`.
 * - `POST /gamification/shop/import/uploads/complete`: `202`, queued as above; `400 upload_incomplete`.
 * - `POST /gamification/shop/import/url` `{"url": "https://…"}`: `202`, queued as above.
 * - `POST /gamification/shop/import/confirm`: accepts the shop items a pack in `review` overwrites (the import's
 *   `overwrites`, `overwriteCount`); `202`, queued as above; `409 not_in_review`.
 * - `DELETE /gamification/shop/import`: forgets an upload, a pack in review or a finished import's report.
 *
 * Refusals are `{"success": false, "code", "message", "error"}` (the admin API's shape plus the reason, which the
 * screen translates). No answer names a folder or a full address.
 */
final class PackImportController extends AdminController
{
    public const PATH = '/gamification/shop/import';

    /** HTTP status of each refusal; others are 409. */
    private const STATUS = [
        PackRefused::INVALID_SIZE => 400,
        PackRefused::INVALID_URL => 400,
        PackRefused::NO_FILE => 400,
        PackRefused::UPLOAD_INCOMPLETE => 400,
        PackRefused::PACK_TOO_LARGE => 413,
        PackRefused::CHUNK_TOO_LARGE => 413,
        PackRefused::NO_IMPORT => 404,
        PackRefused::STORAGE => 500,
    ];

    /** @var Closure(): PackImport */
    private Closure $import;

    /**
     * @param Closure(): PackImport $import   The import, built when a route answers.
     * @param bool                  $uploaded Whether a multipart pack must be one PHP received (the tests' is not).
     */
    public function __construct(Closure $import, private OptionStore $options, private bool $uploaded = true)
    {
        $this->import = $import;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute('GET', self::PATH, AdminCapability::SETTINGS, fn (): WP_REST_Response => $this->show()),
            new AdminRoute(
                'POST',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->multipart($request)
            ),
            new AdminRoute(
                'DELETE',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->attempt(function (): WP_REST_Response {
                    ($this->import)()->cancel();

                    return $this->show();
                })
            ),
            new AdminRoute(
                'POST',
                self::PATH . '/uploads',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->begin($request)
            ),
            new AdminRoute(
                'POST',
                self::PATH . '/uploads/chunk',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->chunk($request)
            ),
            new AdminRoute(
                'POST',
                self::PATH . '/uploads/complete',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->attempt(
                    fn (): WP_REST_Response => $this->queued(($this->import)()->complete()->id)
                )
            ),
            new AdminRoute(
                'POST',
                self::PATH . '/confirm',
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->attempt(
                    fn (): WP_REST_Response => $this->queued(($this->import)()->confirm()->id)
                )
            ),
            new AdminRoute(
                'POST',
                self::PATH . '/url',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->url($request)
            ),
        ];
    }

    private function show(int $status = 200): WP_REST_Response
    {
        try {
            $import = ($this->import)()->describe();
        } catch (DatabaseError) {
            return $this->error(500, 'The import state cannot be read');
        }

        return $this->json(['success' => true, 'import' => $import, 'packs' => $this->packs()], $status);
    }

    /**
     * The answer of a queued import.
     */
    private function queued(string $id): WP_REST_Response
    {
        $import = ($this->import)()->describe();

        return $this->json([
            'success' => true,
            'importId' => $id,
            'status' => $import['status'] ?? 'queued',
            'import' => $import,
        ], 202);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function multipart(WP_REST_Request $request): WP_REST_Response
    {
        $file = $request->get_file_params()['pack'] ?? null;
        if (!is_array($file)) {
            return $this->refusal(PackRefused::because(PackRefused::NO_FILE));
        }
        $entry = [];
        foreach ($file as $key => $value) {
            $entry[(string) $key] = $value;
        }

        return $this->attempt(
            fn (): WP_REST_Response => $this->queued(($this->import)()->upload($entry, $this->uploaded)->id)
        );
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function begin(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $size = $body['size'] ?? null;
        if (!is_int($size)) {
            return $this->refusal(PackRefused::because(PackRefused::INVALID_SIZE));
        }
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';

        return $this->attempt(function () use ($size, $name): WP_REST_Response {
            ($this->import)()->begin($size, $name);

            return $this->show(201);
        });
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function chunk(WP_REST_Request $request): WP_REST_Response
    {
        $offset = Input::query($request, 'offset');
        if (null === $offset || 1 !== preg_match('/^\d{1,10}$/D', $offset)) {
            return $this->refusal(PackRefused::because(PackRefused::INVALID_OFFSET));
        }

        return $this->attempt(function () use ($offset, $request): WP_REST_Response {
            $run = ($this->import)()->append((int) $offset, $request->get_body());

            // Only what the next slice needs: the whole state is one GET away.
            return $this->json(['success' => true, 'received' => $run->received, 'size' => $run->size]);
        });
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function url(WP_REST_Request $request): WP_REST_Response
    {
        $url = Input::body($request)['url'] ?? null;
        if (!is_string($url)) {
            return $this->refusal(PackRefused::because(PackRefused::INVALID_URL));
        }

        return $this->attempt(
            fn (): WP_REST_Response => $this->queued(($this->import)()->fromUrl($url)->id)
        );
    }

    /**
     * Runs an action and answers it, or its refusal.
     *
     * @param Closure(): WP_REST_Response $action
     */
    private function attempt(Closure $action): WP_REST_Response
    {
        try {
            return $action();
        } catch (PackRefused $refused) {
            return $this->refusal($refused);
        } catch (DatabaseError | UnknownJobType) {
            return $this->error(500, 'The import cannot be queued');
        }
    }

    private function refusal(PackRefused $refused): WP_REST_Response
    {
        $message = $refused->getMessage();
        $body = ['success' => false, 'code' => $refused->reason, 'message' => $message, 'error' => $message];
        if (PackRefused::INVALID_OFFSET === $refused->reason) {
            try {
                $body['received'] = (int) (($this->import)()->describe()['received'] ?? 0);
            } catch (DatabaseError) {
                $body['received'] = 0;
            }
        }

        return new WP_REST_Response($body, self::STATUS[$refused->reason] ?? 409);
    }

    /**
     * The packs imported with a `pack` block, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function packs(): array
    {
        $packs = $this->options->get(PackImportJob::PACKS_OPTION, []);
        $list = [];
        foreach (is_array($packs) ? $packs : [] as $pack) {
            if (is_array($pack)) {
                $list[] = $pack;
            }
        }
        usort($list, static fn (array $a, array $b): int => ($b['importedAt'] ?? 0) <=> ($a['importedAt'] ?? 0));

        return $list;
    }
}
