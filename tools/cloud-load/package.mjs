/**
 * SPDX-License-Identifier: MIT
 *
 * Reads and checks a migration package (specs/migration-format.md, stage 5.6) with Node's own modules: the ZIP's
 * central directory, each entry inflated and checked against its CRC-32, the manifest's format, and each file's
 * SHA-256 and document count against the manifest. Then prepares what a
 * cloud loader receives.
 */
import { createHash } from 'node:crypto';
import { crc32, deflateRawSync, inflateRawSync } from 'node:zlib';

export const FORMAT = 'quelora-migration';
export const SCHEMA_VERSION = 1;

/** The collections whose cloud documents carry the tenant's `cid` (specs/data-model.md §15.1). */
export const TENANT_COLLECTIONS = [ 'posts', 'profiles', 'activities' ];

/** The `config` keys the cloud's Client model accepts (its `allowedConfigKeys`); others are dropped. */
export const ALLOWED_CONFIG_KEYS = [
	'login',
	'moderation',
	'toxicity',
	'translation',
	'geolocation',
	'cors',
	'language',
	'entityConfig',
	'captcha',
	'authWidget',
	'giphy',
];

/** A cloud client id: `QU-XXXXXXXX-XXXXX`. */
export const CID = /^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/;

const EOCD = 0x06054b50;
const CENTRAL = 0x02014b50;
const LOCAL = 0x04034b50;

/** CRC-32, the ZIP's checksum (Node's own, from 20.15). */
export { crc32 };

/**
 * The files of a ZIP (stored or deflated entries, no ZIP64), each checked against its CRC-32.
 *
 * @param {Buffer} zip The archive.
 * @return {Map<string, Buffer>} Name → content.
 */
export function readZip( zip ) {
	let end = -1;
	for (
		let at = zip.length - 22;
		at >= Math.max( 0, zip.length - 65557 );
		at--
	) {
		if ( zip.readUInt32LE( at ) === EOCD ) {
			end = at;
			break;
		}
	}
	if ( end < 0 ) {
		throw new Error( 'Not a ZIP archive: no end of central directory.' );
	}
	const entries = zip.readUInt16LE( end + 10 );
	let at = zip.readUInt32LE( end + 16 );
	const files = new Map();
	for ( let i = 0; i < entries; i++ ) {
		if ( zip.readUInt32LE( at ) !== CENTRAL ) {
			throw new Error( `Bad central directory entry ${ i }.` );
		}
		const method = zip.readUInt16LE( at + 10 );
		const crc = zip.readUInt32LE( at + 16 );
		const compressed = zip.readUInt32LE( at + 20 );
		const size = zip.readUInt32LE( at + 24 );
		const nameLength = zip.readUInt16LE( at + 28 );
		const extraLength = zip.readUInt16LE( at + 30 );
		const commentLength = zip.readUInt16LE( at + 32 );
		const offset = zip.readUInt32LE( at + 42 );
		const name = zip
			.subarray( at + 46, at + 46 + nameLength )
			.toString( 'utf8' );
		at += 46 + nameLength + extraLength + commentLength;

		if ( zip.readUInt32LE( offset ) !== LOCAL ) {
			throw new Error( `Bad local header for ${ name }.` );
		}
		const start =
			offset +
			30 +
			zip.readUInt16LE( offset + 26 ) +
			zip.readUInt16LE( offset + 28 );
		const raw = zip.subarray( start, start + compressed );
		let content;
		if ( method === 0 ) {
			content = Buffer.from( raw );
		} else if ( method === 8 ) {
			content = inflateRawSync( raw );
		} else {
			throw new Error(
				`${ name }: unsupported compression method ${ method }.`
			);
		}
		if ( content.length !== size || crc32( content ) !== crc ) {
			throw new Error(
				`${ name }: corrupt entry (size or CRC-32 mismatch).`
			);
		}
		// A folder's files (`gamification/assets/<file>`) have a path; none may leave the package or be a folder.
		if (
			files.has( name ) ||
			name.includes( '\\' ) ||
			name
				.split( '/' )
				.some(
					( part ) => part === '' || part === '.' || part === '..'
				)
		) {
			throw new Error( `${ name }: unexpected entry name.` );
		}
		files.set( name, content );
	}
	return files;
}

/**
 * Checks a package's files against its manifest.
 *
 * @param {Map<string, Buffer>} files The ZIP's files.
 * @return {{manifest: Object, client: Object, collections: Array<{name: string, lines: string[]}>, folders: Array}}
 *   The checked package: the manifest, client.json, each collection's lines in the manifest's order, and its folders
 *   (checkFolder()), which the loader does not load.
 */
