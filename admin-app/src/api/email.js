/**
 * Settings → E-mail notifications (decision D155): `/settings/email`, its preview and its test e-mail. Plugin
 * addition, not ported.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The branding, whether the site has a logo, the e-mail types and languages, and the administrator's address.
 *
 * @return {Promise<Object>} `{ brandColor, useSiteLogo, defaultColor, siteLogo, types, languages, address, cloud }`.
 */
export const fetchEmailSettings = async () =>
	( await http.get( '/settings/email' ) ).data;

/**
 * Saves the branding.
 *
 * @param {Object}      branding
 * @param {string|null} branding.brandColor  A hexadecimal color, or null for the template's own.
 * @param {boolean}     branding.useSiteLogo Whether the header shows the site's logo.
 * @return {Promise<Object>} The new state, as fetchEmailSettings.
 */
export const saveEmailBranding = async ( { brandColor, useSiteLogo } ) =>
	( await http.put( '/settings/email', { brandColor, useSiteLogo } ) ).data;

/**
 * The e-mail of a type in a language, with sample data, as the site would send it.
 *
 * @param {string} type     A notification type.
 * @param {string} language A two-letter language.
 * @return {Promise<{subject: string, html: string}>} The e-mail.
 */
export const fetchEmailPreview = async ( type, language ) => {
	const { subject, html } = (
		await http.get( '/settings/email/preview', {
			params: { type, language },
		} )
	).data;
	return { subject, html };
};

/**
 * Sends the previewed e-mail to the administrator's own address.
 *
 * @param {string} type     A notification type.
 * @param {string} language A two-letter language.
 * @return {Promise<{sent: boolean, to: string}>} What `wp_mail()` answered.
 */
export const sendEmailTest = async ( type, language ) =>
	( await http.post( '/settings/email/test', { type, language } ) ).data;
