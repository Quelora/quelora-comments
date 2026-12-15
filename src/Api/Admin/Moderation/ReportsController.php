<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Moderation;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\PendingReports;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportEntryRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Text\JsString;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The moderation queue (specs/admin-api.md M1 `GET /client/reports`, M2 `PATCH /client/reports/:reportId/resolve`;
 * `moderate_comments`, decision D47).
 *
 * - M1 lists the pending reports with the original's strict projection: the entry types, the post, the reported
 *   profile and, for comment reports, the comment (`text` as stored: the screen shows it as text). A key whose
 *   document is missing is left out, as the original's lookups did. `sort` is `report_count` (default) or
 *   `created_at`; another value sorts by `report_count`. An invisible comment adds one key the original did not
 *   have, `hiddenBy` (`author` or `moderator`, decision D77), so the screen offers "unhide" only for a moderator's
 *   hide; a visible one is answered as recorded.
 * - M2 resolves a report: comment reports too, which the original could never resolve (Defect D14). The answer is
 *   the report document, with `reported_profile` as `{_id, cid}` and `context_id` the post's id.
 * - `cid` follows §0.3: absent, empty, `all`, `null` or `local` names the site; another one answers 403 `Access
 *   denied`. The site is the only tenant, so every report is the moderator's.
 */
final class ReportsController extends AdminController
{
    /** Longest resolution reason (the original's `maxlength`). */
    private const MAX_REASON = 300;

