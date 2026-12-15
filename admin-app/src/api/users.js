/**
 * Profiles (specs/admin-api.md §3.3, M5, M6, U1–U3). Ported from quelora-dashboard (src/api/users.js): same function
 * names, arguments, paths and thrown values. `getUserNolanAnalysis` (the Nolan tab is not ported) and
 * `getUserReputationLogs` (v2) are left out.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * The paginated profile list (U1).
 *
 * Port change: the sort and the order are sent. The original sent only the search and the page, so the screen's
 * sort controls changed nothing.
 *
 * @param {string} clientId Ignored.
 * @param {Object} payload  `search`, `page`, `limit`, `sort`, `order`.
 * @return {Promise<Object>} The response body.
 */
export const getUsersByClient = async ( clientId, payload ) => {
	const response = await http.get( '/client/users', {
		params: {
			cid: SITE_CID,
			search: payload.search || '',
			page: payload.page || 1,
			limit: payload.limit || 10,
			sort: payload.sort || 'created_at',
			order: payload.order || 'desc',
		},
	} );
	return response.data;
};

/**
 * Bans a profile (M5).
 *
 * @param {string} author The profile's author id.
 * @return {Promise<Object>} The whole response, as the original returned it.
 */
export const banUser = async ( author ) =>
	http.patch( `/client/users/${ author }/ban`, undefined, {
		params: { cid: SITE_CID },
	} );

/**
 * Lifts a ban (M6).
 *
 * @param {string} author The profile's author id.
 * @return {Promise<Object>} The whole response, as the original returned it.
 */
export const unbanUser = async ( author ) =>
	http.patch( `/client/users/${ author }/unban`, undefined, {
		params: { cid: SITE_CID },
	} );

/**
 * Clears a member's social accounts (plugin addition, decision D145).
 *
 * @param {string} author The profile's author id.
 * @return {Promise<Object>} The whole response.
 */
export const clearSocialLinks = async ( author ) =>
	http.delete( `/client/users/${ author }/social-links`, {
		params: { cid: SITE_CID },
	} );

/**
 * A profile's comment statistics (U2).
 *
 * @param {string} author      The profile's author id.
 * @param {string} cid         Ignored.
 * @param {Object} [dateRange] `dateFrom`, `dateTo`.
 * @return {Promise<Object>} The response body.
 */
export const getUserCommentStats = async ( author, cid, dateRange = {} ) => {
	try {
		const params = { cid: SITE_CID };
		if ( dateRange.dateFrom ) {
			params.dateFrom = new Date( dateRange.dateFrom ).toISOString();
		}
		if ( dateRange.dateTo ) {
			params.dateTo = new Date( dateRange.dateTo ).toISOString();
		}
		const response = await http.get( `/client/users/${ author }/stats`, {
			params,
		} );
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error fetching user stats';
	}
};

/**
 * A profile's comments (U3).
 *
 * @param {string} author   The profile's author id.
 * @param {string} cid      Ignored.
 * @param {Object} [params] Pagination and search.
 * @return {Promise<Object>} The response body.
 */
export const getCommentsListByUser = async ( author, cid, params = {} ) => {
	try {
		const response = await http.get(
			`/client/users/${ author }/comments-list`,
			{ params: { ...params, cid: SITE_CID } }
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error fetching comments';
	}
};
