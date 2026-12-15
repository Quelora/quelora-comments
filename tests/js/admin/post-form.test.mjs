/**
 * The post form's rules (admin-app/src/hooks/postForm.js, specs/admin-ui-porting.md T11) and the comment defaults
 * merge (T10, C9).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	GENERAL_SECTIONS,
	changeFormData,
	generalConfigOf,
	getDefaultFormData,
	isValidUrl,
	mergeGeneralConfig,
	validatePostForm,
} from '../../../admin-app/src/hooks/postForm.js';

/**
 * A translator that returns the key, so the tests name the message the screen shows.
 *
 * @param {string} key The message key.
 * @return {string} The key.
 */
const t = ( key ) => key;

/**
 * A valid post form with some configuration paths changed.
 *
 * @param {Object} changes Dotted paths and values.
 * @return {Object} The form state.
 */
function validPost( changes = {} ) {
	let state = getDefaultFormData( {
		entity: 'f1f1f1f1f1f1f1f1f1f10001',
		title: 'A title long enough',
		description: 'A description.',
		link: 'https://example.test/post',
	} );
	for ( const [ name, value ] of Object.entries( changes ) ) {
		state = changeFormData( state, { name, value } );
	}
	return state;
}

/**
 * Deep-freezes a value, so a change in place throws.
 *
 * @param {Object} value The value.
 * @return {Object} The same value, frozen.
 */
function deepFreeze( value ) {
	for ( const child of Object.values( value ) ) {
		if ( child && typeof child === 'object' ) {
			deepFreeze( child );
		}
	}
	return Object.freeze( value );
}

test( 'the loaded post’s own settings reach the form (D5)', () => {
	const state = getDefaultFormData( {
		entity: 'e',
		config: {
			visibility: 'private',
			comment_status: 'closed',
			category: 'News',
			tags: [ 'a', 'b' ],
			language: { post_language: 'fr' },
			publish_schedule: { immediate: false },
			interaction: { allow_likes: false },
			comments: { allowGif: true },
		},
	} );
	assert.equal( state.config.visibility, 'private' );
	assert.equal( state.config.comment_status, 'closed' );
	assert.equal( state.config.category, 'News' );
	assert.deepEqual( state.config.tags, [ 'a', 'b' ] );
	assert.deepEqual( state.config.language, {
		post_language: 'fr',
		auto_translate: false,
	} );
	assert.deepEqual( state.config.publish_schedule, { immediate: false } );
	assert.equal( state.config.interaction.allow_likes, false );
	assert.equal( state.config.interaction.allow_quotes, true );
	assert.deepEqual( state.config.comments, { allowGif: true } );
} );

test( 'a new form has no Live mode and no schedule', () => {
	const state = getDefaultFormData();
	assert.equal( state.config.liveMode, undefined );
	assert.equal( state.config.publish_schedule, undefined );
	assert.equal( state.config.visibility, 'public' );
	assert.equal( state.config.category, 'General' );
	assert.deepEqual( state.config.tags, [] );
} );

test( 'a nested change leaves the previous state as it was (C8)', () => {
	const previous = deepFreeze( getDefaultFormData() );
	const next = changeFormData( previous, {
		name: 'config.interaction.allow_likes',
		type: 'checkbox',
		checked: false,
	} );
	assert.equal( previous.config.interaction.allow_likes, true );
	assert.equal( next.config.interaction.allow_likes, false );
	assert.notEqual( next.config, previous.config );
	assert.notEqual( next.config.interaction, previous.config.interaction );
	// Untouched sections are shared, not copied.
	assert.equal( next.config.limits, previous.config.limits );
} );

test( 'a field change and a list change', () => {
	const previous = deepFreeze( getDefaultFormData() );
	assert.equal(
		changeFormData( previous, { name: 'title', value: 'New' } ).title,
		'New'
	);
	assert.deepEqual(
		changeFormData( previous, { name: 'config.tags', value: [ 'x' ] } )
			.config.tags,
		[ 'x' ]
	);
} );

