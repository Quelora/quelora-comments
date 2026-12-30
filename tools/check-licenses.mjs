/**
 * Fails when the licensing of a release is not what docs/licenses.md says it is:
 *
 * - every file a release ships (the repository's files without the `export-ignore` ones, as `git archive` packs them,
 *   untracked files included so a new file is caught before its commit) matches a row of the inventory table of
 *   docs/licenses.md, every row matches a shipped file, and every row's license is one a release may bundle;
 * - every license of THIRD-PARTY-NOTICES.txt's lists is one a release may bundle;
 * - every PHP, JavaScript and CSS source file of the plugin (`src/`, `admin-app/`, `blocks/`, the root's PHP
 *   files) says `SPDX-License-Identifier: MIT` in its first comment, and no shipped file names another SPDX
 *   license;
 * - `LICENSE` is the MIT license and ships, and the plugin header, `readme.txt`, `composer.json` and `package.json`
 *   say MIT.
 *
 * Offline and fast: `node tools/check-licenses.mjs` (`npm run licenses:check`, part of `npm run verify`).
 */
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath( new URL( '../', import.meta.url ) );

/**
 * Licenses a release may bundle: permissive ones that allow distribution with the MIT-licensed plugin and on
 * WordPress.org (GPL-compatible). Copyleft (GPL, LGPL, AGPL, MPL, SSPL), non-commercial and unlicensed code is not
 * among them.
 */
const ALLOWED = new Set( [
	'0BSD',
	'Apache-2.0',
	'BSD-2-Clause',
	'BSD-3-Clause',
	'ISC',
	'MIT',
	'Unicode-3.0',
	'Unlicense',
	'Zlib',
] );

/** Source files that must carry the SPDX header. */
const HEADER_FILES =
	/^(src\/.+\.(php|js)|(admin-app|blocks)\/.+\.(js|jsx|css)|[^/]+\.php)$/;

/** Text files read for SPDX identifiers (the others are binary or data). */
const TEXT_FILES = /\.(php|js|jsx|mjs|cjs|css|md|txt|json)$|^[^.]+$/;

const errors = [];

/**
 * Runs git in the repository.
 *
 * @param {string[]} args  Its arguments.
 * @param {string}   input Its standard input.
 * @return {string} Its output.
 */
function git( args, input = '' ) {
	return execFileSync( 'git', args, {
		cwd: ROOT,
		input,
		encoding: 'utf8',
		maxBuffer: 64 * 1024 * 1024,
	} );
}

/**
 * The files a release ships: the repository's files, tracked or not (ignored ones aside), without those that are
 * export-ignore or in an export-ignore folder, as `git archive` leaves them out.
 *
 * @return {string[]} Their paths, sorted.
 */
function shippedFiles() {
	const files = [
		...new Set(
			git( [
				'ls-files',
				'-z',
				'--cached',
				'--others',
				'--exclude-standard',
			] )
				.split( '\0' )
				.filter( Boolean )
				// A tracked file deleted in the working tree (a rebuilt chunk) does not ship.
				.filter( ( file ) => existsSync( join( ROOT, file ) ) )
		),
	];
	const paths = new Set( files );
	for ( const file of files ) {
		const parts = file.split( '/' );
		for ( let i = 1; i < parts.length; i++ ) {
			paths.add( parts.slice( 0, i ).join( '/' ) );
		}
	}
	const attributes = git(
		[ 'check-attr', '-z', '--stdin', 'export-ignore' ],
		[ ...paths ].join( '\0' )
	).split( '\0' );
	const ignored = new Set();
	for ( let i = 0; i + 2 < attributes.length; i += 3 ) {
		if ( attributes[ i + 2 ] === 'set' ) {
			ignored.add( attributes[ i ] );
		}
	}
	return files
		.filter( ( file ) => {
			const parts = file.split( '/' );
			return ! parts.some( ( part, i ) =>
				ignored.has( parts.slice( 0, i + 1 ).join( '/' ) )
			);
		} )
		.sort();
}

/**
 * Whether an SPDX license expression without parentheses only uses licenses a release may bundle: one of the choices
 * of an OR, every part of an AND.
 *
 * @param {string} expression The expression.
 * @return {boolean} Whether it is allowed.
 */
