/**
 * What the plugin costs the server (stage 10, specs/usage-capacity.md §4.1): the Usage tab's one route.
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The last 90 days of usage, the hosting facts and the advice (`GET /admin/usage`).
 *
 * @return {Promise<Object>} The response body.
 */
export const getUsage = async () => {
	const response = await http.get( '/usage' );
	return response.data;
};

/**
 * The addresses with the most anonymous comment list reads (`GET /admin/usage/readers`, stage 10.4).
 *
 * @param {string} range `hour`, `day` or `week`.
 * @return {Promise<Object>} `{ window, since, retentionSeconds, counting, windows, readers }`.
 */
export const getTopReaders = async ( range ) => {
	const response = await http.get( '/usage/readers', {
		params: { window: range },
	} );
	return response.data;
};
