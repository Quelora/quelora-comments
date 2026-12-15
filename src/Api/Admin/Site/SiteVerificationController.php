<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Site;

use Closure;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The site verification card of the Cloud tab (decision D156): the token the Quelora portal shows to the owner of a
 * site it adopts, pasted here so the site publishes it (SiteVerificationProof). `manage_options` and the REST nonce,
 * in every mode, with or without a connection; nothing is sent to the cloud (policy local).
 *
 * - `GET /settings/site-verification`: `{"success": true, "siteVerification": {...}}`: SiteVerification::describe()
 *   (`status` `none`, `pasted` or `relayed`, the token served and its expiry, each live token) and `fileUrl` and
 *   `pageUrl`, the two addresses where the portal reads the proof.
 * - `PUT /settings/site-verification` `{"token"}`: stores the pasted token (surrounding white space dropped), served
 *   for 30 days; 400 `invalid_token` unless it matches `^[A-Za-z0-9_-]{22,64}$`. Answers as GET.
 * - `DELETE /settings/site-verification`: removes the pasted token; a token the cloud relays stays. Answers as GET.
 */
final class SiteVerificationController extends AdminController
{
    private const PATH = '/settings/site-verification';

    /** @var Closure(): string */
    private Closure $fileUrl;

    /** @var Closure(): string */
    private Closure $pageUrl;

    /**
     * @param SiteVerification  $verification The tokens.
     * @param Closure(): string $fileUrl      The address of the proof file.
     * @param Closure(): string $pageUrl      The address of the front page, which carries the meta tag.
     */
    public function __construct(private SiteVerification $verification, Closure $fileUrl, Closure $pageUrl)
    {
        $this->fileUrl = $fileUrl;
        $this->pageUrl = $pageUrl;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->current(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PUT',
                self::PATH,
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->paste($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                self::PATH,
                AdminCapability::SETTINGS,
                fn (): WP_REST_Response => $this->remove(),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function paste(WP_REST_Request $request): WP_REST_Response
    {
        $token = Input::body($request)['token'] ?? null;
        $token = is_string($token) ? trim($token) : null;
        if (!SiteVerification::isToken($token)) {
            return new WP_REST_Response(
                [
                    'success' => false,
                    'code' => 'invalid_token',
                    'error' => 'The token is 22 to 64 letters, digits, "-" or "_", as the Quelora portal shows it.',
                ],
                400
            );
        }
        $this->verification->paste((string) $token);

        return $this->current();
    }

    private function remove(): WP_REST_Response
    {
        $this->verification->removePasted();

        return $this->current();
    }

    private function current(): WP_REST_Response
    {
        return $this->json([
            'success' => true,
            'siteVerification' => $this->verification->describe() + [
                'fileUrl' => ($this->fileUrl)(),
                'pageUrl' => ($this->pageUrl)(),
            ],
        ]);
    }
}
