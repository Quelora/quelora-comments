<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Domain\Moderation\MemberBans;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A moderator bans a member or lifts the ban (specs/admin-api.md M5 `PATCH /client/users/:author/ban`, M6
 * `.../unban`; `moderate_comments`, decision D47), from the reports screen, the post comments view (decision D51)
 * and the users screen. MemberBans applies decision D27: a banned member writes nothing more; what they wrote stays.
 *
 * Checks: the `cid` first (§0.3: a missing one names the site, where the original answered 400 `Client ID
 * required`; another site's answers 403 `Access denied`), then the profile by its `author` id (404 `Profile not
 * found`). The answer carries the profile in the users list's projection (ProfileRow), not the whole document.
 */
final class ProfileBanController extends AdminController
{
    /**
     * @param ProfileRepository $profiles Profiles.
     * @param MemberBans        $bans     Ban and unban.
     */
    public function __construct(private ProfileRepository $profiles, private MemberBans $bans)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'PATCH',
                '/client/users/(?P<author>[^/]+)/ban',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->change($request, true),
                cloud: CloudPolicy::M5
            ),
            new AdminRoute(
                'PATCH',
                '/client/users/(?P<author>[^/]+)/unban',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->change($request, false),
                cloud: CloudPolicy::M6
            ),
        ];
    }

    /**
     * M5 (`$banned` true) and M6.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function change(WP_REST_Request $request, bool $banned): WP_REST_Response
    {
        if (!AdminCid::accepts($request->get_query_params()['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $author = Input::path($request, 'author');
        $profile = '' === $author ? null : $this->profiles->findByAuthor($author);
        if (null === $profile) {
            return $this->error(404, 'Profile not found');
        }
        try {
            $stored = $banned ? $this->bans->ban($profile) : $this->bans->unban($profile);
        } catch (RowNotFound) {
            return $this->error(404, 'Profile not found');
        }

        return $this->json([
            'success' => true,
            'message' => $banned ? 'User banned' : 'User unbanned',
            'data' => ProfileRow::of($stored),
        ]);
    }
}
