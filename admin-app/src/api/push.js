/**
 * The site's Web Push settings (decision D141): `/settings/push`. Plugin addition, not ported.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The switch, the key status and the subscription counts.
 *
 * @return {Promise<Object>} `{ enabled, publicKey, createdAt, keyUnreadable, subscriptions, mySubscriptions, cloud }`.
 */
export const fetchPushSettings = async () =>
	( await http.get( '/settings/push' ) ).data;

/**
 * Turns push on (making the keys the first time) or off.
 *
 * @param {boolean} enabled Whether the site offers push notifications.
 * @return {Promise<Object>} The new state, as fetchPushSettings.
 */
export const savePushEnabled = async ( enabled ) =>
	( await http.put( '/settings/push', { enabled } ) ).data;

/**
 * Replaces the keys; every subscription is removed.
 *
 * @return {Promise<Object>} The new state, as fetchPushSettings.
 */
export const rotatePushKeys = async () =>
	( await http.post( '/settings/push/rotate' ) ).data;

/**
 * Sends a test notification to the administrator's own subscriptions.
 *
 * @return {Promise<{sent: number, failed: number, removed: number}>} The batch's counts.
 */
export const sendPushTest = async () =>
	( await http.post( '/settings/push/test' ) ).data;

/**
 * The site's key file (decision D153): its VAPID pair, the private key included. The only answer that carries it.
 *
 * @return {Promise<Object>} `{ format, version, publicKey, privateKey, createdAt }`.
 */
export const exportPushKeys = async () =>
	( await http.post( '/settings/push/export' ) ).data;

/**
 * Imports a key file; other keys than the site's remove every subscription.
 *
 * @param {Object} file The key file's fields.
 * @return {Promise<Object>} The new state, as fetchPushSettings, with `imported` (`unchanged`, `restored` or
 *                           `replaced`) and `removed` (the subscriptions removed).
 */
export const importPushKeys = async ( file ) =>
	( await http.post( '/settings/push/import', file ) ).data;
