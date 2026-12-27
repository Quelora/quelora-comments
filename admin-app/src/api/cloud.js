/**
 * The Cloud tab's admin API (specs/cloud-mode.md §3.2 "Routes the Cloud tab adds", §4.4, §6.5; task 5.9): the
 * connection (5.1), the migration and the switches (5.7), the export's retry (5.6) and the import from the cloud
 * (5.8). Every route answers `manage_options` users only and is answered by WordPress in every mode. Failures reject
 * with the client's error: `response.data` holds `code` (which the tab translates), `error` (English) and the
 * members a refusal names (`blockers`, `warnings`).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The connection, the mode, the sync jobs, the switch's checklist summary and where packages are kept.
 *
 * @return {Promise<Object>} The status.
 */
export const getStatus = async () => ( await http.get( '/cloud/status' ) ).data;

/**
 * Asks whether Quelora Cloud takes new sites (decision D165): the site's server reads the availability switch, the
 * one request the tab starts before a connection, and only when an administrator presses the button.
 *
 * @return {Promise<Object>} The status, with `availability`.
 */
export const checkAvailability = async () =>
	( await http.post( '/cloud/availability' ) ).data;

/**
 * Accepts Quelora Cloud's Terms of Service and Privacy Policy in the versions the tab showed (decision D149).
 *
 * @param {string} termsVersion   The Terms of Service version.
 * @param {string} privacyVersion The Privacy Policy version.
 * @return {Promise<Object>} The status, with `terms`.
 */
export const acceptTerms = async ( termsVersion, privacyVersion ) =>
	(
		await http.post( '/cloud/terms', {
			termsVersion,
			privacyVersion,
		} )
	).data;

/**
 * Connects with a connection string (§4.3), and the dashboard API URL when the string's URL is the public API's.
 *
 * @param {string}  connectionString  The string, as pasted.
 * @param {?string} [dashboardApiUrl] The dashboard API URL, when asked for.
 * @return {Promise<Object>} The status, with `cloudSettings` and `cidAdopted`.
 */
export const connect = async ( connectionString, dashboardApiUrl = null ) =>
	(
		await http.post( '/cloud/connect', {
			connectionString,
			...( dashboardApiUrl ? { dashboardApiUrl } : {} ),
		} )
	).data;

/**
 * Tests the saved connection.
 *
 * @return {Promise<Object>} `{ success, complete, steps }`.
 */
export const testConnection = async () =>
	( await http.post( '/cloud/test', {} ) ).data;

/**
 * Removes the saved connection (local mode only).
 *
 * @return {Promise<Object>} The status.
 */
export const disconnect = async () =>
	( await http.delete( '/cloud/connect' ) ).data;

/**
 * The move to the cloud: steps, export, checklist, both switches.
 *
 * @return {Promise<Object>} The migration.
 */
export const getMigration = async () =>
	( await http.get( '/cloud/migration' ) ).data;

/**
 * Starts the move (local → migrating).
 *
 * @return {Promise<Object>} The migration.
 */
export const startMigration = async () =>
	( await http.post( '/cloud/migration', {} ) ).data;

/**
 * Starts the migration's export (a new one replaces the previous package and forgets its hand-over).
 *
 * @return {Promise<Object>} The migration.
 */
export const exportForMigration = async () =>
	( await http.post( '/cloud/migration/export', {} ) ).data;

/**
 * Continues a stopped export from where it stopped.
 *
 * @return {Promise<Object>} `{ export }`.
 */
export const retryExport = async () =>
	( await http.post( '/cloud/export/retry', {} ) ).data;

/**
 * Uploads the migration's package to Quelora Cloud from the site's job queue (started again, it continues from what
 * the cloud holds); the cloud's import of it is the hand-over.
 *
 * @param {?string} [cancel] The id of another package's upload that holds the cloud (`upload.blocking`), to cancel
 *                           first.
 * @return {Promise<Object>} The migration.
 */
export const uploadPackage = async ( cancel = null ) =>
	( await http.post( '/cloud/migration/upload', cancel ? { cancel } : {} ) )
		.data;

