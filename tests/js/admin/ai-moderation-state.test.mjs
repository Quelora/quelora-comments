/**
 * What the Moderation section says about WordPress's AI Client
 * (admin-app/src/components/Settings/aiModerationState.js): the notice of each state the server answers and the
 * outcome of the settings test, which names the state when nothing could be asked. The model's parameters the
 * section starts with are the ones the server applies.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import {
	aiStateNotice,
	testOutcome,
} from '../../../admin-app/src/components/Settings/aiModerationState.js';
import {
	DEFAULT_OPTIONS,
	DEFAULT_PROMPT,
} from '../../../admin-app/src/components/Settings/moderationDefaults.js';

const ROOT = new URL( '../../../', import.meta.url );
const LOCALES = new URL( 'admin-app/src/locales/', ROOT );
const STATES = [ 'needs_wordpress', 'disabled', 'no_provider', 'prevented' ];

test( 'a ready AI Client is a success notice with nothing else to say', () => {
	assert.deepEqual( aiStateNotice( 'ready' ), {
		severity: 'success',
		messageKey: 'client.moderation_ai_ready',
		unchecked: false,
		connectors: false,
	} );
} );

test( 'every state in which nothing can answer warns that comments go unchecked', () => {
	for ( const state of STATES ) {
		const notice = aiStateNotice( state );
		assert.equal( notice.severity, 'warning', state );
		assert.equal(
			notice.messageKey,
			`client.moderation_ai_${ state }`,
			state
		);
		assert.equal( notice.unchecked, true, state );
	}
} );

test( 'only a site without a provider is sent to Settings → Connectors', () => {
	assert.deepEqual(
		STATES.filter( ( state ) => aiStateNotice( state ).connectors ),
		[ 'no_provider' ]
	);
} );

test( 'a state the app does not know shows nothing', () => {
	for ( const state of [ '', 'toString', 'unknown', null, undefined, 3 ] ) {
		assert.equal( aiStateNotice( state ), null );
	}
} );

test( 'every notice has its text in every language', () => {
	const keys = [ 'ready', ...STATES ].map( ( state ) =>
		aiStateNotice( state ).messageKey.replace( /^client\./, '' )
	);
	for ( const language of readdirSync( LOCALES ) ) {
		const texts = JSON.parse(
			readFileSync(
				new URL( `${ language }/client.json`, LOCALES ),
				'utf8'
			)
		);
		for ( const key of [
			...keys,
			'moderation_ai_unchecked',
			'moderation_ai_connectors',
		] ) {
			assert.ok( texts[ key ]?.trim(), `${ language }: ${ key }` );
		}
	}
} );

test( 'the test outcome is the verdict when the model answered', () => {
	assert.deepEqual(
		testOutcome( { isApproved: false, reason: 'Insults.' }, 'Approved' ),
		{ isApproved: false, reason: 'Insults.', unavailable: null }
	);
	assert.deepEqual( testOutcome( { isApproved: true }, 'Approved' ), {
		isApproved: true,
		reason: 'Approved',
		unavailable: null,
	} );
} );

test( 'the test outcome is no approval when nothing could be asked', () => {
	assert.deepEqual(
		testOutcome(
			{
				isApproved: true,
				reason: 'No AI provider.',
				unavailable: 'no_provider',
			},
			'Approved'
		),
		{
			isApproved: false,
			reason: 'No AI provider.',
			unavailable: 'no_provider',
		}
	);
	assert.equal( testOutcome( undefined, 'Approved' ).isApproved, false );
	assert.equal(
		testOutcome( { isApproved: true, unavailable: '' }, 'x' ).unavailable,
		null
	);
} );

test( 'the defaults are the ones the server applies', () => {
	const provider = readFileSync(
		new URL( 'src/Domain/Moderation/Llm/AiClientProvider.php', ROOT ),
		'utf8'
	);
	assert.match(
		provider,
		new RegExp( `DEFAULT_MAX_TOKENS = ${ DEFAULT_OPTIONS.max_tokens };` )
	);
	assert.match(
		provider,
		new RegExp( `DEFAULT_TIMEOUT_MS = ${ DEFAULT_OPTIONS.timeout };` )
	);
	assert.deepEqual( Object.keys( DEFAULT_OPTIONS ), [
		'max_tokens',
		'timeout',
	] );

	const analysis = readFileSync(
		new URL( 'src/Domain/Moderation/Llm/ModerationAnalysis.php', ROOT ),
		'utf8'
	);
	const [ , literal ] = analysis.match(
		/public const DEFAULT_PROMPT = ([^;]+);/
	);
	const php = [ ...literal.matchAll( /'((?:[^'\\]|\\.)*)'/g ) ]
		.map( ( [ , part ] ) => part.replace( /\\'/g, "'" ) )
		.join( '' );
	assert.equal( DEFAULT_PROMPT, php );
} );
