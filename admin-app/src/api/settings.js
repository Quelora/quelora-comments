/**
 * The site's settings (specs/admin-api.md S1, S2). Ported from quelora-dashboard (src/api/auth.js),
 * `fetchSessionClients` and `saveClientConfig` only. The plugin keeps no client list in browser storage and
 * sends no encrypted sub-objects: the settings are read from and saved to the API in plain JSON, and the one
 * client is the site (`cid` `local`). Creating and deleting clients does not exist.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * The site as the dashboard's one client (S1).
 *
 * @return {Promise<Array<Object>>} The clients: the site.
 */
export const fetchSessionClients = async () => {
	const response = await http.get( '/user/clients' );
	return Array.isArray( response.data?.clients ) ? response.data.clients : [];
};

/**
 * Saves the site's settings (S2).
 *
 * @param {string} cid        Ignored.
 * @param {Object} clientData The client as edited.
 * @return {Promise<Object>} `{ newClient, updatedClientList }`, the saved client and the list it now makes.
 */
export const saveClientConfig = async ( cid, clientData ) => {
	try {
		const response = await http.put( '/client/update-cid', {
			...clientData,
			cid: SITE_CID,
		} );
		const newClient = response.data.client;
		return { newClient, updatedClientList: [ newClient ] };
	} catch ( error ) {
		throw (
			error.response?.data?.error || 'Error saving client configuration'
		);
	}
};

/**
 * "Delete all data on uninstall" (`GET /settings/uninstall`, task 6.6).
 *
 * @return {Promise<boolean>} Whether uninstalling the plugin deletes its data.
 */
export const fetchDeleteDataOnUninstall = async () =>
	( await http.get( '/settings/uninstall' ) ).data.deleteDataOnUninstall ===
	true;

/**
 * Turns "Delete all data on uninstall" on or off (`PUT /settings/uninstall`).
 *
 * @param {boolean} enabled Whether uninstalling deletes the data.
 * @return {Promise<boolean>} The stored value.
 */
export const saveDeleteDataOnUninstall = async ( enabled ) =>
	(
		await http.put( '/settings/uninstall', {
			deleteDataOnUninstall: enabled,
		} )
	).data.deleteDataOnUninstall === true;
