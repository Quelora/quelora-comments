/**
 * The settings form's rules (admin-app/src/hooks/siteConfig.js, specs/admin-ui-porting.md T8 and T9; the unsaved
 * changes test of decision D117) and the site language the toxicity test sends (admin-app/src/platform/site.js).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	DEFAULT_CONFIG,
	INLINE_MAX_HEIGHT,
	canonicalJson,
	clampInlineMaxHeight,
	clientOf,
	extractServerError,
	formOf,
	parseFieldErrors,
	sameSettings,
	threadDisplayOf,
	entityGoToOf,
	validateConfig,
	validateGeneralConfig,
	validInlineMaxHeight,
} from '../../../admin-app/src/hooks/siteConfig.js';
import { DEFAULT_OPTIONS as MODERATION_OPTIONS } from '../../../admin-app/src/components/Settings/moderationDefaults.js';
import { siteLanguage } from '../../../admin-app/src/platform/site.js';

/**
 * A translator that returns the key, so the tests name the message the screen shows.
 *
 * @param {string} key The message key.
 * @return {string} The key.
 */
const t = ( key ) => key;

/**
 * A valid form with some modules changed.
 *
 * @param {Object} config The modules to replace.
 * @return {Object} The form state.
 */
function form( config = {} ) {
	const base = formOf( { cid: 'local', description: 'Site' } );
	return { ...base, config: { ...base.config, ...config } };
}

test( 'formOf fills missing modules and the toxicity provider fields', () => {
	const state = formOf( {
		cid: 'local',
		description: 'Site',
		config: {
			toxicity: {
				enabled: true,
				thresholds: { threat: 0.5 },
				providerDetails: { Perspective: { apiKey: '********' } },
			},
		},
		postConfig: { limits: { comment_text: 300, reply_text: 300 } },
	} );

	assert.equal( state.cid, 'local' );
	assert.deepEqual( state.config.captcha, DEFAULT_CONFIG.config.captcha );
	// D89: a site that never saved the switch lets members follow each other.
	assert.deepEqual( state.config.followers, { enabled: true } );
	// D133: embeds of four providers and highlighting on, TikTok off.
	assert.deepEqual( state.config.richContent, {
		embeds: {
			youtube: true,
			vimeo: true,
			spotify: true,
			soundcloud: true,
			tiktok: false,
		},
		codeHighlighting: true,
	} );
	// D146: a site that never saved the setting keeps the drawer, and the default box height for the page.
	assert.deepEqual( state.config.thread, {
		display: 'drawer',
		inlineMaxHeight: 640,
	} );
	assert.equal( threadDisplayOf( state ), 'drawer' );
	// D145: members' social accounts off, every network unchecked.
	assert.equal( state.config.profiles.socialLinks.enabled, false );
	assert.ok(
		Object.values( state.config.profiles.socialLinks.networks ).every(
			( on ) => on === false
		)
	);
	assert.equal( state.config.profiles.socialLinks.eligibility, 'everyone' );
	assert.equal( state.config.toxicity.enabled, true );
	assert.equal( state.config.toxicity.provider, 'Perspective' );
	assert.equal( state.config.toxicity.thresholds.threat, 0.5 );
	assert.equal( state.config.toxicity.thresholds.insult, 0.8 );
	assert.deepEqual( state.config.toxicity.providerDetails, {
		Perspective: { apiKey: '********', url: '' },
		Detoxifi: { apiKey: '', url: '' },
	} );
	assert.deepEqual( state.postConfig.limits, {
		comment_text: 300,
		reply_text: 300,
	} );
	assert.deepEqual(
		state.postConfig.editing,
		DEFAULT_CONFIG.postConfig.editing
	);
} );

test( 'formOf has no login, CORS or geolocation module (D48)', () => {
	const { config } = formOf( { cid: 'local' } );
	assert.equal( 'login' in config, false );
	assert.equal( 'cors' in config, false );
	assert.equal( 'geolocation' in config, false );
} );

test( 'clientOf sends the editable fields only', () => {
	const state = form();
	assert.deepEqual( Object.keys( clientOf( state ) ), [
		'description',
		'apiUrl',
		'siteUrl',
		'config',
		'postConfig',
	] );
} );

test( 'validateConfig checks the description (D53)', () => {
	assert.equal(
		validateConfig( { ...form(), description: '  ' }, t ),
		'client.description_required'
	);
	assert.equal( validateConfig( { ...form(), description: 'Q' }, t ), null );
	assert.equal(
		validateConfig( { ...form(), description: 'x'.repeat( 51 ) }, t ),
		'client.description_max_length_exceeded'
	);
} );

