/**
 * Writes THIRD-PARTY-NOTICES.txt: the third-party software a release bundles, with its licenses and their texts.
 *
 * - The admin app and post editor scripts (`build/`): the npm packages webpack put in the output, as the build lists
 *   them (`node_modules/.cache/quelora-comments/bundled-packages.json`, written by admin-app/webpack.config.js), with
 *   the versions and license names of package-lock.json and the license files of the installed packages. A package
 *   that ships no license file takes its text from `tools/third-party/licenses/<name>.txt`.
 *   The webpack runtime that loads the chunks is listed too.
 * - The vendored widget (`widget/`): its emoji picker (with the Preact copy inside it), the Material Icons paths of its
 *   icons, and the Rust crates and toolchain libraries compiled into its WebAssembly modules, from
 *   `tools/third-party/widget.json`. The widget's own code is Quelora's and bundles no npm package (its lockfile holds
 *   only build and release tooling).
 *
 * Usage, after `npm run build`:
 *   node tools/third-party-notices.mjs           writes the file (`npm run notices`)
 *   node tools/third-party-notices.mjs --check   fails when the file is out of date (`npm run notices:check`, part
 *                                                of `npm run verify`)
 *   node tools/third-party-notices.mjs --update-crates <quelora-comments-wasm checkout>
 *       rewrites the crate list of tools/third-party/widget.json from the Cargo.lock files of the WebAssembly modules
 *       (`<checkout>/<module>/Cargo.lock`), downloading each crate from crates.io to read its license (needs `tar`
 *       and network access). Run it when the widget's `.wasm` files change.
 */
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
	existsSync,
	mkdtempSync,
	readdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath( new URL( '../', import.meta.url ) );
const OUTPUT = join( ROOT, 'THIRD-PARTY-NOTICES.txt' );
const BUNDLED = join(
	ROOT,
	'node_modules/.cache/quelora-comments/bundled-packages.json'
);
const WIDGET = join( ROOT, 'tools/third-party/widget.json' );
const LICENSE_OVERRIDES = join( ROOT, 'tools/third-party/licenses' );

const LICENSE_FILE = /^(licen[cs]e|copying|notice)([-.]|$)/i;

/**
 * A license text with line endings, trailing spaces and surrounding blank lines normalized.
 *
 * @param {string} text The text as read.
 * @return {string} The normalized text.
 */
function normalize( text ) {
	return text
		.replace( /\r\n?/g, '\n' )
		.split( '\n' )
		.map( ( line ) => line.trimEnd() )
		.join( '\n' )
		.trim();
}

/**
 * The license texts of an installed npm package: its license and notice files, or its override.
 *
 * @param {string} dir  The package folder.
 * @param {string} name The package name.
 * @return {string[]} The texts.
 */
function packageTexts( dir, name ) {
	const files = readdirSync( dir )
		.filter( ( file ) => LICENSE_FILE.test( file ) )
		.sort();
	if ( files.length ) {
		return files.map( ( file ) =>
			normalize( readFileSync( join( dir, file ), 'utf8' ) )
		);
	}
	const override = join(
		LICENSE_OVERRIDES,
		`${ name.replace( '/', '__' ) }.txt`
	);
	if ( existsSync( override ) ) {
		return [ normalize( readFileSync( override, 'utf8' ) ) ];
	}
	throw new Error(
		`${ name } ships no license file: add its text to tools/third-party/licenses/.`
	);
}

/**
 * The npm packages the last build bundled, with their versions, licenses and license texts.
 *
 * @return {{name: string, version: string, license: string, texts: string[]}[]} The packages, sorted.
 */