export function checkPackage( files ) {
	const sha256 = ( buffer ) =>
		createHash( 'sha256' ).update( buffer ).digest( 'hex' );
	const manifestFile = files.get( 'manifest.json' );
	if ( ! manifestFile ) {
		throw new Error( 'manifest.json is missing.' );
	}
	const manifest = JSON.parse( manifestFile.toString( 'utf8' ) );
	if (
		manifest.format !== FORMAT ||
		manifest.schema_version !== SCHEMA_VERSION
	) {
		throw new Error(
			`Unsupported package: ${ manifest.format } version ${ manifest.schema_version }.`
		);
	}
	const listed = new Set( [ 'manifest.json' ] );
	const clientEntry = manifest.client || {};
	const clientFile = files.get( clientEntry.file );
	if ( ! clientFile || sha256( clientFile ) !== clientEntry.sha256 ) {
		throw new Error(
			'client.json is missing or its checksum does not match.'
		);
	}
	listed.add( clientEntry.file );
	const collections = [];
	const folders = [];
	for ( const [ name, entry ] of Object.entries(
		manifest.collections || {}
	) ) {
		if ( typeof entry.dir === 'string' ) {
			folders.push( checkFolder( files, name, entry, listed ) );
			continue;
		}
		const content = files.get( entry.file );
		if ( ! content ) {
			throw new Error( `${ name }: ${ entry.file } is missing.` );
		}
		if ( sha256( content ) !== entry.sha256 ) {
			throw new Error( `${ name }: the checksum does not match.` );
		}
		const lines = content
			.toString( 'utf8' )
			.split( '\n' )
			.filter( ( line ) => line !== '' );
		if ( lines.length !== entry.count ) {
			throw new Error(
				`${ name }: ${ lines.length } documents, the manifest says ${ entry.count }.`
			);
		}
		listed.add( entry.file );
		collections.push( { name, lines } );
	}
	for ( const name of files.keys() ) {
		if ( ! listed.has( name ) ) {
			throw new Error( `${ name } is not listed in the manifest.` );
		}
	}
	return {
		manifest,
		client: JSON.parse( clientFile.toString( 'utf8' ) ),
		collections,
		folders,
	};
}

/**
 * Checks a folder of a package (an extension's files, such as gamification's images): its count, and its SHA-256,
 * that of the sorted SHA-256 of its files, each followed by a newline (specs/migration-format.md "Folders").
 *
 * @param {Map<string, Buffer>} files  The ZIP's files.
 * @param {string}              name   The folder's collection name.
 * @param {Object}              entry  Its manifest entry: `dir`, `count`, `sha256`.
 * @param {Set<string>}         listed The entries the manifest lists, completed here.
 * @return {{name: string, dir: string, files: string[]}} The folder and its file names.
 */
function checkFolder( files, name, entry, listed ) {
	const sha256 = ( buffer ) =>
		createHash( 'sha256' ).update( buffer ).digest( 'hex' );
	const names = [];
	const digests = [];
	for ( const [ path, content ] of files ) {
		if ( path.startsWith( entry.dir ) && path.length > entry.dir.length ) {
			names.push( path.slice( entry.dir.length ) );
			digests.push( sha256( content ) );
			listed.add( path );
		}
	}
	if ( names.length !== entry.count ) {
		throw new Error(
			`${ name }: ${ names.length } files, the manifest says ${ entry.count }.`
		);
	}
	digests.sort();
	const digest = sha256(
		digests.map( ( value ) => value + '\n' ).join( '' )
	);
	if ( digest !== entry.sha256 ) {
		throw new Error( `${ name }: the checksum does not match.` );
	}
	return { name, dir: entry.dir, files: names.sort() };
}

/**
 * The Client the loader creates: client.json's fields, with only the `config` keys the cloud accepts.
 *
 * @param {Object} client client.json.
 * @param {string} cid    The tenant's cid.
 * @return {{client: Object, dropped: string[]}} The Client's fields, and the config keys left out.
 */
export function clientFields( client, cid ) {
	if ( ! CID.test( cid ) ) {
		throw new Error(
			`${ cid } is not a cloud client id (QU-XXXXXXXX-XXXXX).`
		);
	}
	const config = {};
	const dropped = [];
	for ( const [ key, value ] of Object.entries( client.config || {} ) ) {
		if ( ALLOWED_CONFIG_KEYS.includes( key ) ) {
			config[ key ] = value;
		} else {
			dropped.push( key );
		}
	}
	return {
		client: {
			cid,
			description: String( client.description || '' ).slice( 0, 50 ),
			siteUrl: client.siteUrl || '',
			config,
			postConfig: client.postConfig || {},
			enterpriseModules: [],
			communityPlugins: [],
		},
		dropped,
	};
}

/**
 * The loader's input, one JSON value per line: a header, then one line per document (canonical Extended JSON text,
 * parsed in the cloud by its own `bson`).
 *
 * @param {Object} header   The loader's instructions.
 * @param {Array}  packaged The checked collections.
 * @return {Iterable<string>} The lines, each ending with a newline.
 */
export function* loaderInput( header, packaged ) {
	yield JSON.stringify( header ) + '\n';
	for ( const { name, lines } of packaged ) {
		for ( const line of lines ) {
			yield JSON.stringify( { c: name, d: line } ) + '\n';
		}
	}
}

/**
 * A random cid for a synthetic test tenant.
 *
 * @param {function(number): number} random Returns a random integer below its argument.
 * @return {string} `QU-XXXXXXXX-XXXXX`.
 */
