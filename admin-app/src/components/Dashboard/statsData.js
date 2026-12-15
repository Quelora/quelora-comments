/**
 * What the dashboard and the analytics screens draw (specs/admin-ui-porting.md T16, T17): their default ranges, the
 * chart points and the time-of-day breakdowns of the hourly series of T1 and T3, and the token series of T4. Ported
 * from quelora-dashboard (src/components/Dashboard/StatsCharts.jsx, PostTimeChart.jsx, src/pages/PostStatsPage.jsx
 * and ModerationAnalyticsPage.jsx), where they were inline.
 *
 * Hour buckets are `YYYY-MM-DD HH` in the browser's time zone: api/stats.js converts the API's UTC hours.
 *
 * Port changes:
 * - The one-day chart keeps the hours of the range's own day. The original took that day from `toISOString()`, the
 *   UTC day, so east of UTC the chart of today was empty until the UTC day changed.
 * - The time-of-day breakdown counts each hour of the series in its own period. The original read the period from
 *   the chart's label, which for ranges of more than a day is a day number or a date (`04 10:00:00`,
 *   `2026-12-04`), so it put the hours in the wrong periods.
 * - The post chart has no simulated series: with no interactions it says so (the original drew made-up numbers,
 *   "Simulation Data"). Its day labels follow the interface language instead of always Spanish.
 * - The token chart's day labels read the API's day as it is; the original parsed it as UTC midnight and showed the
 *   day before west of UTC.
 * - The series colors are not here: they follow the user's admin color scheme (decision D79,
 *   platform/theme/chartColors.js).
 *
 * SPDX-License-Identifier: MIT
 */

/** A day, in milliseconds. */
export const DAY_MS = 24 * 60 * 60 * 1000;

/** The periods of the day, in order, each `[first hour, hour after the last]`. */
export const PERIODS = Object.freeze( {
	earlymorning: [ 0, 6 ],
	morning: [ 6, 12 ],
	afternoon: [ 12, 18 ],
	evening: [ 18, 24 ],
} );

/** The metrics of the post chart, `total` adding up the four others. */
export const POST_METRICS = Object.freeze( [
	'total',
	'likes',
	'comments',
	'replies',
	'shares',
] );

/** The most posts compared at once: each one is a request (T3) on every refresh. */
export const MAX_COMPARED = 5;

/** The analytics sections (`tab=analytics&section=…`), the first one the default. */
export const ANALYTICS_SECTIONS = Object.freeze( [ 'posts', 'moderation' ] );

/** The post list's first request, as the original's (most commented first). */
export const POST_STATS_LIST = Object.freeze( {
	limit: 10,
	sortBy: 'commentCount',
	sortOrder: 'desc',
	totalPosts: 0,
	totalPages: 0,
	currentPage: 1,
} );

/**
 * The days before today and today, from the start of the first to the end of today (local time).
 *
 * @param {number} days  Days before today; 0 for today alone.
 * @param {Date}   [now] The current time.
 * @return {{dateFrom: Date, dateTo: Date}} The range.
 */
export function lastDaysRange( days, now = new Date() ) {
	const dateFrom = new Date( now );
	dateFrom.setDate( dateFrom.getDate() - days );
	dateFrom.setHours( 0, 0, 0, 0 );
	const dateTo = new Date( now );
	dateTo.setHours( 23, 59, 59, 999 );
	return { dateFrom, dateTo };
}

/**
 * The analytics section of a route's `section` parameter: the default one for a missing or unknown value.
 *
 * @param {string|undefined} section The parameter.
 * @return {string} The section.
 */
export function analyticsSection( section ) {
	return ANALYTICS_SECTIONS.includes( section )
		? section
		: ANALYTICS_SECTIONS[ 0 ];
}

/**
 * A date's day in local time, `YYYY-MM-DD`.
 *
 * @param {Date} date The date.
 * @return {string} The day.
 */
export function localDay( date ) {
	const pad = ( value ) => String( value ).padStart( 2, '0' );
	return `${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad(
		date.getDate()
	) }`;
}

/**
 * The length of a range in days; 0 without one.
 *
 * @param {{dateFrom: ?Date, dateTo: ?Date}} range The range.
 * @return {number} Days.
 */
export function rangeDays( { dateFrom, dateTo } ) {
	return dateFrom && dateTo ? ( dateTo - dateFrom ) / DAY_MS : 0;
}

/**
 * How the dashboard's charts group a range: by hour of one day, by hour with the day (up to two days), or by day.
 *
 * @param {{dateFrom: ?Date, dateTo: ?Date}} range The range.
 * @return {'hour'|'hourWithDay'|'day'} The grouping.
 */
