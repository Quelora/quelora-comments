<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

/**
 * What an admin route does in cloud mode (specs/cloud-mode.md §3.2): every route declares one (AdminRoute::$cloud),
 * and a route without one is refused in cloud mode (§3.1 item 2).
 *
 * The values are the route IDs of specs/admin-api.md §1, each of which has one row in the policy table (the cloud
 * adapter, `src/Cloud/Admin/`, does what its row says), or LOCAL for a route the local controller answers in both
 * modes (the jobs, D103, and the Cloud tab's own routes).
 */
final class CloudPolicy
{
    /** The local controller answers in both modes. */
    public const LOCAL = 'local';

    /** `GET /user/clients`: decrypt and mask. */
    public const S1 = 'S1';

    /** `PUT /client/update-cid`: read-merge-write. */
    public const S2 = 'S2';

    /** `PATCH /client/{cid}/quick-setup`: the local rules over the cloud client, saved as S2. */
    public const S3 = 'S3';

    /** `POST /client/moderation`: proxy-cid with the stored moderation key. */
    public const S4 = 'S4';

    /** `POST /client/{cid}/test-toxicity`: proxy-cid with the stored toxicity keys. */
    public const S5 = 'S5';

    /** `GET /client/posts`: proxy, rows normalized. */
    public const P1 = 'P1';

    /** `GET /client/post/{cid}/{entity}/`: edit-post, configuration overlaid on the site's. */
    public const P2 = 'P2';

    /** `PUT /client/upsert-post`: edit-post, body whitelist. */
    public const P3 = 'P3';

    /** `PATCH /client/trash`: proxy-cid. */
    public const P4 = 'P4';

    /** `PATCH /client/restore`: proxy-cid. */
    public const P5 = 'P5';

    /** `GET /client/posts/{postId}/`: proxy. */
    public const P6 = 'P6';

    /** `GET /client/reports`: proxy. */
    public const M1 = 'M1';

    /** `PATCH /client/reports/{reportId}/resolve`: proxy. */
    public const M2 = 'M2';

    /** `PATCH /client/comments/{commentId}/hide`: proxy. */
    public const M3 = 'M3';

    /** `PATCH /client/comments/{commentId}/unhide`: proxy. */
    public const M4 = 'M4';

    /** `PATCH /client/users/{author}/ban`: strip. */
    public const M5 = 'M5';

    /** `PATCH /client/users/{author}/unban`: strip. */
    public const M6 = 'M6';

    /** `GET /client/users`: strip. */
    public const U1 = 'U1';

    /** `GET /client/users/{author}/stats`: proxy. */
    public const U2 = 'U2';

    /** `GET /client/users/{author}/comments-list`: proxy. */
    public const U3 = 'U3';

    /** `GET /stats/get`: proxy. */
    public const T1 = 'T1';

    /** `GET /stats/get/posts/list`: proxy. */
    public const T2 = 'T2';

    /** `GET /stats/get/post/{entity}`: proxy. */
    public const T3 = 'T3';

    /** `GET /stats/get/moderation-analytics`: proxy. */
    public const T4 = 'T4';
}
