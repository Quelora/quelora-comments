/**
 * Fails when a translation set of the plugin is incomplete or out of date (decision D60, stage 6.3):
 *
 * - the admin app (`admin-app/src/locales/<language>/*.json`): every key of English is in each of the 12 languages,
 *   no language has a key English lacks, every key the app's code names (`t( 'file.key' )`, a key in a string
 *   literal, or a template literal such as `t( \`jobs.status.${ value }\` )`) is in English, and every English key is
 *   named by the code;
 * - the vendored widget (`widget/locales/<language>/*.json`, built in Quelora/quelora-comments-widget and not edited here):
 *   its build fills a key a language lacks with the English text, so every key of English is in every language, and
 *   the keys of a language that hold the English text are exactly those `tools/i18n-untranslated.json` lists, either
 *   as untranslated (`widget`) or as translated by the English text itself (`widgetSameAsEnglish`, by language or
 *   under `*` for every language: language names, "Info"). A new widget build that brings a key without its
 *   translation fails until the key is listed, and one that translates a listed key asks for the list to shrink;
 * - the e-mail messages (`languages/quelora/<language>.json`): the keys missing from a language are exactly those
 *   `tools/i18n-untranslated.json` lists, so a new set that loses a key fails, and one that adds it back asks for the
 *   list to shrink;
 * - the admin keys `tools/i18n-untranslated.json` lists as untranslated still hold the English text;
 * - `docs/i18n-missing.md`, the list for translators, is the one this script writes (`--write`).
 *
 * With `--pot <file>`, compares instead a freshly generated template with `languages/quelora-comments.pot`, apart from
 * the creation date, and deletes the generated file: `npm run i18n:check:pot` makes one with `wp i18n make-pot` in the
 * tests site (`tools/make-pot.sh`), so a gettext string added, changed or removed without `npm run i18n:pot` fails.
 *
 * Offline and fast: `node tools/check-i18n.mjs` (`npm run i18n:check`, part of `npm run verify`).
 */