export function axisFormat( range ) {
	const days = rangeDays( range );
	if ( days <= 1 ) {
		return 'hour';
	}
	return days <= 2 ? 'hourWithDay' : 'day';
}

/**
 * An axis label of the dashboard's charts: a day shows as `MM-DD`, an hour as it is.
 *
 * @param {string} value  The point's label.
 * @param {string} format The grouping (axisFormat).
 * @return {string} The label.
 */
export function axisLabel( value, format ) {
	return format === 'day' ? value.split( '-' ).slice( 1 ).join( '-' ) : value;
}

/**
 * The period of the day of an hour.
 *
 * @param {number} hour 0 to 23.
 * @return {string} A key of PERIODS.
 */
export function periodOf( hour ) {
	return (
		Object.keys( PERIODS ).find(
			( period ) =>
				hour >= PERIODS[ period ][ 0 ] && hour < PERIODS[ period ][ 1 ]
		) || 'evening'
	);
}

/**
 * The hour of a bucket, or NaN.
 *
 * @param {string} dateHour `YYYY-MM-DD HH`.
 * @return {number} The hour.
 */
const hourOf = ( dateHour ) =>
	parseInt( String( dateHour || '' ).split( ' ' )[ 1 ], 10 );

/**
 * A point of the dashboard's charts from an hour of T1.
 *
 * @param {string} label The point's label.
 * @param {Object} stat  The hour.
 * @return {Object} The point.
 */
const pointOf = ( label, stat ) => ( {
	hour: label,
	likes: stat.likesAdded || 0,
	shares: stat.sharesAdded || 0,
	comments: stat.commentsAdded || 0,
	replies: stat.repliesAdded || 0,
	fullDate: stat.dateHour,
} );

/**
 * The share of each period of the day in the four counts of the dashboard's hours, as percentages with one
 * decimal (strings, 0 when nothing was counted), as the original's.
 *
 * @param {Array<Object>} hours T1 hours.
 * @return {Object<string, {likes: string|number, shares: string|number, comments: string|number,
 *                          replies: string|number, hours: number}>} The breakdown, by period.
 */
export function dashboardBreakdown( hours ) {
	const counts = [ 'likes', 'shares', 'comments', 'replies' ];
	const breakdown = Object.fromEntries(
		Object.keys( PERIODS ).map( ( period ) => [
			period,
			{ likes: 0, shares: 0, comments: 0, replies: 0, hours: 0 },
		] )
	);
	const total = { likes: 0, shares: 0, comments: 0, replies: 0 };
	hours.forEach( ( stat ) => {
		const hour = hourOf( stat.dateHour );
		if ( ! Number.isFinite( hour ) ) {
			return;
		}
		const point = pointOf( '', stat );
		const period = breakdown[ periodOf( hour ) ];
		counts.forEach( ( count ) => {
			period[ count ] += point[ count ];
			total[ count ] += point[ count ];
		} );
		period.hours += 1;
	} );
	Object.values( breakdown ).forEach( ( period ) => {
		counts.forEach( ( count ) => {
			period[ count ] = total[ count ]
				? ( ( period[ count ] / total[ count ] ) * 100 ).toFixed( 1 )
				: 0;
		} );
	} );
	return breakdown;
}

/**
 * The dashboard's chart points and time-of-day breakdown from T1's hours:
 * - a range of a day or less: one point per hour of its first day, `HH:00`, up to the current hour for today;
 * - up to two days: one point per hour with data, `DD HH:00`;
 * - longer: one point per day with data, `YYYY-MM-DD`, adding up its hours.
 *
 * @param {Array<Object>}                    statsByHour T1 hours, in local time.
 * @param {{dateFrom: ?Date, dateTo: ?Date}} range       The range shown.
 * @param {Date}                             [now]       The current time.
 * @return {{chartData: Array<Object>, timeBreakdown: Object}} The points and the breakdown.
 */
