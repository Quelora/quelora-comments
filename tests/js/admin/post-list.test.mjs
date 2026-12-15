/**
 * The posts and trash screens' logic (specs/admin-ui-porting.md T12; admin-app/src/components/Posts/postList.js,
 * hooks/usePostModal.js, api/posts.js): the cell texts, the requests their lists send through usePaginatedList and
 * getClientPosts for search, category, sort and pages, the trash and restore requests, and the post dialog's mode.
 */
import { afterEach, beforeEach, mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { renderHook } from './support/react-hooks.mjs';

const ORIGIN = 'http://example.test';

// The app's HTTP client reads the page's URL and the bootstrap object when it loads.
globalThis.location = {
	href: `${ ORIGIN }/wp-admin/admin.php?page=quelora-comments`,
};
globalThis.window = {
	QueloraCommentsAdmin: {
		restRoot: '/wp-json/quelora/v1/admin/',
		nonce: 'abc123',
	},
};

const {
	categoryOf,
	cleanTextInput,
	errorText,
	POSTS_LIST,
	shortReference,
	TRASH_LIST,
	trashedAt,
} = await import( '../../../admin-app/src/components/Posts/postList.js' );
const { getClientPosts, movePostToTrash, restorePostFromTrash } =
	await import( '../../../admin-app/src/api/posts.js' );
const { default: usePaginatedList } =
	await import( '../../../admin-app/src/hooks/usePaginatedList.js' );
const { default: usePostModal } =
	await import( '../../../admin-app/src/hooks/usePostModal.js' );

/**
 * Lets pending promise callbacks run.
 */
const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) );

/** Requests sent through the app's HTTP client: `{ url, method, body }`. */
let sent = [];

beforeEach( () => {
	sent = [];
	globalThis.fetch = async ( url, init ) => {
		sent.push( {
			url: new URL( url ),
			method: init.method,
			body: init.body ? JSON.parse( init.body ) : undefined,
		} );
		return new Response(
			JSON.stringify( {
				success: true,
				data: { posts: [], pagination: { totalItems: 0 } },
			} ),
			{ status: 200, headers: { 'Content-Type': 'application/json' } }
		);
	};
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
} );

afterEach( () => mock.timers.reset() );

/**
 * The query of a sent request, as an object.
 *
 * @param {Object} request A sent request.
 * @return {Object<string, string>} Its parameters.
 */
const queryOf = ( request ) => Object.fromEntries( request.url.searchParams );

test( 'cells: category, reference and the trash date', () => {
	assert.equal(
		cleanTextInput( '  Sports & <b>News</b>!  ' ),
		'Sports  bNewsb'
	);
	assert.equal( cleanTextInput( 'x'.repeat( 40 ) ), 'x'.repeat( 30 ) );
	assert.equal( cleanTextInput( null ), '' );
	assert.equal(
		categoryOf( { config: { category: 'Opinión' } } ),
		'Opinión'
	);
	assert.equal( categoryOf( { config: { category: '<>' } } ), 'General' );
	assert.equal( categoryOf( {} ), 'General' );
	assert.equal( shortReference( 'https://example.test/a-post' ), '...-post' );
	assert.equal( shortReference( undefined ), '--' );
	assert.equal(
		trashedAt( {
			deleted_at: '2026-12-01T00:00:00.000Z',
			created_at: 'x',
		} ),
		'2026-12-01T00:00:00.000Z'
	);
	assert.equal( trashedAt( { deleted_at: null, created_at: 'x' } ), 'x' );
} );

test( 'a failed request shows the API message, else the screen’s own', () => {
	assert.equal(
		errorText(
			{ response: { data: { error: 'Post not found' } } },
			'Fallback'
		),
		'Post not found'
	);
	assert.equal(
		errorText( new Error( 'Network Error' ), 'Fallback' ),
		'Fallback'
	);
	assert.equal(
		errorText( { response: { data: '' } }, 'Fallback' ),
		'Fallback'
	);
} );

