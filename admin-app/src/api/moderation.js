/**
 * The moderation provider test (specs/admin-api.md S4). Ported from quelora-dashboard (src/api/moderation.js): same
 * name, arguments, path and error.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * Runs the moderation provider on a text with an unsaved configuration.
 *
 * @param {string} cid    Ignored.
 * @param {string} text   The text to moderate.
 * @param {Object} config The moderation settings being edited.
 * @return {Promise<Object>} The response body.
 */
export const moderation = async ( cid, text, config ) => {
	try {
		const response = await http.post( '/client/moderation', {
			cid: SITE_CID,
			text,
			config,
		} );
		return response.data;
	} catch {
		throw new Error( 'Connection error' );
	}
};
