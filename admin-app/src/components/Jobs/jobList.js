/**
 * Helpers of the jobs screen (specs/admin-ui-porting.md T18): the dates, durations and outputs of the runs, and the
 * parameters form of a job with a `configSchema`. Ported from quelora-dashboard (src/pages/JobsPage.jsx).
 *
 * SPDX-License-Identifier: MIT
 */

/** The run statuses the log filters by and colours (specs/admin-api.md J2). */
export const LOG_STATUSES = [ 'success', 'failed', 'running' ];

/** The log's page sizes. */
export const LOG_PAGE_SIZES = [ 25, 50, 100 ];

/** The log's page size before the user picks one (J2's default). */
export const DEFAULT_LOG_LIMIT = 50;

/** What an empty cell shows. */
export const EMPTY = '—';

const STATUS_COLOR = {
	success: 'success',
	failed: 'error',
	running: 'info',
};

/**
 * @param {string|null|undefined} status A run's status.
 * @return {string} The MUI colour of its chip.
 */
export function statusColor( status ) {
	return STATUS_COLOR[ status ] || 'default';
}

/**
 * @param {string|null|undefined} date An ISO date.
 * @return {string} The date in the browser's locale and time zone, or a dash.
 */
export function formatDate( date ) {
	if ( ! date ) {
		return EMPTY;
	}
	const parsed = new Date( date );

	return Number.isNaN( parsed.getTime() ) ? EMPTY : parsed.toLocaleString();
}

/**
 * @param {number|null|undefined} ms     A duration in milliseconds.
 * @param {string}                suffix The translated unit of milliseconds.
 * @return {string} `850 ms` under a second, `1.25 s` from there, or a dash.
 */
export function formatDuration( ms, suffix ) {
	if ( typeof ms !== 'number' || Number.isNaN( ms ) ) {
		return EMPTY;
	}
	if ( ms < 1000 ) {
		return `${ ms } ${ suffix }`;
	}

	return `${ ( ms / 1000 ).toFixed( 2 ) } s`;
}

/**
 * @param {Object|null|undefined} metadata A run's metadata.
 * @return {string} `key: value · …` of its set values, or an empty string.
 */
export function formatMetadata( metadata ) {
	if ( ! metadata || typeof metadata !== 'object' ) {
		return '';
	}

	return Object.entries( metadata )
		.filter( ( [ , value ] ) => value !== undefined && value !== null )
		.map( ( [ key, value ] ) => `${ key }: ${ value }` )
		.join( ' · ' );
}

/**
 * @param {Object|string|null|undefined} error A run's error: `{message, stack}` or a text.
 * @return {string} Its message, or an empty string.
 */
export function errorMessage( error ) {
	if ( typeof error === 'string' ) {
		return error;
	}

	return typeof error?.message === 'string' ? error.message : '';
}

/**
 * @param {Object} params The parameters.
 * @param {string} key    A schema key; `section.name` reads a nested value.
 * @return {unknown} The value, or undefined.
 */
export function getParamValue( params, key ) {
	const [ section, name ] = key.split( '.' );

	return name ? params?.[ section ]?.[ name ] : params?.[ section ];
}

/**
 * @param {Object}  params The parameters.
 * @param {string}  key    A schema key; `section.name` writes a nested value.
 * @param {unknown} value  The new value.
 * @return {Object} New parameters with the value set; the given ones are not changed.
 */
export function setParamValue( params, key, value ) {
	const [ section, name ] = key.split( '.' );
	if ( ! name ) {
		return { ...params, [ section ]: value };
	}

	return {
		...params,
		[ section ]: { ...( params?.[ section ] || {} ), [ name ]: value },
	};
}

/**
 * @param {Array<Object>|null|undefined} schema A job's `configSchema`.
 * @return {Array<[string, Array<Object>]>} Its fields grouped by section, in the order the sections first appear.
 */
export function schemaSections( schema ) {
	const sections = new Map();
	for ( const field of Array.isArray( schema ) ? schema : [] ) {
		if ( ! sections.has( field.section ) ) {
			sections.set( field.section, [] );
		}
		sections.get( field.section ).push( field );
	}

	return [ ...sections.entries() ];
}

/**
 * @param {Object} job A job of J1.
 * @return {boolean} Whether the job has parameters to edit.
 */
export function hasParams( job ) {
	return Array.isArray( job?.configSchema ) && job.configSchema.length > 0;
}