test( 'the posts list asks P1 for active posts, newest first', async () => {
	renderHook( () => usePaginatedList( getClientPosts, null, POSTS_LIST ) );
	await settle();

	assert.equal( sent.length, 1 );
	assert.equal(
		sent[ 0 ].url.pathname,
		'/wp-json/quelora/v1/admin/client/posts'
	);
	assert.deepEqual( queryOf( sent[ 0 ] ), {
		page: '1',
		limit: '10',
		search: '',
		sort: 'created_at',
		order: 'desc',
		deleted: 'false',
		cid: 'local',
	} );
} );

test( 'the trash asks P1 for trashed posts, most recently trashed first', async () => {
	renderHook( () => usePaginatedList( getClientPosts, null, TRASH_LIST ) );
	await settle();

	assert.deepEqual( queryOf( sent[ 0 ] ), {
		page: '1',
		limit: '10',
		search: '',
		sort: 'deleted_at',
		order: 'desc',
		deleted: 'true',
		cid: 'local',
	} );
} );

test( 'search and category are sent after the pause, from the first page', async () => {
	const { result } = renderHook( () =>
		usePaginatedList( getClientPosts, null, POSTS_LIST )
	);
	await settle();
	result.current.handlePageChange( null, 2 );
	await settle();
	assert.equal( queryOf( sent.at( -1 ) ).page, '3' );

	result.current.handleDebouncedFilterChange( 'search', 'week' );
	result.current.handleDebouncedFilterChange(
		'category',
		cleanTextInput( 'Travel!' )
	);
	await settle();
	const before = sent.length;
	mock.timers.tick( 500 );
	await settle();

	assert.equal( sent.length, before + 1, 'One request after the pause.' );
	const query = queryOf( sent.at( -1 ) );
	assert.equal( query.category, 'Travel' );
	assert.equal( query.page, '1' );
} );

test( 'a column header sorts by its field and a second click reverses it; pages follow', async () => {
	const { result } = renderHook( () =>
		usePaginatedList( getClientPosts, null, POSTS_LIST )
	);
	await settle();

	result.current.handleSortChange( 'commentsCount' );
	await settle();
	assert.equal( queryOf( sent.at( -1 ) ).sort, 'commentsCount' );
	assert.equal( queryOf( sent.at( -1 ) ).order, 'desc' );

	result.current.handleSortChange( 'commentsCount' );
	await settle();
	assert.equal( queryOf( sent.at( -1 ) ).order, 'asc' );

	result.current.handleLimitChange( { target: { value: '25' } } );
	await settle();
	result.current.handlePageChange( null, 1 );
	await settle();
	assert.deepEqual(
		[ queryOf( sent.at( -1 ) ).limit, queryOf( sent.at( -1 ) ).page ],
		[ '25', '2' ]
	);
} );

test( 'trash and restore send the entity and the site’s cid to P4 and P5', async () => {
	await movePostToTrash( 'ignored', 'f1f1f1f1f1f1f1f1f1f10004' );
	await restorePostFromTrash( 'ignored', 'f1f1f1f1f1f1f1f1f1f10004' );

	assert.deepEqual(
		sent.map( ( request ) => [
			request.method,
			request.url.pathname,
			request.body,
		] ),
		[
			[
				'PATCH',
				'/wp-json/quelora/v1/admin/client/trash',
				{ entity: 'f1f1f1f1f1f1f1f1f1f10004', cid: 'local' },
			],
			[
				'PATCH',
				'/wp-json/quelora/v1/admin/client/restore',
				{ entity: 'f1f1f1f1f1f1f1f1f1f10004', cid: 'local' },
			],
		]
	);
} );

test( 'the post dialog edits a post with an entity', async () => {
	const { result } = renderHook( () => usePostModal() );
	assert.equal( result.current.isOpen, false );
	assert.equal( result.current.mode, 'create' );

	result.current.openModal( { entity: 'f1f1f1f1f1f1f1f1f1f10004' } );
	await settle();
	assert.equal( result.current.isOpen, true );
	assert.equal( result.current.mode, 'edit' );

	result.current.closeModal();
	await settle();
	assert.equal( result.current.isOpen, false );
	assert.equal( result.current.currentPost, null );
} );