function bundledPackages() {
	if ( ! existsSync( BUNDLED ) ) {
		throw new Error(
			`${ BUNDLED } is missing: run \`npm run build\` first.`
		);
	}
	const lock = JSON.parse(
		readFileSync( join( ROOT, 'package-lock.json' ), 'utf8' )
	);
	const keys = JSON.parse( readFileSync( BUNDLED, 'utf8' ) );
	const seen = new Set();
	const packages = [];
	for ( const key of keys ) {
		const entry = lock.packages[ key ];
		if ( ! entry ) {
			throw new Error( `${ key } is not in package-lock.json.` );
		}
		const name = key.replace( /^.*node_modules\//, '' );
		if ( ! entry.license ) {
			throw new Error( `${ name } has no license in package-lock.json.` );
		}
		const id = `${ name }@${ entry.version }`;
		if ( seen.has( id ) ) {
			continue;
		}
		seen.add( id );
		packages.push( {
			name,
			version: entry.version,
			license: entry.license,
			texts: packageTexts( join( ROOT, key ), name ),
		} );
	}
	return packages.sort(
		( a, b ) =>
			a.name.localeCompare( b.name, 'en' ) ||
			a.version.localeCompare( b.version, 'en', { numeric: true } )
	);
}

/**
 * A list line of a component.
 *
 * @param {{name: string, version: string, license: string}} item The component.
 * @param {string}                                           note An optional note.
 * @return {string} The line.
 */
function listLine( item, note = '' ) {
	return `- ${ item.name } ${ item.version } (${ item.license })${
		note ? ` ${ note }` : ''
	}`;
}

/**
 * A license text read from a file of the repository.
 *
 * @param {string} file The file, relative to the repository's root.
 * @return {string} The normalized text.
 */
function fileText( file ) {
	return normalize( readFileSync( join( ROOT, file ), 'utf8' ) );
}

/**
 * The installed version, license and license texts of an npm package that is not a module of the build but whose
 * code is in it (the webpack runtime).
 *
 * @param {string} name The package name.
 * @return {{name: string, version: string, license: string, texts: string[]}} The package.
 */
function runtimePackage( name ) {
	const lock = JSON.parse(
		readFileSync( join( ROOT, 'package-lock.json' ), 'utf8' )
	);
	const entry = lock.packages[ `node_modules/${ name }` ];
	return {
		name,
		version: entry.version,
		license: entry.license,
		texts: packageTexts( join( ROOT, 'node_modules', name ), name ),
	};
}

/**
 * A line wrapped at word boundaries to 80 columns.
 *
 * @param {string} text The line.
 * @return {string[]} The wrapped lines.
 */
function wrap( text ) {
	const lines = [ '' ];
	for ( const word of text.split( ' ' ) ) {
		const last = lines.length - 1;
		if ( lines[ last ] && lines[ last ].length + word.length >= 80 ) {
			lines.push( word );
		} else {
			lines[ last ] += lines[ last ] ? ` ${ word }` : word;
		}
	}
	return lines;
}

/**
 * The text of THIRD-PARTY-NOTICES.txt.
 *
 * @return {string} The file's content.
 */
function render() {
	const packages = bundledPackages();
	const widget = JSON.parse( readFileSync( WIDGET, 'utf8' ) );
	const webpack = runtimePackage( 'webpack' );
	const emoji = widget.emojiMart.packages.map( ( item ) => ( {
		...item,
		texts: [ fileText( item.licenseFile ?? widget.emojiMart.licenseFile ) ],
	} ) );
	const icons = {
		...widget.icons,
		texts: [ fileText( widget.icons.licenseFile ) ],
	};
	const crates = widget.crates;
	const toolchain = widget.toolchain.map( ( item ) => {
		const source = crates.find( ( crate ) => crate.name === item.textOf );
		if ( ! source ) {
			throw new Error( `${ item.name }: no crate ${ item.textOf }.` );
		}
		return { ...item, texts: source.texts };
	} );

	// One section per distinct text, naming everything it applies to.
	const groups = new Map();
	for ( const item of [
		...packages,
		webpack,
		...emoji,
		icons,
		...crates,
		...toolchain,
	] ) {
		for ( const text of item.texts ) {
			if ( ! groups.has( text ) ) {
				groups.set( text, [] );
			}
			groups.get( text ).push( `${ item.name } ${ item.version }` );
		}
	}

	const out = [
		'THIRD-PARTY NOTICES',
		'',
		'Quelora Comments is distributed under the MIT license (LICENSE). It bundles the third-party software listed',
		'below, each under its own license; the license texts follow the lists. Generated by',
		'tools/third-party-notices.mjs (`npm run notices`): do not edit by hand.',
		'',
		'',
		`1. Admin screens and post editor scripts (build/): ${ packages.length } npm packages`,
		'',
		'Bundled by webpack from admin-app/. React, ReactDOM and the @wordpress packages are provided by WordPress and',
		'are not bundled.',
		'',
		...packages.map( ( item ) => listLine( item ) ),
		'',
		'The webpack runtime that loads the chunks:',
		'',
		listLine( webpack ),
		'',
		"The icons of @mui/icons-material are Google's Material Icons (Apache-2.0); see the Material Icons license text.",
		'',
		'',
		'2. Comment widget (widget/)',
		'',
		'The widget is part of Quelora Comments and includes no npm package. It bundles:',
		'',
		`Emoji picker (${ widget.emojiMart.path }):`,
		'',
		...emoji.map( ( item ) => listLine( item, item.note ) ),
		'',
		'Icons:',
		'',
		listLine( icons, icons.note ),
		'',
		`Rust crates compiled into the WebAssembly modules (${ widget.wasmPath }): ${ crates.length } crates.`,
		'Crates offered under a choice of licenses are used under the MIT license. Crates marked "compile time" run',
		'only while the modules are built (procedural macros and build scripts) and leave no code in them.',
		'',
		...crates.map( ( item ) =>
			listLine(
				item,
				`[${ item.modules.join( ', ' ) }]${
					item.compileTime ? ' compile time' : ''
				}`
			)
		),
		'',
		'Compiled in from the Rust toolchain (the standard library and its allocator), used under the MIT license:',
		'',
		...toolchain.map( ( item ) =>
			listLine( item, `[${ item.modules.join( ', ' ) }]` )
		),
		'',
		'',
		'3. Composer autoloader (vendor/composer/)',
		'',
		'Generated by Composer (MIT); its license file, vendor/composer/LICENSE, ships with it.',
		'',
		'',
		'LICENSE TEXTS',
	];
	for ( const [ text, users ] of groups ) {
		out.push(
			'',
			'='.repeat( 80 ),
			...wrap( `Applies to: ${ users.join( ', ' ) }` ),
			'-'.repeat( 80 ),
			'',
			text
		);
	}
	return out.join( '\n' ) + '\n';
}

/**
 * The value of a top-level key of a Cargo.toml.
 *
 * @param {string} toml The manifest.
 * @param {string} key  The key.
 * @return {string|undefined} The value.
 */
function tomlValue( toml, key ) {
	return toml.match( new RegExp( `^${ key } = "(.*)"$`, 'm' ) )?.[ 1 ];
}

/**
 * The packages of a Cargo.lock.
 *
 * @param {string} lock The lockfile.
 * @return {{name: string, version: string, checksum?: string, dependencies: string[]}[]} The packages.
 */
function cargoPackages( lock ) {
	return lock
		.split( '[[package]]' )
		.slice( 1 )
		.map( ( block ) => ( {
			name: tomlValue( block, 'name' ),
			version: tomlValue( block, 'version' ),
			checksum: tomlValue( block, 'checksum' ),
			dependencies: [
				...(
					block.match( /^dependencies = \[([^\]]*)\]/m )?.[ 1 ] ?? ''
				).matchAll( /"([^" ]+)[^"]*"/g ),
			].map( ( match ) => match[ 1 ] ),
		} ) );
}