    /**
     * @param PendingReports    $queue    The pending reports.
     * @param ReportRepository  $reports  Reports and their entries.
     * @param PostRepository    $posts    The reports' posts.
     * @param ProfileRepository $profiles The reported profiles.
     * @param CommentRepository $comments The reported comments.
     */
    public function __construct(
        private PendingReports $queue,
        private ReportRepository $reports,
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private CommentRepository $comments
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/client/reports',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::M1
            ),
            new AdminRoute(
                'PATCH',
                '/client/reports/(?P<reportId>[^/]+)/resolve',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->resolve($request),
                cloud: CloudPolicy::M2
            ),
        ];
    }

    /**
     * M1.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function list(WP_REST_Request $request): WP_REST_Response
    {
        $query = $request->get_query_params();
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $page = ListPage::of($query);
        $sort = is_string($query['sort'] ?? null) ? $query['sort'] : PendingReports::BY_COUNT;
        $total = $this->queue->count();
        $rows = $this->queue->page($sort, 'asc' === ($query['order'] ?? null), $page->offset(), $page->limit);

        $reports = array_map(static fn (array $row): ReportRecord => $row['report'], $rows);
        $types = $this->queue->entryTypes(
            array_map(static fn (ReportRecord $report): string => $report->id, $reports)
        );
        $posts = [];
        $postIds = array_values(array_unique(array_filter(array_map(
            static fn (ReportRecord $report): ?string => $report->contextId,
            $reports
        ))));
        foreach ($this->posts->findByIds($postIds) as $post) {
            $posts[$post->id] = $post;
        }
        $profiles = $this->profiles->findByIds(array_map(
            static fn (ReportRecord $report): string => $report->reportedProfile,
            $reports
        ));
        $comments = $this->comments->findByIds(array_values(array_map(
            static fn (ReportRecord $report): string => $report->targetId,
            array_filter(
                $reports,
                static fn (ReportRecord $report): bool => ReportRecord::TARGET_COMMENT === $report->targetType
            )
        )));

        $listed = [];
        foreach ($rows as ['report' => $report, 'count' => $count]) {
            $item = [
                '_id' => $report->id,
                'target_id' => $report->targetId,
                'target_type' => $report->targetType,
                'context_id' => $report->contextId,
                'status' => $report->status,
                'created_at' => ApiDate::fromSql($report->createdAt),
                'report_count' => $count,
                'reports' => array_map(
                    static fn (string $type): array => ['report_type' => $type],
                    $types[$report->id] ?? []
                ),
            ];
            $post = null === $report->contextId ? null : ($posts[$report->contextId] ?? null);
            if (null !== $post) {
                $item['post'] = ['_id' => $post->id]
                    + (null === $post->title ? [] : ['title' => $post->title])
                    + ['cid' => AdminCid::LOCAL];
            }
            $profile = $profiles[$report->reportedProfile] ?? null;
            if (null !== $profile) {
                $item['reported_profile_doc'] = [
                    '_id' => $profile->id,
                    'name' => $profile->name,
                    'author' => $profile->author,
                ] + (null === $profile->email ? [] : ['email' => $profile->email]) + [
                    'isBanned' => $profile->isBanned,
                    'cid' => AdminCid::LOCAL,
                ];
            }
            $comment = ReportRecord::TARGET_COMMENT === $report->targetType
                ? ($comments[$report->targetId] ?? null)
                : null;
            if ($comment instanceof CommentRecord) {
                $item['comment'] = ['_id' => $comment->id, 'text' => $comment->text, 'visible' => $comment->visible]
                    + ($comment->visible ? [] : ['hiddenBy' => self::hiddenBy($comment)]);
            }
            $listed[] = $item;
        }

        return $this->json([
            'success' => true,
            'data' => [
                'reports' => $listed,
                'pagination' => $page->counts($total),
            ],
        ]);
    }

    /**
     * M2.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function resolve(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'reportId'));
        if (null === $id) {
            return $this->error(400, 'Invalid Report ID');
        }
        if (!AdminCid::accepts($request->get_query_params()['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $given = Input::body($request)['resolution_reason'] ?? null;
        // The original stored a reason only when one was given (`if (resolution_reason)`), trimmed by the schema.
        $reason = null === $given || false === $given || '' === $given ? '' : JsString::trim(JsString::of($given));
        if (JsString::length($reason) > self::MAX_REASON) {
            return $this->error(400, 'Resolution reason cannot exceed 300 characters');
        }
        if (null === $this->reports->findById($id)) {
            return $this->error(404, 'Report not found');
        }
        $resolved = $this->reports->resolve($id, '' === $reason ? null : $reason);
        if (null === $resolved) {
            return $this->error(404, 'Report not found');
        }

        return $this->json(['success' => true, 'data' => $this->document($resolved)]);
    }

    /**
     * The report as the original's document: entries in order, `reported_profile` populated as `{_id, cid}`.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function document(ReportRecord $report): array
    {
        return [
            '_id' => $report->id,
            'target_id' => $report->targetId,
            'target_type' => $report->targetType,
            'reported_profile' => ['_id' => $report->reportedProfile, 'cid' => AdminCid::LOCAL],
            'context_id' => $report->contextId,
            'reports' => array_map(
                static fn (ReportEntryRecord $entry): array => [
                    'profile_id' => $entry->profileId,
                    'report_type' => $entry->reportType,
                ] + (null === $entry->reason ? [] : ['reason' => $entry->reason])
                    + (null === $entry->source ? [] : ['source' => $entry->source])
                    + ['created_at' => ApiDate::fromSql($entry->createdAt), '_id' => $entry->id],
                $this->reports->entries($report->id)
            ),
            'status' => $report->status,
        ] + (null === $report->resolutionReason ? [] : ['resolution_reason' => $report->resolutionReason]) + [
            'created_at' => ApiDate::fromSql($report->createdAt),
            'updated_at' => ApiDate::fromSql($report->updatedAt),
            '__v' => 0,
        ];
    }

    /**
     * Who removed an invisible comment, for M1: `moderator`, or `author` also when nobody recorded it (D77).
     */
    private static function hiddenBy(CommentRecord $comment): string
    {
        return $comment->deletedByAuthor() ? CommentRecord::HIDDEN_BY_AUTHOR : CommentRecord::HIDDEN_BY_MODERATOR;
    }
}