import {
	existsSync,
	readdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath( new URL( '../', import.meta.url ) );

/** The 12 languages of the widget and the admin app. */
const LANGUAGES = [
	'ar',
	'de',
	'en',
	'es',
	'fr',
	'he',
	'hi',
	'it',
	'ja',
	'pt',
	'ru',
	'zh',
];

const ADMIN_LOCALES = 'admin-app/src/locales';
const ADMIN_SOURCES = 'admin-app/src';
const LOCALE_MAP = 'admin-app/src/platform/i18n/localeMap.js';
const WIDGET_LOCALES = 'widget/locales';
const EMAIL_LOCALES = 'languages/quelora';
const POT = 'languages/quelora-comments.pot';
const UNTRANSLATED = 'tools/i18n-untranslated.json';
const DOC = 'docs/i18n-missing.md';

const errors = [];

/**
 * Reads a JSON file of the repository.
 *
 * @param {string} path Its path from the root.
 * @return {Object} Its value.
 */
function readJson( path ) {
	try {
		return JSON.parse( readFileSync( join( ROOT, path ), 'utf8' ) );
	} catch ( error ) {
		errors.push( `${ path }: ${ error.message }` );
		return {};
	}
}

/**
 * The leaves of a translation object as dotted keys.
 *
 * @param {Object} object The object.
 * @param {string} prefix The key of the object.
 * @param {Object} out    Where the leaves go.
 * @return {Object<string, string>} Values by key.
 */
function flatten( object, prefix = '', out = {} ) {
	for ( const [ key, value ] of Object.entries( object ) ) {
		const path = prefix ? `${ prefix }.${ key }` : key;
		if ( value && typeof value === 'object' && ! Array.isArray( value ) ) {
			flatten( value, path, out );
		} else {
			out[ path ] = value;
		}
	}
	return out;
}

/**
 * The JSON files of a folder.
 *
 * @param {string} folder The folder, from the root.
 * @return {string[]} Their names, sorted.
 */
function jsonFiles( folder ) {
	return readdirSync( join( ROOT, folder ) )
		.filter( ( file ) => file.endsWith( '.json' ) )
		.sort();
}

/**
 * A language of a set kept as one JSON file per namespace (`<namespace>.<key>`).
 *
 * @param {string} folder   The set's folder.
 * @param {string} language The language.
 * @return {Object<string, string>} Values by key.
 */
function namespaced( folder, language ) {
	const keys = {};
	for ( const file of jsonFiles( `${ folder }/${ language }` ) ) {
		flatten(
			readJson( `${ folder }/${ language }/${ file }` ),
			file.replace( /\.json$/, '' ),
			keys
		);
	}
	return keys;
}

/**
 * Checks that a set has exactly the 12 languages.
 *
 * @param {string}   label The set.
 * @param {string[]} found Its languages.
 */
function checkLanguages( label, found ) {
	const missing = LANGUAGES.filter(
		( language ) => ! found.includes( language )
	);
	const extra = found.filter(
		( language ) => ! LANGUAGES.includes( language )
	);
	if ( missing.length || extra.length ) {
		errors.push(
			`${ label }: languages differ from the 12 (missing: ${ missing.join( ', ' ) || 'none' }; ` +
				`extra: ${ extra.join( ', ' ) || 'none' })`
		);
	}
}

/**
 * Keys of English missing from each other language.
 *
 * @param {Object<string, Object<string, string>>} set Values by key, by language.
 * @return {Object<string, string[]>} Missing keys by language (languages without any are left out).
 */
function missingKeys( set ) {
	const missing = {};
	for ( const language of LANGUAGES ) {
		const keys = Object.keys( set.en ).filter(
			( key ) => ! ( key in set[ language ] )
		);
		if ( keys.length ) {
			missing[ language ] = keys;
		}
	}
	return missing;
}

/**
 * The source files of the admin app (not its translations).
 *
 * @param {string}   folder A folder, from the root.
 * @param {string[]} files  Where the paths go.
 * @return {string[]} Their paths.
 */
function sources( folder, files = [] ) {
	for ( const entry of readdirSync( join( ROOT, folder ), {
		withFileTypes: true,
	} ) ) {
		const path = `${ folder }/${ entry.name }`;
		if ( entry.isDirectory() ) {
			if ( path !== ADMIN_LOCALES ) {
				sources( path, files );
			}
		} else if ( /\.(js|jsx|mjs)$/.test( entry.name ) ) {
			files.push( path );
		}
	}
	return files;
}

/**
 * Escapes a string for a regular expression.
 *
 * @param {string} text The string.
 * @return {string} The escaped string.
 */
function escapeRegExp( text ) {
	return text.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
}

/**
 * The admin app: 12 languages with English's keys, and English's keys those the code names.
 *
 * @param {Object} untranslated Keys that hold the English text, by language.
 * @return {Object<string, Object<string, string>>} Values by key, by language.
 */
function checkAdmin( untranslated ) {
	const languages = readdirSync( join( ROOT, ADMIN_LOCALES ), {
		withFileTypes: true,
	} )
		.filter( ( entry ) => entry.isDirectory() )
		.map( ( entry ) => entry.name );
	checkLanguages( ADMIN_LOCALES, languages );
	const supported = [
		...readFileSync( join( ROOT, LOCALE_MAP ), 'utf8' ).matchAll(
			/code: '([a-z]+)'/g
		),
	].map( ( match ) => match[ 1 ] );
	checkLanguages( `${ LOCALE_MAP } SUPPORTED_LOCALES`, supported );

	const set = {};
	const files = jsonFiles( `${ ADMIN_LOCALES }/en` );
	for ( const language of LANGUAGES ) {
		if ( ! languages.includes( language ) ) {
			set[ language ] = {};
			continue;
		}
		const own = jsonFiles( `${ ADMIN_LOCALES }/${ language }` );
		if ( own.join() !== files.join() ) {
			errors.push(
				`${ ADMIN_LOCALES }/${ language }: files differ from en (${ own.join( ', ' ) })`
			);
		}
		set[ language ] = namespaced( ADMIN_LOCALES, language );
	}

	for ( const [ language, keys ] of Object.entries( missingKeys( set ) ) ) {
		errors.push(
			`${ ADMIN_LOCALES }/${ language }: ${ keys.length } English key(s) missing (fill them with the English ` +
				`text and list them in ${ UNTRANSLATED }): ${ keys.join( ', ' ) }`
		);
	}
	for ( const language of LANGUAGES ) {
		const extra = Object.keys( set[ language ] ).filter(
			( key ) => ! ( key in set.en )
		);
		if ( extra.length ) {
			errors.push(
				`${ ADMIN_LOCALES }/${ language }: key(s) English does not have: ${ extra.join( ', ' ) }`
			);
		}
	}

	// The keys the code names.
	const namespaces = new Set(
		files.map( ( file ) => file.replace( /\.json$/, '' ) )
	);
	const english = Object.keys( set.en );
	const used = new Set();
	const named = new Set();
	const patterns = [];
	for ( const file of sources( ADMIN_SOURCES ) ) {
		const code = readFileSync( join( ROOT, file ), 'utf8' );
		for ( const [ , , key ] of code.matchAll(
			/(['"])([A-Za-z]\w*(?:\.\w+)+)\1/g
		) ) {
			if (
				namespaces.has( key.split( '.' )[ 0 ] ) &&
				! /\.(php|js|json|css|html)$/.test( key )
			) {
				named.add( `${ key }\u0000${ file }` );
			}
		}
		// A key template starts with its namespace right after the backtick, so one nested in another template
		// (`${ t( `reports.types.${ type }` ) } (${ count })`) is read from its own backtick.
		for ( const [ , template ] of code.matchAll(
			/`([A-Za-z]\w*\.[^`]*\$\{[^`]*)`/g
		) ) {
			if ( namespaces.has( template.split( '.' )[ 0 ] ) ) {
				const pieces = template
					.split( /\$\{[^}]*\}/ )
					.map( escapeRegExp );
				patterns.push( {
					template,
					file,
					regexp: new RegExp( `^${ pieces.join( '[\\w.]+' ) }$` ),
				} );
			}
		}
	}
	for ( const entry of named ) {
		const [ key, file ] = entry.split( '\u0000' );
		if ( key in set.en ) {
			used.add( key );
		} else if (
			! english.some( ( other ) => other.startsWith( `${ key }.` ) )
		) {
			errors.push(
				`${ file }: names '${ key }', which English (${ ADMIN_LOCALES }/en) does not have`
			);
		}
	}
	for ( const { template, file, regexp } of patterns ) {
		const matched = english.filter( ( key ) => regexp.test( key ) );
		if ( ! matched.length ) {
			errors.push(
				`${ file }: \`${ template }\` names no key of English`
			);
		}
		matched.forEach( ( key ) => used.add( key ) );
	}
	const unused = english.filter( ( key ) => ! used.has( key ) );
	if ( unused.length ) {
		errors.push(
			`${ ADMIN_LOCALES }/en: ${ unused.length } key(s) the code never names (remove them from every ` +
				`language): ${ unused.join( ', ' ) }`
		);
	}

	// Keys listed as untranslated still hold the English text.
	for ( const [ language, keys ] of Object.entries( untranslated ) ) {
		for ( const key of keys ) {
			if ( ! ( key in set.en ) ) {
				errors.push(
					`${ UNTRANSLATED }: admin.${ language } lists '${ key }', which English does not have`
				);
			} else if (
				key in ( set[ language ] || {} ) &&
				set[ language ][ key ] !== set.en[ key ]
			) {
				errors.push(
					`${ UNTRANSLATED }: admin.${ language } lists '${ key }', which is translated now: remove it ` +
						`and run npm run i18n:doc`
				);
			}
		}
	}
	return set;
}

/**
 * A set shipped as it was (the e-mail messages): the keys missing from each language are exactly the listed ones.
 *
 * @param {string}                                 label  The set's folder.
 * @param {Object<string, Object<string, string>>} set    Values by key, by language.
 * @param {Object<string, string[]>}               listed The keys `tools/i18n-untranslated.json` lists as missing.
 * @param {string}                                 name   The set's entry in that file.
 */
function checkGaps( label, set, listed, name ) {
	const missing = missingKeys( set );
	for ( const language of LANGUAGES ) {
		const found = missing[ language ] || [];
		const expected = listed[ language ] || [];
		const added = found.filter( ( key ) => ! expected.includes( key ) );
		const back = expected.filter( ( key ) => ! found.includes( key ) );
		if ( added.length ) {
			errors.push(
				`${ label }/${ language }: English key(s) missing: ${ added.join( ', ' ) }`
			);
		}
		if ( back.length ) {
			errors.push(
				`${ UNTRANSLATED }: ${ name }.${ language } lists key(s) ${ label } has now: ${ back.join( ', ' ) } ` +
					`(remove them and run npm run i18n:doc)`
			);
		}
		const extra = Object.keys( set[ language ] ).filter(
			( key ) => ! ( key in set.en )
		);
		if ( extra.length ) {
			errors.push(
				`${ label }/${ language }: key(s) English does not have: ${ extra.join( ', ' ) }`
			);
		}
	}
}

/**
 * The vendored widget: every key of English in every language, and the keys that hold the English text exactly the
 * listed ones.
 *
 * @param {string}                                 label        The set's folder.
 * @param {Object<string, Object<string, string>>} set          Values by key, by language.
 * @param {Object<string, string[]>}               untranslated Keys that hold the English text until translated.
 * @param {Object<string, string[]>}               same         Keys translated by the English text itself, by
 *                                                              language, and under `*` for every language.
 */
function checkWidget( label, set, untranslated, same ) {
	for ( const [ language, keys ] of Object.entries( missingKeys( set ) ) ) {
		errors.push(
			`${ label }/${ language }: English key(s) missing (the widget build fills them with English; was it ` +
				`built without that step?): ${ keys.join( ', ' ) }`
		);
	}
	for ( const language of LANGUAGES.filter( ( code ) => code !== 'en' ) ) {
		const values = set[ language ];
		const extra = Object.keys( values ).filter(
			( key ) => ! ( key in set.en )
		);
		if ( extra.length ) {
			errors.push(
				`${ label }/${ language }: key(s) English does not have: ${ extra.join( ', ' ) }`
			);
		}
		const lists = {
			widget: untranslated[ language ] || [],
			widgetSameAsEnglish: [
				...( same[ '*' ] || [] ),
				...( same[ language ] || [] ),
			],
		};
		for ( const [ name, keys ] of Object.entries( lists ) ) {
			for ( const key of keys ) {
				if ( ! ( key in set.en ) ) {
					errors.push(
						`${ UNTRANSLATED }: ${ name } lists '${ key }' for ${ language }, which English does not have`
					);
				} else if ( key in values && values[ key ] !== set.en[ key ] ) {
					errors.push(
						`${ UNTRANSLATED }: ${ name } lists '${ key }' for ${ language }, which is translated now: ` +
							`remove it and run npm run i18n:doc`
					);
				}
			}
		}
		const both = lists.widget.filter( ( key ) =>
			lists.widgetSameAsEnglish.includes( key )
		);
		if ( both.length ) {
			errors.push(
				`${ UNTRANSLATED }: widget and widgetSameAsEnglish both list for ${ language }: ${ both.join( ', ' ) }`
			);
		}
		const unlisted = Object.keys( set.en ).filter(
			( key ) =>
				values[ key ] === set.en[ key ] &&
				! lists.widget.includes( key ) &&
				! lists.widgetSameAsEnglish.includes( key )
		);
		if ( unlisted.length ) {
			errors.push(
				`${ label }/${ language }: key(s) holding the English text that ${ UNTRANSLATED } does not list (add ` +
					`them to widget.${ language } when untranslated, to widgetSameAsEnglish when the translation is ` +
					`the English text, and run npm run i18n:doc): ${ unlisted.join( ', ' ) }`
			);
		}
	}
}

/**
 * The entries of a gettext template: `{ msgid, references }`, the header left out.
 *
 * @param {string} text The template.
 * @return {Array<{msgid: string, references: string[]}>} Its entries.
 */
function potEntries( text ) {
	const entries = [];
	for ( const block of text.split( /\n\n+/ ) ) {
		const references = [];
		let msgid = null;
		let reading = false;
		for ( const line of block.split( '\n' ) ) {
			if ( line.startsWith( '#: ' ) ) {
				references.push( ...line.slice( 3 ).split( ' ' ) );
			} else if ( line.startsWith( 'msgid ' ) ) {
				msgid = JSON.parse( line.slice( 6 ) );
				reading = true;
			} else if ( reading && line.startsWith( '"' ) ) {
				msgid += JSON.parse( line );
			} else {
				reading = false;
			}
		}
		if ( msgid ) {
			entries.push( { msgid, references } );
		}
	}
	return entries;
}

/**
 * A Markdown table cell.
 *
 * @param {string} text The text.
 * @return {string} The cell.
 */
function cell( text ) {
	return String( text ).replace( /\|/g, '\\|' ).replace( /\n/g, ' ' );
}

/**
 * A table of keys, their English text and the languages they are missing from.
 *
 * @param {Object<string, string[]>} byLanguage Keys by language.
 * @param {Object<string, string>}   english    English values by key.
 * @return {string} The table, or a sentence when there is none.
 */
function keyTable( byLanguage, english ) {
	const languages = new Map();
	for ( const [ language, keys ] of Object.entries( byLanguage ) ) {
		for ( const key of keys ) {
			languages.set( key, [
				...( languages.get( key ) || [] ),
				language,
			] );
		}
	}
	if ( ! languages.size ) {
		return 'None.\n';
	}
	const order = Object.keys( english );
	const rows = [ ...languages.keys() ]
		.sort( ( a, b ) => order.indexOf( a ) - order.indexOf( b ) )
		.map(
			( key ) =>
				`| \`${ key }\` | ${ cell( english[ key ] ) } | ${ languages.get( key ).sort().join( ', ' ) } |`
		);
	return (
		[ '| Key | English text | Languages |', '|---|---|---|', ...rows ].join(
			'\n'
		) + '\n'
	);
}

/**
 * The list for translators.
 *
 * @param {Object} untranslated `tools/i18n-untranslated.json`.
 * @param {Object} sets         Values by key, by language, of `admin`, `widget` and `email`.
 * @return {string} The Markdown document.
 */
function missingDocument( untranslated, sets ) {
	const entries = potEntries( readFileSync( join( ROOT, POT ), 'utf8' ) );
	const email = entries.filter( ( entry ) =>
		entry.references.some( ( reference ) =>
			reference.startsWith( 'src/Domain/Notifications/Email/' )
		)
	);
	const count = ( byLanguage ) =>
		LANGUAGES.filter( ( language ) => byLanguage[ language ] )
			.map(
				( language ) =>
					`${ language } ${ byLanguage[ language ].length }`
			)
			.join( ', ' ) || 'none';
	return `# Missing translations

Generated by \`npm run i18n:doc\` (\`tools/check-i18n.mjs --write\`) from \`${ UNTRANSLATED }\` and the translation
files; do not edit by hand. \`npm run i18n:check\` (part of \`npm run verify\`) fails when a key is missing that is not
listed here, or when a listed one has been translated. The 12 languages are ${ LANGUAGES.join( ', ' ) }.

## Admin app (\`${ ADMIN_LOCALES }/\`)

Every English key is in every language. The keys below hold the English text until a translator replaces it
(${ count( untranslated.admin ) }); remove a key from \`${ UNTRANSLATED }\` once it is translated.

${ keyTable( untranslated.admin, sets.admin ) }
## Widget (\`${ WIDGET_LOCALES }/\`, vendored)

Built in \`Quelora/quelora-comments-widget\` and copied unchanged: translate these there and vendor the widget again.
Its build fills a key a language lacks with the English text, so every key is in every language and a reader sees
English instead of \`{{key}}\`. Keys whose translation is the English text itself (language names, "Info") are listed
apart, as \`widgetSameAsEnglish\` in \`${ UNTRANSLATED }\`. The keys below hold the English text until a
translator replaces it (${ count( untranslated.widget ) }).

${ keyTable( untranslated.widget, sets.widget ) }
## E-mail messages (\`${ EMAIL_LOCALES }/\`)

The Quelora server's notification texts, shipped as they were. A missing key falls back to English when it is read
(\`EmailMessages\`). The plugin sends only the \`comment\`, \`post_mentioned\` and \`email.*\` messages, which every
language has; the keys below are not sent today (${ count( untranslated.email ) }).

${ keyTable( untranslated.email, sets.email ) }
## WordPress strings (gettext)

The plugin ships no \`.po\` or \`.mo\` file: \`${ POT }\` holds the ${ entries.length } strings WordPress renders (PHP and
the post editor scripts), and their translations come from the language packs of translate.wordpress.org (decision
D60 keeps i18next for the widget and the admin app). Until a language has a pack, these strings are in English, among
them the fixed strings of the notification e-mail, whose body is in the recipient's language:

${ email.map( ( entry ) => `- ${ entry.msgid }` ).join( '\n' ) }
`;
}

/**
 * Compares a generated template with the committed one, apart from the creation date, and deletes it.
 *
 * @param {string} generated The generated template's path.
 */
function checkPot( generated ) {
	const read = ( path ) =>
		readFileSync( path, 'utf8' )
			.split( '\n' )
			.filter( ( line ) => ! line.startsWith( '"POT-Creation-Date: ' ) );
	try {
		const fresh = read( generated );
		const committed = read( join( ROOT, POT ) );
		const length = Math.max( fresh.length, committed.length );
		for ( let index = 0; index < length; index++ ) {
			if ( fresh[ index ] !== committed[ index ] ) {
				errors.push(
					`${ POT } is out of date (run npm run i18n:pot): from line ${ index + 1 } of the generated ` +
						`template, ${ JSON.stringify( fresh[ index ] ?? '' ) } instead of ` +
						`${ JSON.stringify( committed[ index ] ?? '' ) }`
				);
				break;
			}
		}
	} finally {
		rmSync( generated, { force: true } );
	}
}

const args = process.argv.slice( 2 );
if ( args[ 0 ] === '--pot' ) {
	if ( ! args[ 1 ] || ! existsSync( args[ 1 ] ) ) {
		errors.push( `--pot: no generated template at ${ args[ 1 ] }` );
	} else {
		checkPot( args[ 1 ] );
	}
} else {
	const untranslated = readJson( UNTRANSLATED );
	const sets = { admin: checkAdmin( untranslated.admin || {} ) };

	for ( const [ name, folder, load ] of [
		[
			'widget',
			WIDGET_LOCALES,
			( language ) => namespaced( WIDGET_LOCALES, language ),
		],
		[
			'email',
			EMAIL_LOCALES,
			( language ) =>
				flatten( readJson( `${ EMAIL_LOCALES }/${ language }.json` ) ),
		],
	] ) {
		const found = readdirSync( join( ROOT, folder ) ).map( ( entry ) =>
			entry.replace( /\.json$/, '' )
		);
		checkLanguages( folder, found );
		sets[ name ] = Object.fromEntries(
			LANGUAGES.map( ( language ) => [
				language,
				found.includes( language ) ? load( language ) : {},
			] )
		);
		if ( name === 'widget' ) {
			checkWidget(
				folder,
				sets.widget,
				untranslated.widget || {},
				untranslated.widgetSameAsEnglish || {}
			);
		} else {
			checkGaps( folder, sets[ name ], untranslated[ name ] || {}, name );
		}
	}

	const wanted = missingDocument(
		{
			admin: untranslated.admin || {},
			widget: untranslated.widget || {},
			email: untranslated.email || {},
		},
		{ admin: sets.admin.en, widget: sets.widget.en, email: sets.email.en }
	);
	if ( args[ 0 ] === '--write' ) {
		writeFileSync( join( ROOT, DOC ), wanted );
	} else if (
		! existsSync( join( ROOT, DOC ) ) ||
		readFileSync( join( ROOT, DOC ), 'utf8' ) !== wanted
	) {
		errors.push( `${ DOC } is out of date (run npm run i18n:doc)` );
	}
}

if ( errors.length ) {
	console.error( `Translation check failed:\n- ${ errors.join( '\n- ' ) }` );
	process.exit( 1 );
}
console.log(
	args[ 0 ] === '--pot'
		? `${ POT } is up to date.`
		: `Translations complete in ${ LANGUAGES.length } languages (${ DOC } lists what still holds English or ` +
				'is missing).'
);
