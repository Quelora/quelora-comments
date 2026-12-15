/**
 * Settings → Access protection (task 6.9, decision D140): the read limits and the block list of the public API.
 * Plugin addition, not ported.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The current state (`GET /settings/access`).
 *
 * @return {Promise<Object>} `{ readLimits, defaults, blockList, counting, yourAddress }`.
 */
export const fetchAccess = async () =>
	( await http.get( '/settings/access' ) ).data;

/**
 * Saves the read limits (`PUT /settings/access/read-limits`).
 *
 * @param {{perMinute: number, perHour: number}} limits 0 turns a limit off.
 * @return {Promise<Object>} The new state.
 */
export const saveReadLimits = async ( limits ) =>
	( await http.put( '/settings/access/read-limits', limits ) ).data;

/**
 * Blocks an address or CIDR range (`POST /settings/access/block-list`).
 *
 * @param {string} value An IPv4 or IPv6 address or CIDR range.
 * @param {string} note  Why.
 * @return {Promise<Object>} The new state, with the stored `entry`.
 */
export const addBlockEntry = async ( value, note ) =>
	( await http.post( '/settings/access/block-list', { value, note } ) ).data;

/**
 * Unblocks an address or range (`DELETE /settings/access/block-list`).
 *
 * @param {string} value The entry's value.
 * @return {Promise<Object>} The new state.
 */
export const removeBlockEntry = async ( value ) =>
	(
		await http.delete( '/settings/access/block-list', {
			params: { value },
		} )
	).data;