test( 'a valid post has no problems', () => {
	assert.deepEqual(
		validatePostForm( validPost(), { mode: 'edit' }, t ),
		{}
	);
} );

test( 'comment and reply limits are 50 to 1000 characters', () => {
	for ( const [ value, ok ] of [
		[ 49, false ],
		[ 50, true ],
		[ 1000, true ],
		[ 1001, false ],
		[ '', false ],
	] ) {
		const errors = validatePostForm(
			validPost( {
				'config.limits.comment_text': value,
				'config.limits.reply_text': value,
			} ),
			{ mode: 'edit' },
			t
		);
		assert.equal( ! errors.comment_text, ok, `comment ${ value }` );
		assert.equal( ! errors.reply_text, ok, `reply ${ value }` );
	}
	const errors = validatePostForm(
		validPost( { 'config.limits.comment_text': 10 } ),
		{ mode: 'edit' },
		t
	);
	assert.equal( errors.comment_text, 'postForm.invalidCommentTextLimit' );
} );

test( 'the edit time limit is 1 to 1440 minutes, only while edits are allowed', () => {
	for ( const [ value, ok ] of [
		[ 0, false ],
		[ 1, true ],
		[ 1440, true ],
		[ 1441, false ],
	] ) {
		const errors = validatePostForm(
			validPost( { 'config.editing.edit_time_limit': value } ),
			{ mode: 'edit' },
			t
		);
		assert.equal( ! errors.edit_time_limit, ok, `${ value }` );
	}
	const off = validPost( {
		'config.editing.allow_edits': false,
		'config.editing.edit_time_limit': 0,
	} );
	assert.deepEqual( validatePostForm( off, { mode: 'edit' }, t ), {} );
} );

test( 'recording seconds are 1 to 300', () => {
	for ( const [ value, ok ] of [
		[ 0, false ],
		[ 1, true ],
		[ 300, true ],
		[ 301, false ],
	] ) {
		const errors = validatePostForm(
			validPost( { 'config.audio.max_recording_seconds': value } ),
			{ mode: 'edit' },
			t
		);
		assert.equal( ! errors.max_recording_seconds, ok, `${ value }` );
	}
} );

test( 'content moderation needs instructions', () => {
	const on = validPost( {
		'config.moderation.enable_content_moderation': true,
	} );
	assert.equal(
		validatePostForm( on, { mode: 'edit' }, t ).moderation_prompt,
		'postForm.moderationPromptRequired'
	);
	const filled = changeFormData( on, {
		name: 'config.moderation.moderation_prompt',
		value: 'Be kind',
	} );
	assert.deepEqual( validatePostForm( filled, { mode: 'edit' }, t ), {} );
} );

test( 'the title is 10 to 150 characters', () => {
	for ( const [ length, ok ] of [
		[ 9, false ],
		[ 10, true ],
		[ 150, true ],
		[ 151, false ],
	] ) {
		const state = changeFormData( validPost(), {
			name: 'title',
			value: 'x'.repeat( length ),
		} );
		const errors = validatePostForm( state, { mode: 'edit' }, t );
		assert.equal( ! errors.title, ok, `${ length }` );
	}
} );

test( 'entity, description and link rules of the admin variant', () => {
	const empty = getDefaultFormData( { title: 'A title long enough' } );
	const errors = validatePostForm( empty, { mode: 'create' }, t );
	assert.equal( errors.entity, 'postForm.requiredField' );
	assert.equal( errors.description, 'postForm.requiredField' );
	assert.equal(
		validatePostForm( empty, { mode: 'edit' }, t ).entity,
		undefined
	);

	const badLink = changeFormData( validPost(), {
		name: 'link',
		value: 'not a url',
	} );
	assert.equal(
		validatePostForm( badLink, { mode: 'edit' }, t ).link,
		'postForm.invalidLink'
	);
	assert.equal( isValidUrl( '' ), true );
	assert.equal( isValidUrl( 'https://example.test/' ), true );
	assert.equal( isValidUrl( 'example' ), false );
} );

