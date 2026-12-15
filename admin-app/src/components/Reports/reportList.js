/**
 * What the reports screen shows of a report (specs/admin-ui-porting.md T14): its list's configuration for
 * usePaginatedList, the summary of its entry types and the facts its row and actions depend on. Ported from
 * quelora-dashboard (src/pages/ReportsPage.jsx), where they were inline in the page.
 *
 * SPDX-License-Identifier: MIT
 */
import { truncateText } from '../Moderation/moderationText';

/** Characters of a reported comment shown in the hide and unhide confirmations. */
export const CONFIRM_TEXT_LENGTH = 100;

/** Longest resolution reason (M2). */
export const MAX_REASON_LENGTH = 300;

/**
 * The queue: pending reports, most reported first (M1). The original also sent `deleted: false`, which M1 ignores.
 */
export const REPORTS_LIST = Object.freeze( {
	sort: 'report_count',
	order: 'desc',
	dataKey: 'reports',
	paginationKey: 'pagination',
} );

/**
 * How many entries of each type a report has, most frequent first (ties in order of first appearance).
 *
 * @param {Array<{report_type: string}>|undefined} entries The report's `reports`.
 * @return {Array<{type: string, count: number}>} The types.
 */
export function reportTypeCounts( entries = [] ) {
	const counts = new Map();
	entries.forEach( ( { report_type: type } ) =>
		counts.set( type, ( counts.get( type ) || 0 ) + 1 )
	);

	return [ ...counts ]
		.map( ( [ type, count ] ) => ( { type, count } ) )
		.sort( ( a, b ) => b.count - a.count );
}

/**
 * The facts a report's row and actions depend on. A comment its author deleted cannot be shown again (decision
 * D77): M1 says who removed an invisible comment (`hiddenBy`) and only a moderator's hide can be undone. Without
 * `hiddenBy` the row offers "unhide" and shows the API's refusal.
 *
 * @param {Object} report        An item of M1.
 * @param {string} unknownAuthor The name shown when the profile is gone.
 * @return {{authorName: string, authorId: (string|undefined), isBanned: boolean, isCommentReport: boolean,
 *          isProfileReport: boolean, hasComment: boolean, isCommentVisible: boolean, isDeletedByAuthor: boolean,
 *          canUnhide: boolean, confirmText: string, postId: (string|null)}} The facts.
 */
export function reportFacts( report, unknownAuthor ) {
	const profile = report.reported_profile_doc;
	const isCommentReport = report.target_type === 'comment';
	const hasComment = isCommentReport && Boolean( report.comment );
	const text = hasComment ? String( report.comment.text ?? '' ) : '';
	const isCommentVisible =
		isCommentReport && report.comment?.visible !== false;
	const isDeletedByAuthor =
		hasComment &&
		! isCommentVisible &&
		report.comment.hiddenBy === 'author';

	return {
		authorName: profile?.name || unknownAuthor,
		authorId: profile?.author,
		isBanned: profile?.isBanned === true,
		isCommentReport,
		isProfileReport: report.target_type === 'profile',
		hasComment,
		isCommentVisible,
		isDeletedByAuthor,
		canUnhide: hasComment && ! isCommentVisible && ! isDeletedByAuthor,
		confirmText: truncateText( text, CONFIRM_TEXT_LENGTH ),
		postId: hasComment ? report.context_id || null : null,
	};
}