export function dashboardChartData( statsByHour, range, now = new Date() ) {
	const hours = Array.isArray( statsByHour ) ? statsByHour : [];
	const format = axisFormat( range );

	if ( format === 'hour' ) {
		const day = range.dateFrom
			? new Date( range.dateFrom )
			: new Date( now );
		const dayStr = localDay( day );
		const lastHour = dayStr === localDay( now ) ? now.getHours() + 1 : 24;
		const byHour = new Map();
		for ( let i = 0; i < lastHour; i++ ) {
			const label = `${ String( i ).padStart( 2, '0' ) }:00`;
			const start = new Date( day );
			start.setHours( i, 0, 0, 0 );
			byHour.set( label, {
				...pointOf( label, {} ),
				fullDate: start.toISOString(),
			} );
		}
		const shown = hours.filter( ( stat ) => {
			const [ date, hour ] = stat.dateHour.split( ' ' );
			const label = `${ hour }:00`;
			if ( date !== dayStr || ! byHour.has( label ) ) {
				return false;
			}
			byHour.set( label, pointOf( label, stat ) );
			return true;
		} );
		return {
			chartData: [ ...byHour.values() ],
			timeBreakdown: dashboardBreakdown( shown ),
		};
	}

	if ( format === 'hourWithDay' ) {
		return {
			chartData: hours.map( ( stat ) => {
				const [ date, hour ] = stat.dateHour.split( ' ' );
				return pointOf(
					`${ date.split( '-' )[ 2 ] } ${ hour }:00`,
					stat
				);
			} ),
			timeBreakdown: dashboardBreakdown( hours ),
		};
	}

	const byDay = new Map();
	hours.forEach( ( stat ) => {
		const date = stat.dateHour.split( ' ' )[ 0 ];
		const point = byDay.get( date ) || {
			hour: date,
			likes: 0,
			shares: 0,
			comments: 0,
			replies: 0,
		};
		const add = pointOf( date, stat );
		[ 'likes', 'shares', 'comments', 'replies' ].forEach( ( count ) => {
			point[ count ] += add[ count ];
		} );
		byDay.set( date, point );
	} );
	return {
		chartData: [ ...byDay.values() ],
		timeBreakdown: dashboardBreakdown( hours ),
	};
}

/**
 * The value of a metric of the post chart in an hour of T3.
 *
 * @param {Object} stat   The hour.
 * @param {string} metric A key of POST_METRICS.
 * @return {number} The value.
 */
export function metricValue( stat, metric ) {
	if ( metric === 'total' ) {
		return (
			( stat.likesAdded || 0 ) +
			( stat.commentsAdded || 0 ) +
			( stat.repliesAdded || 0 ) +
			( stat.sharesAdded || 0 )
		);
	}
	return stat[ `${ metric }Added` ] || 0;
}

/**
 * The post chart's points: one per hour in which a compared post had interactions, ascending, with each post's
 * value of the metric under its entity. A single point is drawn twice, so the line chart shows a line.
 *
 * @param {Object<string, Object>}  analyzed  T3 answers, by entity.
 * @param {Object<string, string>}  titles    Post titles, by entity.
 * @param {string}                  metric    A key of POST_METRICS.
 * @param {(day: string) => string} formatDay Formats a `YYYY-MM-DD` day for the axis.
 * @return {Array<Object>} The points.
 */
export function postChartData( analyzed, titles, metric, formatDay ) {
	const byHour = new Map();
	Object.entries( analyzed ).forEach( ( [ entity, answer ] ) => {
		const hours = answer?.postStatsByHour;
		if ( ! Array.isArray( hours ) ) {
			return;
		}
		hours.forEach( ( stat ) => {
			const [ day, hour ] = stat.dateHour.split( ' ' );
			const point = byHour.get( stat.dateHour ) || {
				key: stat.dateHour,
				label: `${ formatDay( day ) } ${ hour }h`,
				date: day,
				hour,
			};
			point[ entity ] =
				( point[ entity ] || 0 ) + metricValue( stat, metric );
			point[ `${ entity }_title` ] = titles[ entity ] || entity;
			byHour.set( stat.dateHour, point );
		} );
	} );
	const data = [ ...byHour.values() ].sort( ( a, b ) =>
		a.key.localeCompare( b.key )
	);
	if ( data.length === 1 ) {
		return [
			...data,
			{
				...data[ 0 ],
				key: `${ data[ 0 ].key } `,
				label: `${ data[ 0 ].label } `,
			},
		];
	}
	return data;
}

/**
 * The share of each period of the day in a metric of the compared posts' hours: `{ total, hours, percent }` per
 * period, the percentage with one decimal (a string, 0 when nothing was counted), as the original's.
 *
 * @param {Array<Object>} hours  T3 hours of every compared post.
 * @param {string}        metric A key of POST_METRICS.
 * @return {Object<string, {total: number, hours: number, percent: string|number}>} The breakdown, by period.
 */
export function postBreakdown( hours, metric ) {
	const breakdown = Object.fromEntries(
		Object.keys( PERIODS ).map( ( period ) => [
			period,
			{ total: 0, hours: 0 },
		] )
	);
	let total = 0;
	hours.forEach( ( stat ) => {
		const hour = hourOf( stat.dateHour );
		// As the original: an hour that cannot be read counts in the morning.
		const period =
			breakdown[ Number.isFinite( hour ) ? periodOf( hour ) : 'morning' ];
		const value = metricValue( stat, metric );
		period.total += value;
		period.hours += 1;
		total += value;
	} );
	Object.values( breakdown ).forEach( ( period ) => {
		period.percent = total
			? ( ( period.total / total ) * 100 ).toFixed( 1 )
			: 0;
	} );
	return breakdown;
}

