/**
 * The import of native WordPress comments (task 4.8), offered by the setup wizard's last step: the status screen's
 * import as two admin routes.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The import's state and progress (`GET /admin/native-import`).
 *
 * @return {Promise<Object>} `{ available, state, importable, imported, skipped, remaining, statusUrl }`.
 */
export const getNativeImport = async () => {
	const response = await http.get( '/native-import' );
	return response.data;
};

/**
 * Queues the import (`POST /admin/native-import`).
 *
 * @return {Promise<Object>} `{ result: 'queued'|'already', ...state }`; rejects with the response's `code`
 *                           (`unavailable`, `failed`) or `failed`.
 */
export const startNativeImport = async () => {
	try {
		const response = await http.post( '/native-import' );
		return response.data;
	} catch ( error ) {
		throw error.response?.data?.code || 'failed';
	}
};
