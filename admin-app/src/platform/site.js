/**
 * SPDX-License-Identifier: MIT
 */

/**
 * The site's pseudo-cid (decision D45, specs/admin-api.md §0.3). The dashboard served several clients and sent the
 * selected one's `cid`; the plugin serves one site, so the API modules send this constant wherever the original
 * sent a `cid`, and ignore the `cid` arguments the ported screens still pass.
 */
export const SITE_CID = 'local';

/**
 * The site's language as a two-letter code (`es` for `es_ES`), from the bootstrap object.
 *
 * @param {{site?: {locale?: string}}} bootstrap The bootstrap object (platform/bootstrap.js).
 * @return {string} The code; `en` when the site has none.
 */
export function siteLanguage( bootstrap ) {
	const locale = bootstrap?.site?.locale || 'en';
	return locale.split( /[_-]/ )[ 0 ].toLowerCase() || 'en';
}