test( 'the editor variant and the comment defaults skip the post fields', () => {
	const bare = getDefaultFormData();
	assert.deepEqual(
		validatePostForm( bare, { mode: 'edit', variant: 'editor' }, t ),
		{}
	);
	assert.deepEqual(
		validatePostForm( bare, { mode: 'edit', isGeneralConfig: true }, t ),
		{}
	);
	const badLimit = changeFormData( bare, {
		name: 'config.limits.reply_text',
		value: 5,
	} );
	assert.deepEqual(
		Object.keys(
			validatePostForm( badLimit, { mode: 'edit', variant: 'editor' }, t )
		),
		[ 'reply_text' ]
	);
} );

test( 'the comment defaults save their five sections; Settings → Audio owns audio', () => {
	const state = getDefaultFormData( {
		config: { comments: { allowGif: true }, tags: [ 'x' ] },
	} );
	const result = generalConfigOf( state );
	assert.deepEqual( Object.keys( result ), [ ...GENERAL_SECTIONS ] );
	assert.deepEqual( GENERAL_SECTIONS, [
		'interaction',
		'moderation',
		'limits',
		'editing',
		'language',
	] );
	assert.equal( result.audio, undefined );
	assert.equal( result.comments, undefined );
	assert.equal( result.tags, undefined );
} );

test( 'the comment defaults save auto-translation (D83)', () => {
	const loaded = getDefaultFormData( { config: {} } );
	assert.deepEqual( generalConfigOf( loaded ).language, {
		post_language: 'en',
		auto_translate: false,
	} );

	const state = changeFormData( loaded, {
		name: 'config.language.auto_translate',
		type: 'checkbox',
		checked: true,
	} );
	const merged = mergeGeneralConfig(
		{ language: { post_language: 'es', auto_translate: false } },
		generalConfigOf(
			getDefaultFormData( {
				config: {
					language: { post_language: 'es', auto_translate: false },
				},
			} )
		)
	);
	assert.equal( generalConfigOf( state ).language.auto_translate, true );
	assert.deepEqual( merged.language, {
		post_language: 'es',
		auto_translate: false,
	} );
} );

test( 'saving the comment defaults keeps comments.allowGif (C9)', () => {
	const postConfig = {
		interaction: { allow_comments: true },
		limits: { comment_text: 200, reply_text: 200 },
		comments: { allowGif: true },
		audio: { save_comment_audio: true, max_recording_seconds: 90 },
	};
	const state = changeFormData(
		getDefaultFormData( { config: postConfig } ),
		{ name: 'config.limits.comment_text', value: 500 }
	);
	const merged = mergeGeneralConfig( postConfig, generalConfigOf( state ) );
	assert.deepEqual( merged.comments, { allowGif: true } );
	// Settings → Audio's values are kept too (plan specs/audio-comments.md §2.2).
	assert.deepEqual( merged.audio, postConfig.audio );
	assert.equal( merged.limits.comment_text, 500 );
	assert.deepEqual( Object.keys( merged ).sort(), [
		'audio',
		'comments',
		'editing',
		'interaction',
		'language',
		'limits',
		'moderation',
	] );
	assert.deepEqual(
		mergeGeneralConfig( undefined, { limits: { comment_text: 60 } } ),
		{ limits: { comment_text: 60 } }
	);
} );

test( 'the audio fields offer three qualities and keep any other stored one (stage 11.3)', async () => {
	const { AUDIO_BITRATES, bitrateLabelKey, validRecordingSeconds } =
		await import( '../../../admin-app/src/components/Post/audioSettings.js' );
	assert.deepEqual( AUDIO_BITRATES, [ 16000, 24000, 32000 ] );
	assert.equal(
		bitrateLabelKey( 16000 ),
		'admin.settings.audio_quality_standard'
	);
	assert.equal( bitrateLabelKey( 48000 ), null );
	assert.equal( validRecordingSeconds( 1 ), true );
	assert.equal( validRecordingSeconds( 300 ), true );
	assert.equal( validRecordingSeconds( 301 ), false );
	assert.equal( validRecordingSeconds( 2.5 ), false );
	assert.equal( validRecordingSeconds( '60' ), false );
} );
