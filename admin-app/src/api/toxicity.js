/**
 * The toxicity provider test (specs/admin-api.md S5). Ported from quelora-dashboard (src/api/toxicity.js): same name,
 * arguments, path and thrown value (the error body).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * Scores a text with an unsaved toxicity configuration.
 *
 * @param {string} cid            Ignored.
 * @param {string} text           The text to score.
 * @param {Object} toxicityConfig The toxicity settings being edited.
 * @param {string} [language]     The text's language.
 * @return {Promise<Object>} `{ success, isPolite, scores }`.
 */
export const testToxicity = async (
	cid,
	text,
	toxicityConfig,
	language = 'es'
) => {
	try {
		const response = await http.post(
			`/client/${ SITE_CID }/test-toxicity`,
			{
				text,
				language,
				toxicityConfig,
			}
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data || error;
	}
};
