/**
 * Background jobs (specs/admin-api.md §3.6, J1–J4). Ported unchanged from quelora-dashboard (src/api/jobs.js).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

/**
 * The jobs (J1).
 *
 * @return {Promise<Object>} The response body.
 */
export const getJobs = async () => {
	const response = await http.get( '/jobs' );
	return response.data;
};

/**
 * Changes a job (J3).
 *
 * @param {string} jobKey The job's key.
 * @param {Object} data   The changed fields.
 * @return {Promise<Object>} The response body.
 */
export const updateJob = async ( jobKey, data ) => {
	const response = await http.patch( `/jobs/${ jobKey }`, data );
	return response.data;
};

/**
 * Runs a job now (J4).
 *
 * @param {string} jobKey The job's key.
 * @return {Promise<Object>} The response body.
 */
export const triggerJob = async ( jobKey ) => {
	const response = await http.post( `/jobs/${ jobKey }/trigger` );
	return response.data;
};

/**
 * The job runs, paginated (J2).
 *
 * @param {Object} [filters]         Filters.
 * @param {string} [filters.jobName] One job.
 * @param {string} [filters.status]  One status.
 * @param {number} [filters.page]    Page, from 1.
 * @param {number} [filters.limit]   Page size.
 * @return {Promise<Object>} The response body.
 */
export const getJobLogs = async ( {
	jobName,
	status,
	page = 1,
	limit = 50,
} = {} ) => {
	const params = { page, limit };
	if ( jobName ) {
		params.jobName = jobName;
	}
	if ( status ) {
		params.status = status;
	}
	const response = await http.get( '/jobs/logs', { params } );
	return response.data;
};
