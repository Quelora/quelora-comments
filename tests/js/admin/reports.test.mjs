/**
 * The reports screen's logic (specs/admin-ui-porting.md T14; admin-app/src/components/Reports/reportList.js,
 * api/reports.js, api/users.js): the type summary, the facts each row and action depend on, and the requests of the
 * queue, resolve, hide, unhide, ban and unban, and the comments held for approval (stage 11.3, M7–M9).
 */
import { afterEach, beforeEach, test } from 'node:test';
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
	CONFIRM_TEXT_LENGTH,
	MAX_REASON_LENGTH,
	REPORTS_LIST,
	reportFacts,
	reportTypeCounts,
} = await import( '../../../admin-app/src/components/Reports/reportList.js' );
const {
	approveComment,
	getCommentAudio,
	getHeldComments,
	getReports,
	hideComment,
	resolveReport,
	unhideComment,
} = await import( '../../../admin-app/src/api/reports.js' );
const { banUser, unbanUser } =
	await import( '../../../admin-app/src/api/users.js' );
const { default: usePaginatedList } =
	await import( '../../../admin-app/src/hooks/usePaginatedList.js' );

/**
 * Lets pending promise callbacks run.
 */
const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) );

/** Requests sent through the app's HTTP client: `{ url, method, body }`. */
let sent = [];
/** The next answer: `{ status, body }`. */
let answer;

beforeEach( () => {
	sent = [];
	answer = { status: 200, body: { success: true } };
	globalThis.fetch = async ( url, init ) => {
		sent.push( {
			url: new URL( url ),
			method: init.method,
			body: init.body === undefined ? undefined : JSON.parse( init.body ),
		} );
		return new Response( JSON.stringify( answer.body ), {
			status: answer.status,
			headers: { 'Content-Type': 'application/json' },
		} );
	};
} );

afterEach( () => {
	delete globalThis.fetch;
} );

const COMMENT_REPORT = {
	_id: 'aaaaaaaaaaaaaaaaaaaaaaaa',
	target_type: 'comment',
	target_id: 'bbbbbbbbbbbbbbbbbbbbbbbb',
	context_id: 'cccccccccccccccccccccccc',
	report_count: 3,
	reports: [
		{ report_type: 'spam' },
		{ report_type: 'abuse' },
		{ report_type: 'spam' },
	],
	reported_profile_doc: {
		_id: 'dddddddddddddddddddddddd',
		name: '<b>x</b>',
		author: 'e'.repeat( 64 ),
		isBanned: false,
	},
	comment: {
		_id: 'bbbbbbbbbbbbbbbbbbbbbbbb',
		text: '<img src=x onerror=alert(1)>',
		visible: true,
	},
};

test( 'the type summary counts each type, most frequent first', () => {
	assert.deepEqual( reportTypeCounts( COMMENT_REPORT.reports ), [
		{ type: 'spam', count: 2 },
		{ type: 'abuse', count: 1 },
	] );
	assert.deepEqual( reportTypeCounts( undefined ), [] );
} );

test( 'a comment report’s row can hide, ban and open the post’s comments', () => {
	assert.deepEqual( reportFacts( COMMENT_REPORT, 'Unknown' ), {
		authorName: '<b>x</b>',
		authorId: 'e'.repeat( 64 ),
		isBanned: false,
		isCommentReport: true,
		isProfileReport: false,
		hasComment: true,
		isCommentVisible: true,
		isDeletedByAuthor: false,
		canUnhide: false,
		confirmText: '<img src=x onerror=alert(1)>',
		postId: 'cccccccccccccccccccccccc',
	} );

	const hidden = reportFacts(
		{
			...COMMENT_REPORT,
			comment: {
				...COMMENT_REPORT.comment,
				text: 'a'.repeat( 101 ),
				visible: false,
			},
			reported_profile_doc: {
				...COMMENT_REPORT.reported_profile_doc,
				isBanned: true,
			},
		},
		'Unknown'
	);
	assert.equal( hidden.isCommentVisible, false );
	assert.equal( hidden.isBanned, true );
	assert.equal(
		hidden.confirmText,
		`${ 'a'.repeat( CONFIRM_TEXT_LENGTH ) }...`
	);
} );

test( 'only a comment a moderator hid can be shown again (decision D77)', () => {
	const removedBy = ( hiddenBy ) =>
		reportFacts(
			{
				...COMMENT_REPORT,
				comment: {
					...COMMENT_REPORT.comment,
					visible: false,
					hiddenBy,
				},
			},
			'Unknown'
		);

	assert.equal( removedBy( 'author' ).isDeletedByAuthor, true );
	assert.equal( removedBy( 'author' ).canUnhide, false );
	assert.equal( removedBy( 'moderator' ).isDeletedByAuthor, false );
	assert.equal( removedBy( 'moderator' ).canUnhide, true );
	// Without the origin the row offers "unhide" and the API's refusal is shown.
	assert.equal( removedBy( undefined ).canUnhide, true );
	assert.equal(
		reportFacts(
			{
				...COMMENT_REPORT,
				comment: { ...COMMENT_REPORT.comment, hiddenBy: 'author' },
			},
			'Unknown'
		).isDeletedByAuthor,
		false,
		'A visible comment was not deleted.'
	);
} );

