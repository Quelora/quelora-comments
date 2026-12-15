<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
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
 * A moderator clears a member's social accounts (decision D145, plan specs/social-accounts.md §6.3):
 * `DELETE /client/users/{author}/social-links` (`moderate_comments`, decision D47), from the users screen.
 *
 * Checks as M5: the `cid` first (a missing one names the site, another site's answers 403 `Access denied`), then the
 * profile by its `author` id (404 `Profile not found`). Clearing removes every account and WhatsApp's audience; it
 * does not ban, notify or log. The route is local (CloudPolicy::LOCAL): the accounts are the site's own user options,
 * which Quelora Cloud never reads; the admin app hides the action in cloud mode, where the profiles are the cloud's.
 */
final class ProfileSocialLinksController extends AdminController
{
    /**
     * @param ProfileRepository  $profiles Profiles.
     * @param SocialAccountStore $social   Members' social accounts.
     */
    public function __construct(private ProfileRepository $profiles, private SocialAccountStore $social)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'DELETE',
                '/client/users/(?P<author>[^/]+)/social-links',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->clear($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * Clears the accounts (idempotent).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function clear(WP_REST_Request $request): WP_REST_Response
    {
        if (!AdminCid::accepts($request->get_query_params()['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $author = Input::path($request, 'author');
        $profile = '' === $author ? null : $this->profiles->findByAuthor($author);
        if (null === $profile) {
            return $this->error(404, 'Profile not found');
        }
        if (null !== $profile->wpUserId) {
            $this->social->clear($profile->wpUserId);
        }

        return $this->json(['success' => true, 'message' => 'Profile links cleared']);
    }
}
