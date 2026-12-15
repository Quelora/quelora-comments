/**
 * The Usage tab's logic (stage 10; admin-app/src/components/Usage/usageData.js): the least-squares trend of each
 * chart, the points built from the API's days, the services with calls and the units.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	ADVICE,
	activeServices,
	hasMeasures,
	megabytes,
	SERVICES,
	trendLine,
	usagePoints,
} from '../../../admin-app/src/components/Usage/usageData.js';

test( 'the trend is the least-squares line of the series', () => {
	assert.deepEqual( trendLine( [ 1, 2, 3, 4 ] ), [ 1, 2, 3, 4 ] );
	assert.deepEqual( trendLine( [ 2, 2, 2 ] ), [ 2, 2, 2 ] );
	assert.deepEqual( trendLine( [ 0, 10, 0, 10 ] ), [ 2, 4, 6, 8 ] );
	assert.deepEqual( trendLine( [ 5 ] ), [ null ], 'One point has no trend.' );
	assert.deepEqual( trendLine( [] ), [] );
} );

test( 'points carry the totals, the units and a trend per chart', () => {
	const points = usagePoints( [
		{
			date: '2026-12-01',
			reads: 100,
			writes: 20,
			timeMs: 12.5,
			queries: 4,
			memoryKb: 51200,
			overdue: 120,
			lateness: 600,
			backlog: 3,
			calls: { translation: 4, giphy: 1 },
		},
		{ date: '2026-12-02', reads: 300, writes: 40, calls: {} },
	] );

	assert.equal( points.length, 2 );
	assert.equal( points[ 0 ].requests, 120 );
	assert.equal( points[ 0 ].memoryMb, 50 );
	assert.equal( points[ 0 ].lateMinutes, 10, 'The longer of the two waits.' );
	assert.equal( points[ 0 ].calls, 5 );
	assert.equal( points[ 0 ].translation, 4 );
	assert.equal( points[ 0 ].push, 0 );
	assert.deepEqual(
		points.map( ( point ) => point.requestsTrend ),
		[ 120, 340 ]
	);
	assert.deepEqual( activeServices( points ), [ 'translation', 'giphy' ] );
	assert.equal( hasMeasures( points ), true );
	assert.equal(
		hasMeasures( usagePoints( [ { date: '2026-12-03' } ] ) ),
		false
	);
	assert.deepEqual( usagePoints( undefined ), [] );
} );

test( 'units and the fixed lists', () => {
	assert.equal( megabytes( 268435456 ), 256 );
	assert.equal( megabytes( -1 ), null, 'No limit.' );
	assert.deepEqual( ADVICE, [
		'object_cache',
		'real_cron',
		'optional_work',
		'cloud',
	] );
	assert.equal( SERVICES.length, 7 );
} );