function allowedFlat( expression ) {
	return expression
		.split( /\s+OR\s+/ )
		.some( ( choice ) =>
			choice
				.split( /\s+AND\s+/ )
				.every( ( id ) => ALLOWED.has( id.trim() ) )
		);
}

/**
 * Whether an SPDX license expression only uses licenses a release may bundle. Parentheses are resolved from the
 * innermost; the old `MIT/Apache-2.0` form is read as OR.
 *
 * @param {string} expression The expression.
 * @return {boolean} Whether it is allowed.
 */
function allowed( expression ) {
	let text = expression.replace( /\//g, ' OR ' );
	let previous;
	do {
		previous = text;
		text = text.replace( /\(([^()]*)\)/g, ( match, inner ) =>
			allowedFlat( inner ) ? 'MIT' : 'NOASSERTION'
		);
	} while ( text !== previous );
	return allowedFlat( text.trim() );
}

/**
 * A path pattern of the inventory as a regular expression: `**` matches any part of a path, `*` any part of a
 * file or folder name.
 *
 * @param {string} pattern The pattern.
 * @return {RegExp} The expression.
 */
function globToRegExp( pattern ) {
	const source = pattern
		.split( /(\*\*\/|\*\*|\*)/ )
		.map( ( part ) => {
			if ( part === '**/' ) {
				return '(?:.*/)?';
			}
			if ( part === '**' ) {
				return '.*';
			}
			if ( part === '*' ) {
				return '[^/]*';
			}
			return part.replace( /[.+?^${}()|[\]\\]/g, '\\$&' );
		} )
		.join( '' );
	return new RegExp( `^${ source }$` );
}

/**
 * The rows of the inventory table of docs/licenses.md, between its `shipped-files` markers.
 *
 * @return {{patterns: string[], license: string}[]} The rows.
 */
function inventory() {
	const doc = readFileSync( join( ROOT, 'docs/licenses.md' ), 'utf8' );
	const table = doc.match(
		/<!-- shipped-files:start -->([\s\S]*?)<!-- shipped-files:end -->/
	);
	if ( ! table ) {
		throw new Error( 'docs/licenses.md has no shipped-files table.' );
	}
	return table[ 1 ]
		.split( '\n' )
		.filter( ( line ) => /^\|\s*`/.test( line ) )
		.map( ( line ) => {
			const cells = line.split( '|' ).map( ( cell ) => cell.trim() );
			return {
				patterns: [ ...cells[ 1 ].matchAll( /`([^`]+)`/g ) ].map(
					( match ) => match[ 1 ]
				),
				license: cells[ 3 ],
			};
		} );
}

/**
 * Checks that every shipped file is in the inventory with an allowed license, and every row still matches a file.
 *
 * @param {string[]} files The shipped files.
 */
function checkInventory( files ) {
	const rows = inventory().map( ( row ) => ( {
		...row,
		regexps: row.patterns.map( globToRegExp ),
		used: false,
	} ) );
	for ( const row of rows ) {
		if ( ! allowed( row.license ) ) {
			errors.push(
				`docs/licenses.md: ${ row.patterns.join(
					', '
				) } has license "${ row.license }", which a release may not bundle.`
			);
		}
	}
	for ( const file of files ) {
		const matching = rows.filter( ( row ) =>
			row.regexps.some( ( regexp ) => regexp.test( file ) )
		);
		if ( ! matching.length ) {
			errors.push(
				`${ file } ships but is not in the inventory of docs/licenses.md.`
			);
		}
		matching.forEach( ( row ) => ( row.used = true ) );
	}
	for ( const row of rows.filter( ( { used } ) => ! used ) ) {
		errors.push(
			`docs/licenses.md: ${ row.patterns.join(
				', '
			) } matches no shipped file.`
		);
	}
}

/**
 * Checks the license of every component THIRD-PARTY-NOTICES.txt lists.
 */
