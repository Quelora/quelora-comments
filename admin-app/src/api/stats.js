/**
 * Statistics (specs/admin-api.md §3.5, T1–T4). Ported from quelora-dashboard (src/api/stats.js): same function
 * names, arguments and paths; the `cid` arguments are ignored. The geo, top-users and profile analytics calls are
 * not ported (no routes; the dashboard is reused without geo).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * Adds the date range of a statistics call, as ISO strings.
 *
 * @param {URLSearchParams}  params   The query.
 * @param {Date|string|null} dateFrom Start of the range.
 * @param {Date|string|null} dateTo   End of the range.
 * @return {URLSearchParams} The query.
 */
const withRange = ( params, dateFrom, dateTo ) => {
	if ( dateFrom ) {
		params.append( 'dateFrom', new Date( dateFrom ).toISOString() );
	}
	if ( dateTo ) {
		params.append( 'dateTo', new Date( dateTo ).toISOString() );
	}
	return params;
};

/**
 * An hour bucket of the API (`YYYY-MM-DD HH`, UTC) in the browser's time zone, same format.
 *
 * @param {string} dateHourString The UTC bucket.
 * @return {string} The local bucket.
 */
const adjustToClientTimezone = ( dateHourString ) => {
	const [ datePart, utcHour ] = dateHourString.split( ' ' );
	const utcDate = new Date(
		`${ datePart }T${ utcHour.padStart( 2, '0' ) }:00:00Z`
	);
	const clientTimeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;

	return utcDate
		.toLocaleString( 'en-CA', {
			timeZone: clientTimeZone,
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			hour12: false,
		} )
		.replace( /(\d{4})-(\d{2})-(\d{2}),? (\d{2}).*/, '$1-$2-$3 $4' );
};

/**
 * Hour buckets of the API in the browser's time zone.
 *
 * @param {Array<Object>|undefined} hours The API's hours (`dateHour` in UTC).
 * @return {Array<Object>|undefined} The hours, `dateHour` in local time.
 */
const toClientTimezone = ( hours ) =>
	hours?.map( ( stat ) => ( {
		...stat,
		dateHour: adjustToClientTimezone( stat.dateHour ),
	} ) );

/**
 * The dashboard's totals and series (T1), hour buckets in the browser's time zone.
 *
 * @param {string|null}      [cid]      Ignored.
 * @param {Date|string|null} [dateFrom] Start of the range.
 * @param {Date|string|null} [dateTo]   End of the range.
 * @return {Promise<Object>} The response body.
 */
export const fetchStats = async ( cid, dateFrom = null, dateTo = null ) => {
	const params = withRange(
		new URLSearchParams( { cid: SITE_CID } ),
		dateFrom,
		dateTo
	);
	const response = await http.get( '/stats/get', { params } );
	if ( response.data?.statsByHour ) {
		response.data.statsByHour = toClientTimezone(
			response.data.statsByHour
		);
	}
	return response.data;
};

/**
 * Per-post statistics, paginated (T2).
 *
 * @param {string} cid    Ignored.
 * @param {Object} params `page`, `limit`, `sortBy`, `sortOrder`, `dateFrom`, `dateTo`.
 * @return {Promise<Object>} The response body.
 */
export const fetchPostListStats = async ( cid, params ) => {
	const query = new URLSearchParams( {
		cid: SITE_CID,
		page: params.page || 1,
		limit: params.limit || 10,
		sortBy: params.sortBy || 'viewsCount',
		sortOrder: params.sortOrder || 'desc',
	} );
	const response = await http.get( '/stats/get/posts/list', {
		params: withRange( query, params.dateFrom, params.dateTo ),
	} );
	return response.data;
};

/**
 * One post's series (T3), hour buckets in the browser's time zone.
 *
 * Port change: the original showed this series in UTC, unlike the dashboard's.
 *
 * @param {string} entityId The post's entity id.
 * @param {string} cid      Ignored.
 * @param {Object} dates    `dateFrom`, `dateTo`.
 * @return {Promise<Object>} The response body.
 */
export const fetchPostAnalytics = async ( entityId, cid, dates ) => {
	const params = withRange(
		new URLSearchParams( { cid: SITE_CID } ),
		dates.dateFrom,
		dates.dateTo
	);
	const response = await http.get( `/stats/get/post/${ entityId }`, {
		params,
	} );
	if ( response.data?.postStatsByHour ) {
		response.data.postStatsByHour = toClientTimezone(
			response.data.postStatsByHour
		);
	}
	return response.data;
};

/**
 * Moderation and toxicity provider usage (T4).
 *
 * @param {string}           cid      Ignored.
 * @param {Date|string|null} dateFrom Start of the range.
 * @param {Date|string|null} dateTo   End of the range.
 * @param {string}           provider A provider, or `all`.
 * @param {string}           taskType A task type, or `all`.
 * @return {Promise<Object>} The response body.
 */
export const fetchModerationAnalytics = async (
	cid,
	dateFrom,
	dateTo,
	provider,
	taskType
) => {
	const params = withRange(
		new URLSearchParams( { cid: SITE_CID } ),
		dateFrom,
		dateTo
	);
	if ( provider && provider !== 'all' ) {
		params.append( 'provider', provider );
	}
	if ( taskType && taskType !== 'all' ) {
		params.append( 'taskType', taskType );
	}
	const response = await http.get( '/stats/get/moderation-analytics', {
		params,
	} );
	return response.data;
};
