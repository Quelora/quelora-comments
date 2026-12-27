/**
 * The moderation test (specs/admin-api.md S4), ported from quelora-dashboard (src/api/moderation.js): same name,
 * arguments, path and error. And, the plugin's own, whether WordPress's AI Client can answer the moderation.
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

/**
 * Whether WordPress's AI Client can answer the AI moderation (`GET /settings/ai-moderation`).
 *
 * @return {Promise<{state: string, connectorsUrl: string}>} The state (`ready`, `needs_wordpress`, `disabled`,
 *         `no_provider`, `prevented`) and the address of Settings → Connectors, `''` where there is none.
 */
export const fetchAiModerationState = async () => {
	const { data } = await http.get( '/settings/ai-moderation' );
	return {
		state: typeof data?.state === 'string' ? data.state : '',
		connectorsUrl:
			typeof data?.connectorsUrl === 'string' ? data.connectorsUrl : '',
	};
};
