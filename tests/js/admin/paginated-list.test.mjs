/**
 * usePaginatedList (admin-app/src/hooks/usePaginatedList.js, specs/admin-ui-porting.md T7): the site's pseudo-cid,
 * the request parameters, sorting, the debounced text filter, the return to the first page on any filter change,
 * and the list contract (`dataKey`, `paginationKey`, `totalItems`).
 */
import { afterEach, beforeEach, mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { renderHook } from './support/react-hooks.mjs';
import usePaginatedList from '../../../admin-app/src/hooks/usePaginatedList.js';

/**
 * Lets pending promise callbacks run.
 */
const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) );

/**
 * An API function double that records its calls and answers a page of `count` items out of `total`.
 *
 * @param {Object} [answer] Body to answer with; defaults to a posts page.
 * @return {((params: Object) => Promise<Object>) & {calls: Object[]}} The double, with `calls`.
 */
function api( answer ) {
	const calls = [];
	const fn = async ( cid, params ) => {
		calls.push( { cid, params } );
		return (
			answer ?? {
				posts: [ { _id: 'a' }, { _id: 'b' } ],
				pagination: { totalItems: 42 },
			}
		);
	};
	fn.calls = calls;
	return fn;
}

beforeEach( () =>
	mock.timers.enable( { apis: [ 'setTimeout', 'setInterval' ] } )
);
afterEach( () => mock.timers.reset() );

test( 'loads the first page for the site with the default filters', async () => {
	const fetch = api();
	const { result } = renderHook( () => usePaginatedList( fetch, null ) );
	await settle();

	assert.deepEqual( fetch.calls, [
		{
			cid: 'local',
			params: {
				page: 1,
				limit: 10,
				search: '',
				sort: 'created_at',
				order: 'desc',
			},
		},
	] );
	assert.deepEqual( result.current.data, [ { _id: 'a' }, { _id: 'b' } ] );
	assert.equal( result.current.pagination.total, 42 );
	assert.equal( result.current.loading, false );
	assert.equal( result.current.selectedCid, 'local' );
} );

test( 'maps the list and its totalItems from the configured keys, top level or under data', async () => {
	const top = api( { reports: [ { id: 1 } ], meta: { totalItems: 7 } } );
	const a = renderHook( () =>
		usePaginatedList( top, 'local', {
			dataKey: 'reports',
			paginationKey: 'meta',
		} )
	);
	await settle();
	assert.deepEqual( a.result.current.data, [ { id: 1 } ] );
	assert.equal( a.result.current.pagination.total, 7 );

	const nested = api( {
		success: true,
		data: { users: [ { author: 'x' } ], pagination: { totalItems: 3 } },
	} );
	const b = renderHook( () =>
		usePaginatedList( nested, 'local', { dataKey: 'users' } )
	);
	await settle();
	assert.deepEqual( b.result.current.data, [ { author: 'x' } ] );
	assert.equal( b.result.current.pagination.total, 3 );

	const empty = api( { success: true } );
	const c = renderHook( () => usePaginatedList( empty, 'local' ) );
	await settle();
	assert.deepEqual( c.result.current.data, [] );
	assert.equal( c.result.current.pagination.total, 0 );
} );

test( 'sorts by a column, reverses on the same column and goes back to the first page', async () => {
	const fetch = api();
	const { result } = renderHook( () => usePaginatedList( fetch, 'local' ) );
	await settle();
	result.current.handlePageChange( null, 3 );
	await settle();
	assert.equal( fetch.calls.at( -1 ).params.page, 4 );

	result.current.handleSortChange( 'title' );
	await settle();
	assert.deepEqual(
		[
			fetch.calls.at( -1 ).params.sort,
			fetch.calls.at( -1 ).params.order,
			fetch.calls.at( -1 ).params.page,
		],
		[ 'title', 'desc', 1 ]
	);

	result.current.handleSortChange( 'title' );
	await settle();
	assert.equal( fetch.calls.at( -1 ).params.order, 'asc' );
	result.current.handleSortChange( 'title' );
	await settle();
	assert.equal( fetch.calls.at( -1 ).params.order, 'desc' );

	result.current.handleOrderToggle();
	await settle();
	assert.equal( fetch.calls.at( -1 ).params.order, 'asc' );
} );

