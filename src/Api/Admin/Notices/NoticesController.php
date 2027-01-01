<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Notices;

use Closure;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Admin\Notices\WhatsNew;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The app shell's notice slot (task 5.9): the routes of any user of the admin app (`moderate_comments`), answered by
 * WordPress in every mode (policy local):
 *
 * - `GET /whats-new`: `{"success": true, "version", "releases": [{"version", "items": [text, …]}, …]}`, the newest
 *   releases of the bundled changelog (WhatsNew, decision D102). Reads the plugin's own `readme.txt`; calls nothing.
 * - `POST /notices/dismiss` `{"notice": "cloud-promotion"|"whats-new"|"review"}`: dismisses it for the current
 *   user (UserNotices), and answers what the user has dismissed and seen; 400 `invalid_notice`.
 */
final class NoticesController extends AdminController
{
    /** @var Closure(): int */
    private Closure $userId;

    /**
     * @param UserNotices    $notices  The users' dismissals.
     * @param WhatsNew       $whatsNew The bundled changelog.
     * @param string         $version  The running plugin version.
     * @param Closure(): int $userId   The current user.
     */
    public function __construct(
        private UserNotices $notices,
        private WhatsNew $whatsNew,
        private string $version,
        Closure $userId
    ) {
        $this->userId = $userId;
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/whats-new',
                AdminCapability::CONTENT,
                fn (): WP_REST_Response => $this->json([
                    'success' => true,
                    'version' => $this->version,
                    'releases' => $this->whatsNew->releases(),
                ]),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/notices/dismiss',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->dismiss($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function dismiss(WP_REST_Request $request): WP_REST_Response
    {
        $notice = Input::body($request)['notice'] ?? null;
        $user = ($this->userId)();
        if (!is_string($notice) || !$this->notices->dismiss($user, $notice)) {
            return new WP_REST_Response(
                [
                    'success' => false,
                    'code' => 'invalid_notice',
                    'error' => 'The notice is cloud-promotion, whats-new or review.',
                ],
                400
            );
        }

        return $this->json(['success' => true] + $this->notices->forUser($user));
    }
}
