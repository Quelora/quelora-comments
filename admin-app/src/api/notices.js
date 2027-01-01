/**
 * The app shell's notice slot (task 5.9): the newest releases of the bundled changelog ("What's new", decision D102)
 * and the user's dismissals (the Dashboard tab's line about Quelora Cloud, decision D101; "What's new" up to the
 * running version). Any user of the app may call them.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The newest releases of the changelog.
 *
 * @return {Promise<{version: string, releases: Array<{version: string, items: Array<string>}>}>} The releases.
 */
export const getWhatsNew = async () => ( await http.get( '/whats-new' ) ).data;

/**
 * Dismisses a notice for the current user.
 *
 * @param {'cloud-promotion'|'whats-new'|'review'} notice The notice.
 * @return {Promise<Object>} What the user has dismissed and seen.
 */
export const dismissNotice = async ( notice ) =>
	( await http.post( '/notices/dismiss', { notice } ) ).data;
