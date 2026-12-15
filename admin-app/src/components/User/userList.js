/**
 * What the users screen and its modal show of a member (specs/admin-ui-porting.md T15): the list's configuration for
 * usePaginatedList, the search filter, the facts a row depends on, and the modal's statistics. Ported from
 * quelora-dashboard (src/pages/UserPage.jsx and src/components/User/UserCommentsModal.jsx), where they were inline.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * The list: newest profiles first (U1).
 */
export const USERS_LIST = Object.freeze( {
	sort: 'created_at',
	order: 'desc',
	dataKey: 'users',
	paginationKey: 'pagination',
} );

/**
 * The sort choices of the screen, with the label of each (U1 accepts these and the projection's other fields).
 */
export const USER_SORTS = Object.freeze( [
	{ value: 'created_at', labelKey: 'users.date' },
	{ value: 'name', labelKey: 'users.name' },
	{ value: 'commentsCount', labelKey: 'users.comments' },
	{ value: 'likesCount', labelKey: 'users.likes' },
] );

/** Longest search phrase, as the original cut it. */
export const MAX_SEARCH_LENGTH = 30;

/** The modal's tabs, in order. */
export const STATS_TAB = 0;
export const COMMENTS_TAB = 1;

/**
 * The search phrase as the original cleaned it: at most 30 characters, without symbols, trimmed.
 *
 * Port change: letters and digits of every script are kept. The original kept only Latin ones, so a name in
 * Cyrillic, Arabic, Hebrew, Devanagari, Chinese or Japanese could not be searched.
 *
 * @param {unknown} input What was typed.
 * @return {string} The phrase.
 */
export function cleanTextInput( input ) {
	if ( ! input ) {
		return '';
	}
	return String( input )
		.replace( /[^\p{L}\p{M}\p{N}\s-]/gu, '' )
		.substring( 0, MAX_SEARCH_LENGTH )
		.trim();
}

/**
 * What a row shows of a profile (U1 `ProfileRow`).
 *
 * @param {Object} user   The profile.
 * @param {string} noName The name of a profile without one.
 * @return {{displayName: string, fullName: string, initial: string, geo: string, isBanned: boolean}} The facts.
 */
export function userFacts( user, noName ) {
	const fullName = `${ user.given_name || '' } ${
		user.family_name || ''
	}`.trim();
	const displayName = user.name || noName;

	return {
		displayName,
		fullName,
		initial: user.name?.charAt( 0 ) || 'U',
		geo:
			[ user.location?.city, user.location?.countryCode ]
				.filter( Boolean )
				.join( ' / ' ) || '--',
		isBanned: Boolean( user.isBanned ),
	};
}

/**
 * The statistics' default range: the last 30 days, from the start of the first to the end of today (local time).
 *
 * @param {Date} [now] The current time.
 * @return {{dateFrom: Date, dateTo: Date}} The range.
 */
export function defaultStatsRange( now = new Date() ) {
	const dateFrom = new Date( now );
	dateFrom.setDate( now.getDate() - 30 );
	dateFrom.setHours( 0, 0, 0, 0 );
	const dateTo = new Date( now );
	dateTo.setHours( 23, 59, 59, 999 );

	return { dateFrom, dateTo };
}

/**
 * The chart's points from U2's `chartData` (`{ date: 'YYYY-MM-DD', count }`, a UTC day each). A single day is
 * drawn twice, so the area chart shows a line instead of nothing.
 *
 * @param {Array<{date: string, count: number}>|undefined} days       The days.
 * @param {(date: Date) => string}                         formatDate Formats a day for the axis.
 * @return {Array<{date: string, count: number}>} The points.
 */
export function statsChartData( days, formatDate ) {
	if ( ! Array.isArray( days ) ) {
		return [];
	}
	const points = days.map( ( day ) => ( {
		date: formatDate( new Date( `${ day.date }T00:00:00Z` ) ),
		count: day.count,
	} ) );

	return points.length === 1
		? [ ...points, { date: ' ', count: points[ 0 ].count } ]
		: points;
}

/**
 * Whether the statistics refresh by themselves: only in real-time mode, while the modal shows them. usePolling
 * pauses while the browser tab is hidden (decision D59).
 *
 * @param {Object}  state
 * @param {boolean} state.realTime Whether the real-time switch is on.
 * @param {boolean} state.open     Whether the modal is open.
 * @param {number}  state.tab      The modal's tab.
 * @return {boolean} Whether to poll.
 */
export function pollsStats( { realTime, open, tab } ) {
	return Boolean( realTime && open && tab === STATS_TAB );
}
