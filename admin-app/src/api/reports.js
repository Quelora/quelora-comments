/**
 * Comment reports (specs/admin-api.md §3.2, M1–M4). Ported from quelora-dashboard (src/api/reports.js): same
 * function names, arguments, paths and thrown values (the API's `error` string, or a fixed message).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * The open reports (M1).
 *
 * @param {string} cid      Ignored.
 * @param {Object} [params] `page`, `limit`, `sort`, `order`.
 * @return {Promise<Object>} `{ reports, pagination }`.
 */
export const getReports = async ( cid, params = {} ) => {
	try {
		const response = await http.get( '/client/reports', {
			params: { ...params, cid: SITE_CID },
		} );
		return response.data.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error fetching reports';
	}
};

/**
 * Resolves a report (M2).
 *
 * @param {string}      reportId The report's id.
 * @param {string|null} [reason] Why it is resolved.
 * @return {Promise<Object>} The response body.
 */
export const resolveReport = async ( reportId, reason = null ) => {
	try {
		const payload = reason ? { resolution_reason: reason } : {};
		const response = await http.patch(
			`/client/reports/${ reportId }/resolve`,
			payload
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error resolving report';
	}
};

/**
 * Hides a comment (M3).
 *
 * @param {string} commentId The comment's id.
 * @return {Promise<Object>} The response body.
 */
export const hideComment = async ( commentId ) => {
	try {
		const response = await http.patch(
			`/client/comments/${ commentId }/hide`,
			undefined,
			{
				params: { cid: SITE_CID },
			}
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error hiding comment';
	}
};

/**
 * Shows a hidden comment again (M4).
 *
 * @param {string} commentId The comment's id.
 * @return {Promise<Object>} The response body.
 */
export const unhideComment = async ( commentId ) => {
	try {
		const response = await http.patch(
			`/client/comments/${ commentId }/unhide`,
			undefined,
			{
				params: { cid: SITE_CID },
			}
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error unhiding comment';
	}
};

/**
 * Approves a comment held for approval (M7, plan specs/audio-comments.md §8.2): it is published.
 *
 * @param {string} commentId The comment's id.
 * @return {Promise<Object>} The response body.
 */
export const approveComment = async ( commentId ) => {
	try {
		const response = await http.patch(
			`/client/comments/${ commentId }/approve`,
			undefined,
			{
				params: { cid: SITE_CID },
			}
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error approving comment';
	}
};

/**
 * One page of the comments held for approval, oldest first (M8).
 *
 * @param {string|null} [lastCommentId] The last id of the previous page.
 * @return {Promise<Object>} `{ comments, hasMore }`.
 */
export const getHeldComments = async ( lastCommentId = null ) => {
	try {
		const response = await http.get( '/client/comments/pending', {
			params: lastCommentId ? { lastCommentId } : {},
		} );
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error fetching held comments';
	}
};

/**
 * A comment's recording (M9), as the `data:` URL a player plays.
 *
 * @param {string} commentId The comment's id.
 * @return {Promise<string>} The URL.
 */
export const getCommentAudio = async ( commentId ) => {
	try {
		const response = await http.get(
			`/client/comments/${ commentId }/audio`
		);
		return `data:audio/webm;base64,${ response.data.audio }`;
	} catch ( error ) {
		throw error.response?.data?.error || 'Error fetching the recording';
	}
};
