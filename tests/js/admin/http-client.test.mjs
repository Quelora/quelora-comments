/**
 * The admin API client (admin-app/src/platform/http/client.js): URLs with pretty and plain permalinks, dictionary expansion,
 * WordPress error normalization, the single retry after an expired nonce and the expired-session report.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	buildUrl,
	createHttpClient,
	expandDictionary,
	normalizeError,
} from '../../../admin-app/src/platform/http/client.js';

const PRETTY = 'https://example.test/wp-json/quelora/v1/admin/';
const PLAIN = 'https://example.test/?rest_route=/quelora/v1/admin/';
const AJAX = 'https://example.test/wp-admin/admin-ajax.php';

/**
 * A fetch double answering from a list, recording the calls.
 *
 * @param {Array<Object>} answers `{ status, body }` per call, in order.
 * @return {typeof fetch} The double, with `calls`.
 */
function fakeFetch( answers ) {
	const calls = [];
	const fetch = async ( url, init = {} ) => {
		calls.push( { url, init } );
		const answer = answers.shift();
		const text =
			typeof answer.body === 'string'
				? answer.body
				: JSON.stringify( answer.body );
		return new Response( text, { status: answer.status } );
	};
	fetch.calls = calls;
	return fetch;
}

function client( fetch, onSessionExpired = () => {} ) {
	return createHttpClient( {
		restRoot: PRETTY,
		nonce: 'aaaa111111',
		ajaxUrl: AJAX,
		fetch,
		onSessionExpired,
	} );
}

test( 'paths extend the REST root with pretty and plain permalinks', () => {
	assert.equal(
		buildUrl( PRETTY, '/client/posts', { page: 2, search: 'a b' } ),
		`${ PRETTY }client/posts?page=2&search=a+b`
	);
	assert.equal(
		buildUrl( PLAIN, '/client/posts', { page: 2 } ),
		'https://example.test/?rest_route=%2Fquelora%2Fv1%2Fadmin%2Fclient%2Fposts&page=2'
	);
	assert.equal(
		buildUrl( PLAIN, '/client/users/abc/ban?cid=local' ),
		'https://example.test/?rest_route=%2Fquelora%2Fv1%2Fadmin%2Fclient%2Fusers%2Fabc%2Fban&cid=local'
	);
	assert.equal(
		buildUrl( '/wp-json/quelora/v1/admin/', 'jobs', undefined, PRETTY ),
		'https://example.test/wp-json/quelora/v1/admin/jobs'
	);
} );

test( 'parameters are serialized as axios did', () => {
	const params = {
		cid: 'local',
		empty: '',
		skipped: null,
		missing: undefined,
		live: false,
		tags: [ 'a', 'b' ],
		from: new Date( Date.UTC( 2026, 11, 5, 14, 3, 22, 123 ) ),
	};
	assert.equal(
		buildUrl( PRETTY, '/stats/get', params ),
		`${ PRETTY }stats/get?cid=local&empty=&live=false&tags%5B%5D=a&tags%5B%5D=b&from=2026-12-05T14%3A03%3A22.123Z`
	);
	assert.equal(
		buildUrl( PRETTY, '/stats/get', new URLSearchParams( 'a=1&a=2' ) ),
		`${ PRETTY }stats/get?a=1&a=2`
	);
} );

test( 'dictionary-compressed bodies are expanded', async () => {
	assert.deepEqual(
		expandDictionary(
			{ a: [ { b: 1, c: { a: 'x' } } ], z: null },
			{ a: 'posts', b: 'likes', c: 'author' }
		),
		{ posts: [ { likes: 1, author: { posts: 'x' } } ], z: null }
	);

	const fetch = fakeFetch( [
		{
			status: 200,
			body: { dictionary: { 0: 'title' }, data: [ { 0: 'Hi' } ] },
		},
		{ status: 200, body: { success: true, data: { reports: [] } } },
	] );
	assert.deepEqual( ( await client( fetch ).get( '/x' ) ).data, [
		{ title: 'Hi' },
	] );
	assert.deepEqual(
		( await client( fetch ).get( '/y' ) ).data,
		{ success: true, data: { reports: [] } },
		'A body without a dictionary is left alone.'
	);
} );

test( 'WordPress errors carry their message as `error`', async () => {
	assert.deepEqual(
		normalizeError( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to do that.',
			data: { status: 403 },
		} ).error,
		'Sorry, you are not allowed to do that.'
	);
	assert.deepEqual(
		normalizeError( {
			success: false,
			error: 'Access denied',
			message: 'x',
		} ).error,
		'Access denied',
		'An `error` the API sent wins.'
	);

	const fetch = fakeFetch( [
		{ status: 403, body: { code: 'rest_forbidden', message: 'No.' } },
	] );
	await assert.rejects( client( fetch ).get( '/jobs' ), ( error ) => {
		assert.equal( error.response.status, 403 );
		assert.equal( error.response.data.error, 'No.' );
		return true;
	} );
} );