test( 'validateConfig asks for the widget selector when the widget is on', () => {
	const on = { enabled: true, selector: ' ', position: 'inside' };
	assert.equal(
		validateConfig( form( { authWidget: on } ), t ),
		'client.auth_widget_selector_required'
	);
	assert.equal(
		validateConfig( form( { authWidget: { ...on, enabled: false } } ), t ),
		null
	);
} );

test( 'validateConfig checks only the modules that are on', () => {
	// AI moderation asks for no key (the model is reached through WordPress's AI Client) and for no prompt (an
	// empty one is the default prompt).
	assert.equal(
		validateConfig(
			form( {
				moderation: {
					...DEFAULT_CONFIG.config.moderation,
					enabled: 'true',
				},
			} ),
			t
		),
		null
	);
	assert.equal(
		validateConfig(
			form( {
				toxicity: { ...DEFAULT_CONFIG.config.toxicity, enabled: true },
			} ),
			t
		),
		'client.toxicity_credentials_required'
	);
	assert.equal(
		validateConfig(
			form( {
				translation: {
					...DEFAULT_CONFIG.config.translation,
					enabled: true,
				},
			} ),
			t
		),
		'client.translation_api_key_required'
	);
	assert.equal( validateConfig( form(), t ), null );
} );

test( 'validateConfig asks for both CAPTCHA keys (D29)', () => {
	const captcha = {
		...DEFAULT_CONFIG.config.captcha,
		enabled: true,
		provider: 'recaptcha',
	};
	assert.equal(
		validateConfig( form( { captcha } ), t ),
		'client.captcha_site_key_required'
	);
	assert.equal(
		validateConfig( form( { captcha: { ...captcha, siteKey: 'k' } } ), t ),
		'client.captcha_secret_key_required'
	);
	assert.equal(
		validateConfig(
			form( {
				captcha: { ...captcha, siteKey: 'k', secretKey: '********' },
			} ),
			t
		),
		null
	);
} );

test( 'validateGeneralConfig checks the limits and the edit window', () => {
	const postConfig = formOf( { cid: 'local' } ).postConfig;
	assert.equal( validateGeneralConfig( postConfig, t ), null );
	assert.equal(
		validateGeneralConfig(
			{ ...postConfig, limits: { comment_text: 20, reply_text: 200 } },
			t
		),
		'client.validation_errors'
	);
	assert.equal(
		validateGeneralConfig(
			{
				...postConfig,
				editing: { ...postConfig.editing, edit_time_limit: 0 },
			},
			t
		),
		'client.validation_errors'
	);
	assert.equal(
		validateGeneralConfig( { interaction: {} }, t ),
		'client.invalid_general_config'
	);
} );

test( 'validateGeneralConfig checks the longest recording while audio comments are on (stage 11.3)', () => {
	const postConfig = formOf( { cid: 'local' } ).postConfig;
	assert.equal( postConfig.audio.save_comment_audio, false );
	const audio = ( values ) => ( {
		...postConfig,
		audio: { ...postConfig.audio, ...values },
	} );
	// Off: the number is not checked.
	assert.equal(
		validateGeneralConfig( audio( { max_recording_seconds: 0 } ), t ),
		null
	);
	assert.equal(
		validateGeneralConfig( audio( { save_comment_audio: true } ), t ),
		null
	);
	for ( const seconds of [ 0, 301, 1.5, '' ] ) {
		assert.equal(
			validateGeneralConfig(
				audio( {
					save_comment_audio: true,
					max_recording_seconds: seconds,
				} ),
				t
			),
			'client.validation_errors'
		);
	}
} );

test( 'parseFieldErrors maps server messages to fields (C10)', () => {
	assert.deepEqual(
		parseFieldErrors(
			'giphy.searchUrl must be a valid HTTP/HTTPS URL, giphy.trendingUrl must be a valid HTTP/HTTPS URL'
		),
		{
			giphy: {
				searchUrl: 'giphy.searchUrl must be a valid HTTP/HTTPS URL',
				trendingUrl: 'giphy.trendingUrl must be a valid HTTP/HTTPS URL',
			},
		}
	);
	assert.deepEqual( parseFieldErrors( 'Access denied' ), {} );
	assert.deepEqual( parseFieldErrors( null ), {} );
} );

test( 'extractServerError reads strings and errors', () => {
	assert.equal( extractServerError( 'Bad' ), 'Bad' );
	assert.equal( extractServerError( new Error( 'Worse' ) ), 'Worse' );
	assert.equal( extractServerError( undefined ), null );
} );

test( 'siteLanguage takes the language of the site locale', () => {
	assert.equal( siteLanguage( { site: { locale: 'es_ES' } } ), 'es' );
	assert.equal( siteLanguage( { site: { locale: 'pt-BR' } } ), 'pt' );
	assert.equal( siteLanguage( { site: {} } ), 'en' );
	assert.equal( siteLanguage( undefined ), 'en' );
} );