export function randomCid( random ) {
	const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	const part = ( length ) =>
		Array.from(
			{ length },
			() => alphabet[ random( alphabet.length ) ]
		).join( '' );
	return `QU-${ part( 8 ) }-${ part( 5 ) }`;
}

/**
 * A ZIP of the files (deflated, no ZIP64), the layout readZip() and the plugin's import read.
 *
 * @param {Map<string, Buffer>} files Name → content, in order.
 * @param {Date}                when  The entries' time.
 * @return {Buffer} The archive.
 */
export function writeZip( files, when = new Date() ) {
	// DOS time and date: hours, minutes and seconds / 2 in 5, 6 and 5 bits; years since 1980, month and day in 7,
	// 4 and 5 bits (sums of non-overlapping fields).
	const time =
		when.getUTCHours() * 2048 +
		when.getUTCMinutes() * 32 +
		Math.floor( when.getUTCSeconds() / 2 );
	const date =
		( when.getUTCFullYear() - 1980 ) * 512 +
		( when.getUTCMonth() + 1 ) * 32 +
		when.getUTCDate();
	const locals = [];
	const centrals = [];
	let offset = 0;
	for ( const [ name, content ] of files ) {
		const data = deflateRawSync( content );
		const nameBytes = Buffer.from( name, 'utf8' );
		const crc = crc32( content );
		const local = Buffer.alloc( 30 );
		local.writeUInt32LE( LOCAL, 0 );
		local.writeUInt16LE( 20, 4 );
		local.writeUInt16LE( 0x0800, 6 );
		local.writeUInt16LE( 8, 8 );
		local.writeUInt16LE( time, 10 );
		local.writeUInt16LE( date, 12 );
		local.writeUInt32LE( crc, 14 );
		local.writeUInt32LE( data.length, 18 );
		local.writeUInt32LE( content.length, 22 );
		local.writeUInt16LE( nameBytes.length, 26 );
		const central = Buffer.alloc( 46 );
		central.writeUInt32LE( CENTRAL, 0 );
		central.writeUInt16LE( 20, 4 );
		central.writeUInt16LE( 20, 6 );
		central.writeUInt16LE( 0x0800, 8 );
		central.writeUInt16LE( 8, 10 );
		central.writeUInt16LE( time, 12 );
		central.writeUInt16LE( date, 14 );
		central.writeUInt32LE( crc, 16 );
		central.writeUInt32LE( data.length, 20 );
		central.writeUInt32LE( content.length, 24 );
		central.writeUInt16LE( nameBytes.length, 28 );
		central.writeUInt32LE( offset, 42 );
		locals.push( local, nameBytes, data );
		centrals.push( central, nameBytes );
		offset += local.length + nameBytes.length + data.length;
	}
	const directory = Buffer.concat( centrals );
	const end = Buffer.alloc( 22 );
	end.writeUInt32LE( EOCD, 0 );
	end.writeUInt16LE( files.size, 8 );
	end.writeUInt16LE( files.size, 10 );
	end.writeUInt32LE( directory.length, 12 );
	end.writeUInt32LE( offset, 16 );
	return Buffer.concat( [ ...locals, directory, end ] );
}

/**
 * The files of a package exported from the development cloud (`direction: cloud-to-self-hosted`): one `.jsonl` file
 * per collection, client.json and the manifest (specs/migration-format.md "Manifest").
 *
 * @param {Object}                exported    The exporter's result: cid, siteUrl, excluded, excludedFields, client.
 * @param {Map<string, string[]>} collections Collection → canonical Extended JSON lines, in order.
 * @param {Date}                  createdAt   When the package is made.
 * @return {Map<string, Buffer>} Name → content, the manifest first.
 */
export function cloudPackage( exported, collections, createdAt = new Date() ) {
	const sha256 = ( buffer ) =>
		createHash( 'sha256' ).update( buffer ).digest( 'hex' );
	const files = new Map();
	const entries = {};
	for ( const [ name, lines ] of collections ) {
		const content = Buffer.from(
			lines.length === 0 ? '' : lines.join( '\n' ) + '\n',
			'utf8'
		);
		files.set( `${ name }.jsonl`, content );
		entries[ name ] = {
			file: `${ name }.jsonl`,
			count: lines.length,
			sha256: sha256( content ),
		};
	}
	const client = Buffer.from( JSON.stringify( exported.client ), 'utf8' );
	files.set( 'client.json', client );
	const manifest = {
		format: FORMAT,
		schema_version: SCHEMA_VERSION,
		direction: 'cloud-to-self-hosted',
		generator: { name: 'quelora-dev-cloud-export', version: '1' },
		created_at: createdAt.toISOString(),
		site: { cid: exported.cid, url: exported.siteUrl || '' },
		collections: entries,
		client: { file: 'client.json', sha256: sha256( client ) },
		excluded: {
			...( exported.excluded || {} ),
			fields: exported.excludedFields || [],
		},
		warnings: [
			'Made by the development exporter: provider keys are masked, the site keeps its own.',
		],
	};
	return new Map( [
		[ 'manifest.json', Buffer.from( JSON.stringify( manifest, null, 2 ) ) ],
		...files,
	] );
}