/**
 * Gives up the move (migrating → local).
 *
 * @return {Promise<Object>} The migration.
 */
export const cancelMigration = async () =>
	( await http.delete( '/cloud/migration' ) ).data;

/**
 * Switches the mode.
 *
 * @param {'cloud'|'local'} mode          The mode.
 * @param {Array<string>}   [acknowledge] The warnings the administrator accepted.
 * @return {Promise<Object>} The migration.
 */
export const switchMode = async ( mode, acknowledge = [] ) =>
	( await http.post( '/cloud/mode', { mode, acknowledge } ) ).data;

/**
 * The import from the cloud.
 *
 * @return {Promise<Object>} The import.
 */
export const getImport = async () =>
	( await http.get( '/cloud/import' ) ).data.import;

/**
 * Starts an upload, replacing the previous import.
 *
 * @param {number} size The package's size in bytes.
 * @param {string} name Its file name.
 * @return {Promise<Object>} The import.
 */
export const startUpload = async ( size, name ) =>
	( await http.post( '/cloud/import', { size, name } ) ).data.import;

/**
 * Sends one slice of the package.
 *
 * @param {number} offset Where the slice starts.
 * @param {Blob}   slice  The bytes.
 * @return {Promise<{received: number, size: number}>} What the site has now (only what the next slice needs).
 */
export const uploadChunk = async ( offset, slice ) => {
	const { data } = await http.post( '/cloud/import/chunk', slice, {
		params: { offset },
		headers: { 'Content-Type': 'application/octet-stream' },
	} );
	return { received: data.received, size: data.size };
};

/**
 * Reads the uploaded package's manifest and queues the check of its files.
 *
 * @return {Promise<Object>} The import.
 */
export const checkImport = async () =>
	( await http.post( '/cloud/import/check', {} ) ).data.import;

/**
 * Starts the import, once what stays behind was shown.
 *
 * @param {?string} users   `create` or `unlinked`; null to leave it to the registration setting.
 * @param {boolean} toLocal Whether the import switches the site to local mode at its end.
 * @return {Promise<Object>} The import.
 */
export const confirmImport = async ( users, toLocal ) =>
	(
		await http.post( '/cloud/import/confirm', {
			...( users ? { users } : {} ),
			switch: toLocal,
		} )
	).data.import;

/**
 * Brings the data back from Quelora Cloud: the cloud makes the site's package and the site downloads it from its job
 * queue, then checks it as an uploaded one.
 *
 * @return {Promise<Object>} The import.
 */
export const fetchFromCloud = async () =>
	( await http.post( '/cloud/import/fetch', {} ) ).data.import;

/**
 * Continues a stopped download, check or import.
 *
 * @return {Promise<Object>} The import.
 */
export const retryImport = async () =>
	( await http.post( '/cloud/import/retry', {} ) ).data.import;

/**
 * Forgets the import and removes its files.
 *
 * @return {Promise<Object>} The import.
 */
export const deleteImport = async () =>
	( await http.delete( '/cloud/import' ) ).data.import;

/**
 * The site verification token (decision D156): `{status, token, expiresAt, pasted, relayed, fileUrl, pageUrl}`.
 * Answered in every mode, with or without a connection; nothing is sent to Quelora Cloud.
 *
 * @return {Promise<Object>} The token's state.
 */
export const getSiteVerification = async () =>
	( await http.get( '/settings/site-verification' ) ).data.siteVerification;

/**
 * Publishes the token the Quelora portal showed, for 30 days.
 *
 * @param {string} token The token, as pasted.
 * @return {Promise<Object>} The token's state.
 */
export const saveSiteVerification = async ( token ) =>
	( await http.put( '/settings/site-verification', { token } ) ).data
		.siteVerification;

/**
 * Removes the pasted token; a token Quelora Cloud relays stays.
 *
 * @return {Promise<Object>} The token's state.
 */
export const removeSiteVerification = async () =>
	( await http.delete( '/settings/site-verification' ) ).data
		.siteVerification;
