/**
 * What the Usage tab draws (stage 10, specs/usage-capacity.md §4.1), without React, so the unit tests read it: the
 * chart points with their least-squares trend, the outside services that have calls, and the units shown.
 *
 * SPDX-License-Identifier: MIT
 */

/** The outside services, in the order the API lists them (src/Infrastructure/Usage/ExternalSpend.php). */
export const SERVICES = Object.freeze( [
	'translation',
	'language',
	'giphy',
	'captcha',
	'moderation',
	'email',
	'push',
] );

/** The advice items, in their order (src/Admin/Usage/UsageAdvice.php). */
export const ADVICE = Object.freeze( [
	'object_cache',
	'real_cron',
	'optional_work',
	'cloud',
] );

/**
 * The least-squares line through a series, one value per point (rounded to two decimals); null for each point when
 * there are fewer than two points.
 *
 * @param {number[]} values The series.
 * @return {Array<?number>} The line's value at each point.
 */
export function trendLine( values ) {
	const n = values.length;
	if ( n < 2 ) {
		return values.map( () => null );
	}
	let sumX = 0;
	let sumY = 0;
	let sumXY = 0;
	let sumXX = 0;
	values.forEach( ( y, x ) => {
		const value = Number( y ) || 0;
		sumX += x;
		sumY += value;
		sumXY += x * value;
		sumXX += x * x;
	} );
	const slope = ( n * sumXY - sumX * sumY ) / ( n * sumXX - sumX * sumX );
	const intercept = ( sumY - slope * sumX ) / n;
	return values.map(
		( _, x ) => Math.round( ( intercept + slope * x ) * 100 ) / 100
	);
}

/**
 * The chart points of the API's days: each day with its totals and the trend of each charted value.
 *
 * @param {Array<Object>} days The API's `days`.
 * @return {Array<Object>} The points.
 */
export function usagePoints( days ) {
	const points = ( Array.isArray( days ) ? days : [] ).map( ( day ) => {
		const calls = day.calls || {};
		const services = Object.fromEntries(
			SERVICES.map( ( service ) => [ service, calls[ service ] || 0 ] )
		);
		return {
			date: day.date,
			reads: day.reads || 0,
			writes: day.writes || 0,
			requests: ( day.reads || 0 ) + ( day.writes || 0 ),
			timeMs: day.timeMs || 0,
			queries: day.queries || 0,
			memoryMb: Math.round( ( ( day.memoryKb || 0 ) / 1024 ) * 10 ) / 10,
			backlog: day.backlog || 0,
			lateMinutes:
				Math.round(
					( Math.max( day.overdue || 0, day.lateness || 0 ) / 60 ) *
						10
				) / 10,
			calls: SERVICES.reduce(
				( total, service ) => total + services[ service ],
				0
			),
			...services,
		};
	} );
	for ( const key of [ 'requests', 'timeMs', 'memoryMb', 'calls' ] ) {
		const line = trendLine( points.map( ( point ) => point[ key ] ) );
		points.forEach( ( point, index ) => {
			point[ `${ key }Trend` ] = line[ index ];
		} );
	}
	return points;
}

/**
 * The services with at least one call over the points, in SERVICES order.
 *
 * @param {Array<Object>} points The chart points.
 * @return {string[]} The services.
 */
export function activeServices( points ) {
	return SERVICES.filter( ( service ) =>
		points.some( ( point ) => point[ service ] > 0 )
	);
}

/**
 * Whether the points hold any measure.
 *
 * @param {Array<Object>} points The chart points.
 * @return {boolean} Whether something was measured.
 */
export function hasMeasures( points ) {
	return points.some(
		( point ) =>
			point.requests > 0 ||
			point.calls > 0 ||
			point.backlog > 0 ||
			point.lateMinutes > 0
	);
}

/**
 * Bytes as megabytes with one decimal; null for no limit (a negative value).
 *
 * @param {number} bytes The bytes.
 * @return {?number} Megabytes.
 */
export function megabytes( bytes ) {
	if ( typeof bytes !== 'number' || bytes < 0 ) {
		return null;
	}
	return Math.round( ( bytes / 1048576 ) * 10 ) / 10;
}
