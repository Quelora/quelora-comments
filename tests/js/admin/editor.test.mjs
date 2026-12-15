/**
 * The post editors' comment settings (specs/admin-ui-porting.md §4.7, T20): the summary the block editor's panel and
 * the classic meta box show (admin-app/src/editor/summary.js), what the dialog's form saves in the editor variant and
 * how it starts on a draft that has no Quelora post yet (admin-app/src/hooks/postForm.js).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const { summaryLines } =
	await import( '../../../admin-app/src/editor/summary.js' );
const { getDefaultFormData, loadsPost, startsFromInitialData, upsertBodyOf } =
	await import( '../../../admin-app/src/hooks/postForm.js' );

test( 'the summary says whether comments are open, the moderation and the limits', () => {
	assert.deepEqual(
		summaryLines( {
			comment_status: 'open',
			moderation: {
				enable_content_moderation: false,
				enable_toxicity_filter: true,
			},
			limits: { comment_text: 200, reply_text: 300 },
		} ),
		[
			'New comments are open',
			'AI moderation is off',
			'The toxicity filter is on',
			'Up to 200 characters per comment, 300 per reply',
		]
	);
	assert.deepEqual(
		summaryLines( {
			comment_status: 'closed',
			moderation: {
				enable_content_moderation: true,
				enable_toxicity_filter: false,
			},
			limits: { comment_text: 500, reply_text: 50 },
		} ),
		[
			'New comments are closed',
			'AI moderation is on',
			'The toxicity filter is off',
			'Up to 500 characters per comment, 50 per reply',
		]
	);
} );

test( 'the summary of missing settings shows no made-up numbers', () => {
	const lines = summaryLines();

	assert.equal( lines.length, 4 );
	assert.equal( lines[ 0 ], 'New comments are open' );
	assert.equal( lines[ 3 ], 'Up to 0 characters per comment, 0 per reply' );
} );

test( 'the editor variant saves only the entity and the settings', () => {
	const formData = getDefaultFormData( {
		entity: 'a1a1a1a1a1a1a1a1a1a1a1a1',
		title: 'A title WordPress owns',
		link: 'https://example.test/a-post/',
		description: 'An excerpt',
		config: { limits: { comment_text: 500 } },
	} );

	const body = upsertBodyOf( formData, 'editor' );

	assert.deepEqual( Object.keys( body ).sort(), [ 'config', 'entity' ] );
	assert.equal( body.entity, 'a1a1a1a1a1a1a1a1a1a1a1a1' );
	assert.equal( body.config.limits.comment_text, 500 );
	assert.equal(
		body.config.limits.reply_text,
		200,
		'The form fills the rest.'
	);
} );

test( 'the admin variant saves the post fields with the settings', () => {
	const formData = getDefaultFormData( {
		entity: 'a1a1a1a1a1a1a1a1a1a1a1a1',
		title: 'A post title here',
	} );

	const body = upsertBodyOf( formData );

	assert.equal( body.title, 'A post title here' );
	assert.equal( body.entity, 'a1a1a1a1a1a1a1a1a1a1a1a1' );
	assert.ok( body.config );
	assert.equal( upsertBodyOf( formData, 'admin' ).title, body.title );
} );

test( 'a draft without a Quelora post starts from the settings the editor gave', () => {
	const notFound = {
		response: { status: 404, data: { error: 'Post not found' } },
	};
	const initial = { entity: 'a1a1a1a1a1a1a1a1a1a1a1a1', config: {} };

	assert.equal( startsFromInitialData( notFound, 'editor', initial ), true );
	assert.equal(
		startsFromInitialData( notFound, 'admin', initial ),
		false,
		'In wp-admin a missing post is an error.'
	);
	assert.equal(
		startsFromInitialData( notFound, 'editor', { entity: initial.entity } ),
		false,
		'Without settings to start from, it is an error.'
	);
	assert.equal(
		startsFromInitialData(
			{ response: { status: 500 } },
			'editor',
			initial
		),
		false
	);
	assert.equal(
		startsFromInitialData( new Error( 'offline' ), 'editor', initial ),
		false
	);
} );

test( 'the form loads the post unless the editor says it has no Quelora post yet', () => {
	const entity = 'a1a1a1a1a1a1a1a1a1a1a1a1';

	assert.equal( loadsPost( { entity }, 'edit' ), true );
	assert.equal( loadsPost( { entity, stored: true }, 'edit' ), true );
	assert.equal(
		loadsPost( { entity, stored: false, config: {} }, 'edit' ),
		false,
		'A draft: P2 would answer 404.'
	);
	assert.equal( loadsPost( { entity }, 'create' ), false );
	assert.equal( loadsPost( { config: {} }, 'edit', true ), false );
	assert.equal( loadsPost( {}, 'edit' ), false );
} );
