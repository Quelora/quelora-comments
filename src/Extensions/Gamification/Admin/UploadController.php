<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Closure;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Image uploads of the shop and the levels (specs/gamification.md §6.12): `POST /gamification/upload/asset` and
 * `POST /gamification/upload/thumb` (the cloud's dashboard calls the second, which the cloud never had, G29), with the
 * file in the multipart field `media`. The image goes to the extension's asset folder (AssetFolder, which decides by
 * the file's bytes) and the answer names its path, which an item or a level then stores.
 */
final class UploadController extends AdminController
{
    public const ASSET = '/gamification/upload/asset';

    public const THUMB = '/gamification/upload/thumb';

    /** @var Closure(string): void */
    private Closure $report;

    /**
     * @param Closure(string): void $report Receives a line about a file that could not be stored.
     */
    public function __construct(private AssetFolder $assets, Closure $report)
    {
        $this->report = $report;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        $upload = /** @param WP_REST_Request<array<string, mixed>> $request */
            fn (WP_REST_Request $request): WP_REST_Response => $this->upload($request);

        return [
            new AdminRoute('POST', self::ASSET, AdminCapability::SETTINGS, $upload),
            new AdminRoute('POST', self::THUMB, AdminCapability::SETTINGS, $upload),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function upload(WP_REST_Request $request): WP_REST_Response
    {
        $file = $request->get_file_params()['media'] ?? null;
        if (null === $file) {
            return (new Invalid('No file'))->response();
        }
        $entry = [];
        foreach ($file as $key => $value) {
            $entry[(string) $key] = $value;
        }
        // Several files under one name (`media[]`) have lists as tmp_name: refused as not an image.
        $refusal = $this->assets->refusal($entry);
        if (null !== $refusal) {
            return (new Invalid($refusal))->response();
        }
        try {
            $path = $this->assets->store($entry);
        } catch (RuntimeException $failure) {
            ($this->report)(sprintf('Quelora Comments: gamification image not stored (%s)', $failure->getMessage()));

            return $this->error(500, 'The image could not be stored');
        }

        return $this->json(['success' => true, 'mediaUrl' => $path, 'mediaType' => 'image']);
    }
}