/**
 * The license files of a crate to reproduce: the MIT one when the crate offers MIT, plus those of licenses it adds
 * with AND.
 *
 * @param {string}   license Its license expression.
 * @param {string[]} files   Its top-level file names.
 * @return {string[]} The files to reproduce.
 */
function crateLicenseFiles( license, files ) {
	const licenseFiles = files.filter( ( file ) =>
		/^(licen[cs]e|copying|unlicense)/i.test( file )
	);
	const pick = [];
	const mit =
		licenseFiles.find( ( file ) => /^license-mit/i.test( file ) ) ??
		( /^MIT$/.test( license )
			? licenseFiles.find( ( file ) => /^licen[cs]e(\.|$)/i.test( file ) )
			: undefined );
	if ( ! mit ) {
		throw new Error(
			`No MIT license file among ${ files.join( ', ' ) } (${ license }).`
		);
	}
	pick.push( mit );
	for ( const [ , extra ] of license.matchAll( /AND ([\w.-]+)/g ) ) {
		const tag = extra.split( '-' )[ 0 ].toUpperCase();
		const file = licenseFiles.find( ( name ) =>
			name.toUpperCase().startsWith( `LICENSE-${ tag }` )
		);
		if ( ! file ) {
			throw new Error( `No license file for ${ extra }.` );
		}
		pick.push( file );
	}
	return pick;
}

/**
 * The dependencies a crate's manifest declares in a section kind (`dependencies`, `build-dependencies`), as package
 * names.
 *
 * @param {string} toml The manifest.
 * @param {string} kind The section kind.
 * @return {Set<string>} The names.
 */
function manifestDependencies( toml, kind ) {
	const names = new Set();
	const header = new RegExp(
		`^\\[(?:target\\..+\\.)?${ kind }\\.([\\w-]+)\\]$([^\\[]*)`,
		'gm'
	);
	for ( const [ , name, body ] of toml.matchAll( header ) ) {
		names.add( body.match( /^package = "(.*)"$/m )?.[ 1 ] ?? name );
	}
	const table = toml.match(
		new RegExp( `^\\[${ kind }\\]$([^\\[]*)`, 'm' )
	)?.[ 1 ];
	for ( const [ , name ] of ( table ?? '' ).matchAll( /^([\w-]+)\s*=/gm ) ) {
		names.add( name );
	}
	return names;
}

/**
 * Rewrites the crate list of tools/third-party/widget.json from a quelora-comments-wasm checkout.
 *
 * @param {string} checkout The checkout's folder.
 */
