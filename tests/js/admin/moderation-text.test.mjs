/**
 * The moderation screens' texts (admin-app/src/components/Moderation/moderationText.js, specs/admin-ui-porting.md
 * T13, T14): translations with markup become plain text with user values left exactly as written (defect C2), the
 * search highlight matches literally, and failures show the API's message.
 */
import { before, test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import i18next from 'i18next';
import {
	failureText,
	highlightParts,
	mentions,
	plainTranslation,
	truncateText,
} from '../../../admin-app/src/components/Moderation/moderationText.js';

const LOCALES = new URL( '../../../admin-app/src/locales/', import.meta.url );
const XSS = '<img src=x onerror=alert(1)>';

/** The app's translations of every language, as i18next resources. */
const resources = Object.fromEntries(
	readdirSync( LOCALES ).map( ( language ) => {
		const folder = new URL( `${ language }/`, LOCALES );
		const translation = Object.fromEntries(
			readdirSync( folder )
				.filter( ( file ) => file.endsWith( '.json' ) )
				.map( ( file ) => [
					file.replace( /\.json$/, '' ),
					JSON.parse(
						readFileSync( new URL( file, folder ), 'utf8' )
					),
				] )
		);
		return [ language, { translation } ];
	} )
);

let t;

before( async () => {
	// As the app configures it (platform/i18n): values are not escaped.
	const i18n = i18next.createInstance();
	await i18n.init( {
		resources,
		lng: 'en',
		fallbackLng: 'en',
		interpolation: { escapeValue: false },
	} );
	t = i18n.t.bind( i18n );
} );

test( 'a translation with markup becomes text and the value goes in as written', () => {
	assert.equal(
		plainTranslation( t, 'comments.banConfirmText', { user: 'Ana' } ),
		'You are about to ban Ana from commenting'
	);
	assert.equal(
		plainTranslation( t, 'comments.banConfirmText', { user: XSS } ),
		`You are about to ban ${ XSS } from commenting`
	);
	assert.equal(
		plainTranslation( t, 'reports.confirmUnhideText', {
			comment: '<b>bold</b>\n<i>x</i>',
		} ),
		'Are you sure you want to make this comment visible again?\n\n<b>bold</b>\n<i>x</i>'
	);
} );

test( 'line breaks stay and the rest of the markup goes, in every language', () => {
	for ( const language of Object.keys( resources ) ) {
		const tl = ( key, options ) => t( key, { ...options, lng: language } );
		for ( const [ key, name ] of [
			[ 'comments.banConfirmText', 'user' ],
			[ 'comments.bannedText', 'user' ],
			[ 'reports.confirmHideText', 'comment' ],
			[ 'reports.confirmUnhideText', 'comment' ],
		] ) {
			const text = plainTranslation( tl, key, { [ name ]: XSS } );

			assert.ok( text.includes( XSS ), `${ language } ${ key }` );
			assert.equal(
				text.replace( XSS, '' ).match( /<|>|\*\*|\u0001/ ),
				null,
				`${ language } ${ key }: ${ text }`
			);
		}
	}
	assert.match(
		plainTranslation( t, 'reports.confirmHideText', { comment: 'Hi' } ),
		/^Are you sure you want to hide this comment\?\n\nHi\n\nYou can make it visible again/
	);
} );

test( 'no language says a hide is reversible only in the database (decision D77)', () => {
	const database = {
		ar: 'قاعدة البيانات',
		de: 'Datenbank',
		en: 'database',
		es: 'base de datos',
		fr: 'base de données',
		he: 'מסד הנתונים',
		hi: 'डेटाबेस',
		it: 'database',
		ja: 'データベース',
		pt: 'base de dados',
		ru: 'базу данных',
		zh: '数据库',
	};
	assert.deepEqual(
		Object.keys( database ).sort(),
		Object.keys( resources ).sort()
	);
	for ( const [ language, word ] of Object.entries( database ) ) {
		const hide = t( 'reports.confirmHideText', { lng: language } );
		assert.ok( ! hide.includes( word ), `${ language }: ${ hide }` );
	}
	assert.equal(
		t( 'comments.deleteConfirmText' ),
		'The comment will be hidden from the site but not permanently deleted.'
	);
} );

test( 'a value that looks like a slot or a placeholder is not expanded', () => {
	assert.equal(
		plainTranslation( t, 'comments.bannedText', {
			user: '\u00010\u0001 {{user}} $&',
		} ),
		'User \u00010\u0001 {{user}} $& has been banned'
	);
	assert.doesNotMatch(
		plainTranslation( t, 'comments.bannedText', { user: null } ),
		/null|undefined/
	);
} );

test( 'the search highlight matches the term literally and ignores case', () => {
	assert.deepEqual( highlightParts( 'Hello (world) and WORLD', '(world)' ), [
		{ text: 'Hello ', match: false },
		{ text: '(world)', match: true },
		{ text: ' and WORLD', match: false },
	] );
	assert.deepEqual( highlightParts( 'a.b axb', 'A.B' ), [
		{ text: 'a.b', match: true },
		{ text: ' axb', match: false },
	] );
	assert.deepEqual( highlightParts( XSS, '' ), [
		{ text: XSS, match: false },
	] );
	assert.deepEqual( highlightParts( null, 'x' ), [] );
	assert.doesNotThrow( () => highlightParts( 'text', '[(*' ) );
} );

test( 'replies that mention the search start expanded', () => {
	assert.equal( mentions( 'Some Reply', 'reply' ), true );
	assert.equal( mentions( 'Some Reply', '' ), false );
	assert.equal( mentions( undefined, 'x' ), false );
} );

test( 'long texts are shortened to 150 characters', () => {
	assert.equal( truncateText( 'a'.repeat( 150 ) ), 'a'.repeat( 150 ) );
	assert.equal(
		truncateText( 'a'.repeat( 151 ) ),
		`${ 'a'.repeat( 150 ) }...`
	);
	assert.equal( truncateText( 'abcdef', 3 ), 'abc...' );
	assert.equal( truncateText( undefined ), '' );
} );

test( 'a failure shows what the API module threw, the API error or the fallback', () => {
	assert.equal(
		failureText( 'Error hiding comment', 'x' ),
		'Error hiding comment'
	);
	assert.equal(
		failureText(
			{ response: { data: { error: 'Comment not found' } } },
			'x'
		),
		'Comment not found'
	);
	assert.equal(
		failureText( new Error( 'network' ), 'Fallback' ),
		'Fallback'
	);
	assert.equal( failureText( '', 'Fallback' ), 'Fallback' );
} );
