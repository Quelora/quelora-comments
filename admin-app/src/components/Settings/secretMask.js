/**
 * The mask the admin API sends in place of a stored secret (decision D46), and what the settings forms do with it
 * when the URL the secret is sent to changes (finding S-12, task 6.6). Without React, so the unit tests read it.
 *
 * SPDX-License-Identifier: MIT
 */

/** The value of a stored secret in the forms. */
export const SECRET_MASK = '********';

/**
 * An object holding a key (`apiKey`) after one of its URLs changed: a masked key is cleared, since the server keeps a
 * stored key only for the URL it was saved with, so the field asks for it again.
 *
 * @param {Object} entry The provider's or module's settings, the new URL already in them.
 * @return {{entry: Object, cleared: boolean}} The settings, and whether the stored key was dropped.
 */
export function afterUrlChange( entry ) {
	if ( entry?.apiKey !== SECRET_MASK ) {
		return { entry, cleared: false };
	}
	return { entry: { ...entry, apiKey: '' }, cleared: true };
}