async function updateCrates( checkout ) {
	const widget = JSON.parse( readFileSync( WIDGET, 'utf8' ) );
	const work = mkdtempSync( join( tmpdir(), 'quelora-crates-' ) );
	const crates = new Map();
	try {
		for ( const module of readdirSync( checkout ).sort() ) {
			const lockFile = join( checkout, module, 'Cargo.lock' );
			if ( ! existsSync( lockFile ) ) {
				continue;
			}
			const lock = cargoPackages( readFileSync( lockFile, 'utf8' ) );
			const manifests = new Map();
			for ( const pkg of lock ) {
				const id = `${ pkg.name }@${ pkg.version }`;
				if ( ! pkg.checksum ) {
					manifests.set(
						pkg.name,
						readFileSync(
							join( checkout, module, 'Cargo.toml' ),
							'utf8'
						)
					);
					continue;
				}
				const dir = join( work, `${ pkg.name }-${ pkg.version }` );
				if ( ! existsSync( dir ) ) {
					const response = await fetch(
						`https://static.crates.io/crates/${ pkg.name }/${ pkg.name }-${ pkg.version }.crate`,
						{ headers: { 'User-Agent': 'third-party-notices' } }
					);
					if ( ! response.ok ) {
						throw new Error( `${ id }: HTTP ${ response.status }` );
					}
					const archive = Buffer.from( await response.arrayBuffer() );
					const sum = createHash( 'sha256' )
						.update( archive )
						.digest( 'hex' );
					if ( sum !== pkg.checksum ) {
						throw new Error(
							`${ id }: checksum ${ sum } is not the lockfile's.`
						);
					}
					const file = `${ dir }.crate`;
					writeFileSync( file, archive );
					execFileSync( 'tar', [ '-xzf', file, '-C', work ] );
				}
				const toml = readFileSync( join( dir, 'Cargo.toml' ), 'utf8' );
				manifests.set( pkg.name, toml );
				if ( ! crates.has( id ) ) {
					const license = tomlValue( toml, 'license' );
					crates.set( id, {
						name: pkg.name,
						version: pkg.version,
						license,
						modules: [],
						runtime: false,
						texts: crateLicenseFiles(
							license,
							readdirSync( dir )
						).map( ( name ) =>
							normalize(
								readFileSync( join( dir, name ), 'utf8' )
							)
						),
					} );
				}
				crates.get( id ).modules.push( module );
			}

			// What ends up in the module: the root crate's dependencies, not through procedural macros or build
			// dependencies.
			const byName = new Map( lock.map( ( pkg ) => [ pkg.name, pkg ] ) );
			const root = lock.find( ( pkg ) => ! pkg.checksum );
			const queue = [ root ];
			const reached = new Set();
			while ( queue.length ) {
				const pkg = queue.shift();
				const toml = manifests.get( pkg.name );
				const build = manifestDependencies(
					toml,
					'build-dependencies'
				);
				for ( const name of pkg.dependencies ) {
					const dep = byName.get( name );
					const depToml = manifests.get( name );
					if (
						reached.has( name ) ||
						build.has( name ) ||
						/^\[lib\][^[]*^proc-macro = true$/m.test( depToml )
					) {
						continue;
					}
					reached.add( name );
					crates.get( `${ dep.name }@${ dep.version }` ).runtime =
						true;
					queue.push( dep );
				}
			}
		}
	} finally {
		rmSync( work, { recursive: true, force: true } );
	}
	widget.crates = [ ...crates.values() ]
		.sort( ( a, b ) => a.name.localeCompare( b.name, 'en' ) )
		.map( ( { runtime, texts, ...crate } ) => ( {
			...crate,
			compileTime: ! runtime,
			texts,
		} ) );
	writeFileSync( WIDGET, JSON.stringify( widget, null, '\t' ) + '\n' );
	console.log(
		`tools/third-party/widget.json: ${ widget.crates.length } crates.`
	);
}

const args = process.argv.slice( 2 );
if ( args[ 0 ] === '--update-crates' ) {
	await updateCrates( args[ 1 ] );
} else {
	const text = render();
	if ( args[ 0 ] === '--check' ) {
		const current = existsSync( OUTPUT )
			? readFileSync( OUTPUT, 'utf8' )
			: '';
		if ( current !== text ) {
			console.error(
				'THIRD-PARTY-NOTICES.txt is out of date: run `npm run notices` and commit it.'
			);
			process.exit( 1 );
		}
		console.log( 'THIRD-PARTY-NOTICES.txt is up to date.' );
	} else {
		writeFileSync( OUTPUT, text );
		console.log( 'THIRD-PARTY-NOTICES.txt written.' );
	}
}