/**
 * The post chart's vertical scale: from 0 to a round number above the largest value, as the original's.
 *
 * @param {Array<Object>} data     The points (postChartData).
 * @param {Array<string>} entities The compared posts.
 * @return {[number, number]} The domain.
 */
export function postYDomain( data, entities ) {
	const values = data.flatMap( ( point ) =>
		entities.map( ( entity ) => point[ entity ] || 0 )
	);
	const max = values.length ? Math.max( ...values ) : 0;
	if ( max > 100 ) {
		return [ 0, Math.ceil( max / 50 ) * 50 + 50 ];
	}
	if ( max > 20 ) {
		return [ 0, Math.ceil( max / 10 ) * 10 + 10 ];
	}
	return max > 0 ? [ 0, Math.ceil( max / 5 ) * 5 + 5 ] : [ 0, 5 ];
}

/**
 * The sort after a click on a column of the post list: the same column turns from ascending to descending, any
 * other click sorts ascending, back to the first page.
 *
 * @param {{sortBy: string, sortOrder: string}} pagination The current sort.
 * @param {string}                              column     The clicked column.
 * @return {{sortBy: string, sortOrder: string, currentPage: number}} The new sort.
 */
export function nextSort( pagination, column ) {
	const isAsc =
		pagination.sortBy === column && pagination.sortOrder === 'asc';
	return {
		sortBy: column,
		sortOrder: isAsc ? 'desc' : 'asc',
		currentPage: 1,
	};
}

/**
 * The posts compared after a page of the list loaded: the current ones while one of them is on the page (or a
 * later page shows), else the most commented post of the page, as the original.
 *
 * @param {Array<Object>} rows     The page's posts (T2 `data`).
 * @param {Array<string>} selected The compared entities.
 * @param {number}        page     The page number.
 * @return {Array<string>} The entities to compare.
 */
export function comparedAfterLoad( rows, selected, page ) {
	if ( rows.length === 0 ) {
		return [];
	}
	const onPage = selected.some( ( entity ) =>
		rows.some( ( row ) => row.entity === entity )
	);
	if ( selected.length > 0 && ( onPage || page !== 1 ) ) {
		return selected;
	}
	const mostCommented = [ ...rows ].sort(
		( a, b ) => ( b.commentCount || 0 ) - ( a.commentCount || 0 )
	)[ 0 ];
	return [ mostCommented.entity ];
}

/**
 * The compared posts after a click on a row: removed when compared, else added, up to MAX_COMPARED.
 *
 * @param {Array<string>} selected The compared entities.
 * @param {string}        entity   The clicked post.
 * @return {{selected: Array<string>, refused: boolean}} The new selection; `refused` when the post was not added
 *                                                       because MAX_COMPARED are compared already.
 */
export function toggleCompared( selected, entity ) {
	if ( selected.includes( entity ) ) {
		return {
			selected: selected.filter( ( id ) => id !== entity ),
			refused: false,
		};
	}
	if ( selected.length >= MAX_COMPARED ) {
		return { selected, refused: true };
	}
	return { selected: [ ...selected, entity ], refused: false };
}

/**
 * The token chart's points from T4's `timeSeries`.
 *
 * @param {Array<Object>|undefined} series The days.
 * @return {Array<{date: string, promptTokens: number, completionTokens: number, totalTokens: number}>} The points.
 */
export function tokenChartData( series ) {
	if ( ! Array.isArray( series ) ) {
		return [];
	}
	return series.map( ( day ) => ( {
		date: day.date,
		promptTokens: day.promptTokens || 0,
		completionTokens: day.completionTokens || 0,
		totalTokens: day.totalTokens || 0,
	} ) );
}

/**
 * The token pie's slices from T4's `byTask`: a list, or an object by task as some original versions answered.
 *
 * @param {Array<Object>|Object|undefined} byTask The tasks.
 * @return {Array<{_id: string, totalTokens: number}>} The slices.
 */
export function taskSlices( byTask ) {
	if ( Array.isArray( byTask ) ) {
		return byTask;
	}
	if ( byTask && typeof byTask === 'object' ) {
		return Object.entries( byTask ).map( ( [ key, value ] ) => ( {
			_id: key,
			totalTokens: value?.totalTokens || 0,
		} ) );
	}
	return [];
}

/**
 * A `YYYY-MM-DD` day as the token chart's axis shows it, `M/D`.
 *
 * @param {string} day The day.
 * @return {string} The label.
 */
export function shortDay( day ) {
	const [ , month, date ] = String( day ).split( '-' );
	return month && date ? `${ Number( month ) }/${ Number( date ) }` : day;
}