test( 'canonicalJson ignores the order of keys, not of list items', () => {
	assert.equal(
		canonicalJson( { b: 1, a: { d: [ 2, 1 ], c: null } } ),
		canonicalJson( { a: { c: null, d: [ 2, 1 ] }, b: 1 } )
	);
	assert.notEqual(
		canonicalJson( { a: [ 1, 2 ] } ),
		canonicalJson( { a: [ 2, 1 ] } )
	);
} );

test( 'sameSettings tells an edit from the saved values', () => {
	const saved = form();
	assert.ok( sameSettings( form(), saved ) );
	assert.ok(
		! sameSettings( { ...saved, description: 'Another site' }, saved )
	);
	const captcha = {
		...saved.config.captcha,
		enabled: true,
	};
	assert.ok( ! sameSettings( form( { captcha } ), saved ) );
	// Switched on and off again: nothing to save.
	assert.ok(
		sameSettings(
			form( { captcha: { ...captcha, enabled: false } } ),
			saved
		)
	);
} );

test( 'sameSettings ignores the model settings the Moderation section fills in on opening', () => {
	const saved = form();
	assert.equal( saved.config.moderation.configJson, '' );
	const opened = form( {
		moderation: {
			...saved.config.moderation,
			configJson: { ...MODERATION_OPTIONS },
		},
	} );
	assert.ok( sameSettings( opened, saved ) );
	const edited = form( {
		moderation: {
			...saved.config.moderation,
			configJson: {
				...MODERATION_OPTIONS,
				max_tokens: 10,
			},
		},
	} );
	assert.ok( ! sameSettings( edited, saved ) );
} );

test( 'Navigate to Entity shows on and locked while comments show in the page on desktop (D146)', () => {
	const inline = { display: 'inline_desktop' };
	assert.deepEqual( entityGoToOf( form() ), {
		checked: false,
		locked: false,
	} );
	assert.deepEqual(
		entityGoToOf( form( { entityConfig: { goTo: true } } ) ),
		{ checked: true, locked: false }
	);
	assert.deepEqual(
		entityGoToOf(
			form( { thread: inline, entityConfig: { goTo: false } } )
		),
		{ checked: true, locked: true },
		'locked and checked over a saved false'
	);
	assert.deepEqual( entityGoToOf( form( { thread: inline } ) ), {
		checked: true,
		locked: true,
	} );
	// Back to the drawer: the saved value shows again and can be edited.
	assert.deepEqual(
		entityGoToOf(
			form( {
				thread: { display: 'drawer' },
				entityConfig: { goTo: false },
			} )
		),
		{ checked: false, locked: false }
	);
	assert.deepEqual( entityGoToOf( {} ), { checked: false, locked: false } );
} );

test( 'the comments box height defaults to 640 px and stays within 360 to 1200 (D146)', () => {
	assert.deepEqual( DEFAULT_CONFIG.config.thread, {
		display: 'drawer',
		inlineMaxHeight: 640,
	} );
	assert.equal( INLINE_MAX_HEIGHT.fallback, 640 );
	assert.deepEqual( formOf( { config: {} } ).config.thread, {
		display: 'drawer',
		inlineMaxHeight: 640,
	} );

	for ( const valid of [ 360, 640, 1200 ] ) {
		assert.ok( validInlineMaxHeight( valid ), String( valid ) );
	}
	for ( const invalid of [ 359, 1201, 640.5, '640', '', null, NaN ] ) {
		assert.ok( ! validInlineMaxHeight( invalid ), String( invalid ) );
	}

	assert.equal( clampInlineMaxHeight( 100 ), 360 );
	assert.equal( clampInlineMaxHeight( 5000 ), 1200 );
	assert.equal( clampInlineMaxHeight( 700.4 ), 700 );
	assert.equal( clampInlineMaxHeight( '880' ), 880 );
	assert.equal( clampInlineMaxHeight( '' ), 640, 'an emptied field' );
	assert.equal( clampInlineMaxHeight( undefined ), 640 );
} );

test( 'validateConfig refuses a comments box height the server refuses (D146)', () => {
	const inline = ( inlineMaxHeight ) =>
		form( { thread: { display: 'inline_desktop', inlineMaxHeight } } );
	assert.equal( validateConfig( inline( 360 ), t ), null );
	assert.equal( validateConfig( inline( 1200 ), t ), null );
	for ( const invalid of [ 300, 1300, 500.5, '' ] ) {
		assert.equal(
			validateConfig( inline( invalid ), t ),
			'admin.settings.thread_max_height_range',
			String( invalid )
		);
	}
	assert.equal(
		validateConfig( form( { thread: { display: 'drawer' } } ), t ),
		null,
		'a module without the key keeps its default'
	);
} );
