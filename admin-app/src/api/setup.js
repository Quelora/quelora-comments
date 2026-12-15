/**
 * The setup wizard (specs/admin-api.md S3). Ported from quelora-dashboard (src/api/setup.js), `completeSetup` only:
 * account registration and e-mail verification are WordPress's, and `discoverSelectors` has no route. The
 * `config.login` and `config.cors` parts of the payload are left out: WordPress owns login, the widget is
 * same-origin, and the API ignores both.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * Saves the wizard's answers.
 *
 * @param {string} cid      Ignored.
 * @param {Object} formData The wizard's fields: `siteName`, `siteUrl`, `description`, `language`, `entitySelector`,
 *                          `entityIdAttribute`, `interactionPosition`, `interactionRelativeTo`, `selectorMode`.
 * @return {Promise<Object>} `{ success, client }`.
 */
export const completeSetup = async ( cid, formData ) => {
	const payload = {
		siteName: formData.siteName,
		siteUrl: formData.siteUrl,
		description: formData.description,
		language: formData.language,
		config: {
			entityConfig: {
				selector: formData.entitySelector,
				entityIdAttribute: formData.entityIdAttribute,
				interactionPlacement: {
					position: formData.interactionPosition,
					relativeTo: formData.interactionRelativeTo,
					deterministic: formData.selectorMode === 'deterministic',
				},
			},
		},
	};

	try {
		const response = await http.patch(
			`/client/${ SITE_CID }/quick-setup`,
			payload
		);
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.error || 'Setup save failed';
	}
};