test( 'debounces the text filter by 500 ms and then loads the first page once', async () => {
	const fetch = api();
	const { result } = renderHook( () => usePaginatedList( fetch, 'local' ) );
	await settle();
	result.current.handlePageChange( null, 2 );
	await settle();
	const before = fetch.calls.length;

	result.current.handleDebouncedFilterChange( 'search', 'he' );
	mock.timers.tick( 300 );
	result.current.handleDebouncedFilterChange( 'search', 'hello' );
	mock.timers.tick( 499 );
	await settle();
	assert.equal( result.current.tempInputs.search, 'hello' );
	assert.equal(
		fetch.calls.length,
		before,
		'Nothing before 500 ms of quiet.'
	);

	mock.timers.tick( 1 );
	await settle();
	assert.equal( fetch.calls.length, before + 1, 'One request.' );
	assert.equal( fetch.calls.at( -1 ).params.search, 'hello' );
	assert.equal( fetch.calls.at( -1 ).params.page, 1 );
	assert.equal( result.current.filters.search, 'hello' );
} );

test( 'any filter change and a new page size go back to the first page', async () => {
	const fetch = api();
	const { result } = renderHook( () =>
		usePaginatedList( fetch, 'local', { filters: { category: '' } } )
	);
	await settle();
	result.current.handlePageChange( null, 5 );
	await settle();

	result.current.handleFilterChange( 'category', 'News' );
	await settle();
	assert.deepEqual(
		[
			fetch.calls.at( -1 ).params.category,
			fetch.calls.at( -1 ).params.page,
		],
		[ 'News', 1 ]
	);

	result.current.handlePageChange( null, 2 );
	await settle();
	result.current.handleLimitChange( { target: { value: '25' } } );
	await settle();
	assert.deepEqual(
		[ fetch.calls.at( -1 ).params.limit, fetch.calls.at( -1 ).params.page ],
		[ 25, 1 ]
	);
} );

test( 'shows the API error and reloads on forceRefresh', async () => {
	let fail = true;
	const calls = [];
	const fetch = async ( cid, params ) => {
		calls.push( params );
		if ( fail ) {
			throw { response: { data: { error: 'Access denied' } } };
		}
		return { posts: [ { _id: 'a' } ], pagination: { totalItems: 1 } };
	};
	const { result } = renderHook( () => usePaginatedList( fetch, 'local' ) );
	await settle();
	assert.equal( result.current.error, 'Access denied' );
	assert.deepEqual( result.current.data, [] );

	fail = false;
	result.current.forceRefresh();
	await settle();
	assert.equal( calls.length, 2 );
	assert.equal( result.current.error, null );
	assert.equal( result.current.pagination.total, 1 );
} );

test( 'drops a response that arrives after a newer request', async () => {
	const pending = [];
	const fetch = ( cid, params ) =>
		new Promise( ( resolve ) => pending.push( { params, resolve } ) );
	const { result } = renderHook( () => usePaginatedList( fetch, 'local' ) );
	result.current.handleFilterChange( 'search', 'new' );
	await settle();
	assert.equal( pending.length, 2 );

	pending[ 1 ].resolve( { posts: [ 'new' ], pagination: { totalItems: 1 } } );
	await settle();
	pending[ 0 ].resolve( { posts: [ 'old' ], pagination: { totalItems: 9 } } );
	await settle();

	assert.deepEqual( result.current.data, [ 'new' ] );
	assert.equal( result.current.pagination.total, 1 );
	assert.equal( result.current.loading, false );
} );