test( 'a report whose comment or profile is gone offers no action on them', () => {
	const gone = reportFacts(
		{
			...COMMENT_REPORT,
			comment: undefined,
			reported_profile_doc: undefined,
		},
		'Unknown'
	);

	assert.equal( gone.hasComment, false );
	assert.equal( gone.postId, null );
	assert.equal( gone.authorId, undefined );
	assert.equal( gone.authorName, 'Unknown' );

	const profile = reportFacts(
		{
			_id: 'f'.repeat( 24 ),
			target_type: 'profile',
			context_id: null,
			reports: [ { report_type: 'offensive' } ],
			reported_profile_doc: { name: 'Ana', author: 'a1', isBanned: true },
		},
		'Unknown'
	);
	assert.equal( profile.isProfileReport, true );
	assert.equal( profile.hasComment, false );
	assert.equal( profile.isBanned, true );
} );

test( 'the queue asks the site’s reports, most reported first, and pages them', async () => {
	answer.body = {
		success: true,
		data: {
			reports: [ COMMENT_REPORT ],
			pagination: { totalItems: 11 },
		},
	};
	const list = renderHook( () =>
		usePaginatedList( getReports, null, REPORTS_LIST )
	);
	await settle();

	assert.deepEqual( Object.fromEntries( sent[ 0 ].url.searchParams ), {
		page: '1',
		limit: '10',
		search: '',
		sort: 'report_count',
		order: 'desc',
		cid: 'local',
	} );
	assert.equal(
		sent[ 0 ].url.pathname,
		'/wp-json/quelora/v1/admin/client/reports'
	);
	assert.deepEqual( list.result.current.data, [ COMMENT_REPORT ] );
	assert.equal( list.result.current.pagination.total, 11 );

	list.result.current.handleSortChange( 'created_at' );
	await settle();
	assert.equal( sent.at( -1 ).url.searchParams.get( 'sort' ), 'created_at' );
	list.result.current.handleOrderToggle();
	await settle();
	assert.equal( sent.at( -1 ).url.searchParams.get( 'order' ), 'asc' );
	list.result.current.handlePageChange( null, 1 );
	await settle();
	assert.equal( sent.at( -1 ).url.searchParams.get( 'page' ), '2' );
	list.unmount();
} );

test( 'resolve sends the reason only when there is one', async () => {
	await resolveReport( 'r1', 'Spam' );
	await resolveReport( 'r2', null );

	assert.equal( sent[ 0 ].method, 'PATCH' );
	assert.equal(
		sent[ 0 ].url.pathname.endsWith( '/client/reports/r1/resolve' ),
		true
	);
	assert.deepEqual( sent[ 0 ].body, { resolution_reason: 'Spam' } );
	assert.deepEqual( sent[ 1 ].body, {} );
	assert.equal( MAX_REASON_LENGTH, 300 );
} );

test( 'hide, unhide, ban and unban name the site and throw the API’s message', async () => {
	await hideComment( 'c1' );
	await unhideComment( 'c1' );
	await banUser( 'a1' );
	await unbanUser( 'a1' );

	assert.deepEqual(
		sent.map( ( { method, url } ) => [
			method,
			url.pathname.replace( '/wp-json/quelora/v1/admin', '' ),
			url.searchParams.get( 'cid' ),
		] ),
		[
			[ 'PATCH', '/client/comments/c1/hide', 'local' ],
			[ 'PATCH', '/client/comments/c1/unhide', 'local' ],
			[ 'PATCH', '/client/users/a1/ban', 'local' ],
			[ 'PATCH', '/client/users/a1/unban', 'local' ],
		]
	);

	answer = {
		status: 404,
		body: { success: false, error: 'Comment/Post not found' },
	};
	await assert.rejects( hideComment( 'c2' ), ( error ) => {
		assert.equal( error, 'Comment/Post not found' );
		return true;
	} );
	answer = {
		status: 404,
		body: { success: false, error: 'Report not found' },
	};
	await assert.rejects( resolveReport( 'r3', null ), ( error ) => {
		assert.equal( error, 'Report not found' );
		return true;
	} );
} );

test( 'held comments: approve names the site, the queue pages by the last id, a recording plays as a data URL', async () => {
	answer = {
		status: 200,
		body: { comments: [ { _id: 'c1' } ], hasMore: true },
	};
	assert.deepEqual( await getHeldComments(), {
		comments: [ { _id: 'c1' } ],
		hasMore: true,
	} );
	await getHeldComments( 'c1' );
	answer = { status: 200, body: { audio: 'GkXfo0', commentId: 'c1' } };
	assert.equal(
		await getCommentAudio( 'c1' ),
		'data:audio/webm;base64,GkXfo0'
	);
	answer = { status: 200, body: { success: true } };
	await approveComment( 'c1' );

	assert.deepEqual(
		sent.map( ( { method, url } ) => [
			method,
			url.pathname.replace( '/wp-json/quelora/v1/admin', '' ),
			Object.fromEntries( url.searchParams ),
		] ),
		[
			[ 'GET', '/client/comments/pending', {} ],
			[ 'GET', '/client/comments/pending', { lastCommentId: 'c1' } ],
			[ 'GET', '/client/comments/c1/audio', {} ],
			[ 'PATCH', '/client/comments/c1/approve', { cid: 'local' } ],
		]
	);

	answer = {
		status: 409,
		body: { success: false, error: 'Comment is not pending approval' },
	};
	await assert.rejects( approveComment( 'c2' ), ( error ) => {
		assert.equal( error, 'Comment is not pending approval' );
		return true;
	} );
} );