function checkNotices() {
	const notices = readFileSync(
		join( ROOT, 'THIRD-PARTY-NOTICES.txt' ),
		'utf8'
	);
	const lines = notices.split( '\nLICENSE TEXTS\n' )[ 0 ].split( '\n' );
	let count = 0;
	for ( const line of lines ) {
		// `- name version (license)`, the license being the last parenthesis that is not a note in brackets.
		const match = line.match(
			/^- (.+?) \(((?:[^()]|\([^()]*\))+)\)(?: \[.*\])?(?: compile time)?$/
		);
		if ( ! match ) {
			if ( line.startsWith( '- ' ) ) {
				errors.push(
					`THIRD-PARTY-NOTICES.txt: no license read from "${ line }".`
				);
			}
			continue;
		}
		count++;
		if ( ! allowed( match[ 2 ] ) ) {
			errors.push(
				`THIRD-PARTY-NOTICES.txt: ${ match[ 1 ] } is under "${ match[ 2 ] }", which a release may not bundle.`
			);
		}
	}
	if ( count === 0 ) {
		errors.push( 'THIRD-PARTY-NOTICES.txt lists no component.' );
	}
}

/**
 * Checks the SPDX headers of the plugin's sources, and that no shipped file names a license other than MIT.
 *
 * @param {string[]} files The shipped files.
 */
function checkHeaders( files ) {
	for ( const file of files.filter( ( name ) => TEXT_FILES.test( name ) ) ) {
		const text = readFileSync( join( ROOT, file ), 'utf8' );
		for ( const [ , id ] of text.matchAll(
			/SPDX-License-Identifier:\s*([\w.+-]*\w)/g
		) ) {
			if ( id !== 'MIT' ) {
				errors.push(
					`${ file } says SPDX-License-Identifier: ${ id }, not MIT.`
				);
			}
		}
		if ( HEADER_FILES.test( file ) ) {
			const header = text
				.replace( /^<\?php\s*/, '' )
				.match( /^\/\*[\s\S]*?\*\// );
			if (
				! header ||
				! header[ 0 ].includes( 'SPDX-License-Identifier: MIT' )
			) {
				errors.push(
					`${ file } lacks "SPDX-License-Identifier: MIT" in its first comment.`
				);
			}
		}
	}
}

/**
 * Checks the plugin's own license: the LICENSE file, and the license fields of the plugin header, readme.txt,
 * composer.json and package.json.
 *
 * @param {string[]} files The shipped files.
 */
function checkPluginLicense( files ) {
	for ( const file of [
		'LICENSE',
		'THIRD-PARTY-NOTICES.txt',
		'readme.txt',
	] ) {
		if ( ! files.includes( file ) ) {
			errors.push( `${ file } does not ship.` );
		}
	}
	const read = ( file ) => readFileSync( join( ROOT, file ), 'utf8' );
	if ( ! read( 'LICENSE' ).startsWith( 'MIT License\n' ) ) {
		errors.push( 'LICENSE is not the MIT license.' );
	}
	const fields = {
		'quelora-comments.php':
			/^ \* License:\s+MIT\n \* License URI:\s+https:\/\/opensource\.org\/licenses\/MIT\n/m,
		'readme.txt':
			/^License: MIT\nLicense URI: https:\/\/opensource\.org\/licenses\/MIT\n/m,
	};
	for ( const [ file, pattern ] of Object.entries( fields ) ) {
		if ( ! pattern.test( read( file ) ) ) {
			errors.push(
				`${ file }: its License and License URI fields are not MIT and https://opensource.org/licenses/MIT.`
			);
		}
	}
	for ( const file of [ 'composer.json', 'package.json' ] ) {
		if ( JSON.parse( read( file ) ).license !== 'MIT' ) {
			errors.push( `${ file }: its license is not MIT.` );
		}
	}
}

const files = shippedFiles();
checkInventory( files );
checkNotices();
checkHeaders( files );
checkPluginLicense( files );

if ( errors.length ) {
	errors.forEach( ( error ) => console.error( error ) );
	console.error(
		`${ errors.length } licensing problem(s): see docs/licenses.md.`
	);
	process.exit( 1 );
}
console.log(
	`Licensing is consistent: ${ files.length } shipped files, all in docs/licenses.md.`
);