test( 'requests carry the nonce, cookies and a JSON body', async () => {
	const fetch = fakeFetch( [ { status: 200, body: { success: true } } ] );

	await client( fetch ).patch( '/jobs/purge', { enabled: true } );

	const [ { url, init } ] = fetch.calls;
	assert.equal( url, `${ PRETTY }jobs/purge` );
	assert.equal( init.method, 'PATCH' );
	assert.equal( init.credentials, 'same-origin' );
	assert.equal( init.headers[ 'X-WP-Nonce' ], 'aaaa111111' );
	assert.equal( init.headers[ 'Content-Type' ], 'application/json' );
	assert.equal( init.body, '{"enabled":true}' );
} );

test( 'a file slice and bytes are sent as they are', async () => {
	const fetch = fakeFetch( [
		{ status: 200, body: { success: true } },
		{ status: 200, body: { success: true } },
	] );
	const slice = new Blob( [ 'PK\u0003\u0004' ] ).slice( 0, 2 );
	const bytes = new Uint8Array( [ 80, 75 ] );

	await client( fetch ).post( '/cloud/import/chunk', slice, {
		params: { offset: 0 },
		headers: { 'Content-Type': 'application/octet-stream' },
	} );
	await client( fetch ).post( '/cloud/import/chunk', bytes );

	const [ first, second ] = fetch.calls;
	assert.equal( first.url, `${ PRETTY }cloud/import/chunk?offset=0` );
	assert.equal( first.init.body, slice, 'Not turned into JSON.' );
	assert.equal(
		first.init.headers[ 'Content-Type' ],
		'application/octet-stream'
	);
	assert.equal( second.init.body, bytes );
} );

test( 'an expired nonce is refreshed once and the request retried', async () => {
	const expired = {
		status: 403,
		body: {
			code: 'rest_cookie_invalid_nonce',
			message: 'Cookie check failed',
		},
	};
	const fetch = fakeFetch( [
		expired,
		{ status: 200, body: 'bbbb222222' },
		{ status: 200, body: { jobs: [] } },
		{ status: 200, body: { jobs: [ 1 ] } },
	] );
	const http = client( fetch );

	assert.deepEqual( ( await http.get( '/jobs' ) ).data, { jobs: [] } );
	assert.equal(
		fetch.calls[ 1 ].url,
		`${ AJAX }?action=rest-nonce`,
		'The nonce comes from admin-ajax.'
	);
	assert.equal( fetch.calls[ 2 ].init.headers[ 'X-WP-Nonce' ], 'bbbb222222' );
	await http.get( '/jobs' );
	assert.equal(
		fetch.calls[ 3 ].init.headers[ 'X-WP-Nonce' ],
		'bbbb222222',
		'Later requests use the fresh nonce.'
	);

	const again = fakeFetch( [
		expired,
		{ status: 200, body: 'cccc333333' },
		expired,
	] );
	await assert.rejects( client( again ).get( '/jobs' ), ( error ) => {
		assert.equal( error.response.data.code, 'rest_cookie_invalid_nonce' );
		return true;
	} );
	assert.equal( again.calls.length, 3, 'One retry only.' );
} );

test( 'an expired session is reported, without a redirect', async () => {
	let reports = 0;
	const onExpired = () => reports++;

	const anonymous = fakeFetch( [
		{ status: 401, body: { code: 'rest_forbidden', message: 'No.' } },
	] );
	await assert.rejects( client( anonymous, onExpired ).get( '/jobs' ) );
	assert.equal( reports, 1 );

	const loggedOut = fakeFetch( [
		{
			status: 403,
			body: { code: 'rest_cookie_invalid_nonce', message: 'x' },
		},
		{ status: 400, body: '0' },
	] );
	await assert.rejects( client( loggedOut, onExpired ).get( '/jobs' ) );
	assert.equal(
		reports,
		2,
		'admin-ajax gives no nonce to a logged-out user.'
	);

	const denied = fakeFetch( [
		{ status: 403, body: { code: 'rest_forbidden', message: 'No.' } },
	] );
	await assert.rejects( client( denied, onExpired ).get( '/jobs' ) );
	assert.equal(
		reports,
		2,
		'A missing capability is not an expired session.'
	);
} );

test( 'a network failure rejects without a response', async () => {
	const fetch = async () => {
		throw new TypeError( 'Failed to fetch' );
	};
	await assert.rejects( client( fetch ).get( '/jobs' ), ( error ) => {
		assert.equal( error.code, 'ERR_NETWORK' );
		assert.equal( error.response, undefined );
		return true;
	} );
} );
