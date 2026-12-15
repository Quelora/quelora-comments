/**
 * Tests of the migration package checks (tools/cloud-load/package.mjs, stage 5.6), run with
 * `node --test`: the ZIP reader, the manifest and checksum checks, and the Client it prepares for a cloud loader.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { deflateRawSync } from 'node:zlib';
import {
	checkPackage,
	clientFields,
	cloudPackage,
	crc32,
	loaderInput,
	randomCid,
	readZip,
	writeZip,
} from '../../tools/cloud-load/package.mjs';

const sha256 = ( text ) =>
	createHash( 'sha256' ).update( text ).digest( 'hex' );

/**
 * A ZIP of the given files (deflated, or stored when `stored`), as the plugin's ZipWriter lays it out.
 *
 * @param {Object<string, string>} files   Name → content.
 * @param {Object}                 corrupt Names whose CRC-32 is wrong.
 * @param {boolean}                stored  Store instead of deflate.
 * @return {Buffer} The archive.
 */
function zip( files, corrupt = {}, stored = false ) {
	const locals = [];
	const centrals = [];
	let offset = 0;
	for ( const [ name, text ] of Object.entries( files ) ) {
		const content = Buffer.from( text, 'utf8' );
		const data = stored ? content : deflateRawSync( content );
		const nameBytes = Buffer.from( name, 'utf8' );
		const crc = corrupt[ name ] ? 0 : crc32( content );
		const local = Buffer.alloc( 30 );
		local.writeUInt32LE( 0x04034b50, 0 );
		local.writeUInt16LE( 20, 4 );
		local.writeUInt16LE( 0x0800, 6 );
		local.writeUInt16LE( stored ? 0 : 8, 8 );
		local.writeUInt32LE( crc, 14 );
		local.writeUInt32LE( data.length, 18 );
		local.writeUInt32LE( content.length, 22 );
		local.writeUInt16LE( nameBytes.length, 26 );
		const central = Buffer.alloc( 46 );
		central.writeUInt32LE( 0x02014b50, 0 );
		central.writeUInt16LE( 20, 4 );
		central.writeUInt16LE( 20, 6 );
		central.writeUInt16LE( 0x0800, 8 );
		central.writeUInt16LE( stored ? 0 : 8, 10 );
		central.writeUInt32LE( crc, 16 );
		central.writeUInt32LE( data.length, 20 );
		central.writeUInt32LE( content.length, 24 );
		central.writeUInt16LE( nameBytes.length, 28 );
		central.writeUInt32LE( offset, 42 );
		locals.push( local, nameBytes, data );
		centrals.push( central, nameBytes );
		offset += 30 + nameBytes.length + data.length;
	}
	const directory = Buffer.concat( centrals );
	const end = Buffer.alloc( 22 );
	end.writeUInt32LE( 0x06054b50, 0 );
	end.writeUInt16LE( Object.keys( files ).length, 8 );
	end.writeUInt16LE( Object.keys( files ).length, 10 );
	end.writeUInt32LE( directory.length, 12 );
	end.writeUInt32LE( offset, 16 );
	return Buffer.concat( [ ...locals, directory, end ] );
}

const POSTS =
	'{"_id":{"$oid":"6a0000000000000000000a01"},"viewsCount":{"$numberInt":"7"}}\n' +
	'{"_id":{"$oid":"6a0000000000000000000a02"},"viewsCount":{"$numberInt":"0"}}\n';
const CLIENT = JSON.stringify( {
	description:
		'A synthetic site whose description is longer than fifty characters',
	siteUrl: 'https://example.test',
	config: {
		translation: { apiKey: 'synthetic-key' },
		followers: { enabled: true },
		richContent: { embeds: { youtube: true }, codeHighlighting: true },
	},
	postConfig: { comments: { enabled: true } },
	enterpriseModules: [],
	communityPlugins: [],
} );

function packageFiles( overrides = {} ) {
	const manifest = {
		format: 'quelora-migration',
		schema_version: 1,
		direction: 'self-hosted-to-cloud',
		site: { url: 'https://example.test', cid: 'QU-ABCDEFGH-12345' },
		collections: {
			posts: { file: 'posts.jsonl', count: 2, sha256: sha256( POSTS ) },
		},
		client: { file: 'client.json', sha256: sha256( CLIENT ) },
		warnings: [],
		...overrides,
	};
	return {
		'posts.jsonl': POSTS,
		'client.json': CLIENT,
		'manifest.json': JSON.stringify( manifest ),
	};
}

test( 'reads deflated and stored entries', () => {
	for ( const stored of [ false, true ] ) {
		const read = readZip( zip( packageFiles(), {}, stored ) );
		assert.deepEqual(
			[ ...read.keys() ],
			[ 'posts.jsonl', 'client.json', 'manifest.json' ]
		);
		assert.equal( read.get( 'posts.jsonl' ).toString( 'utf8' ), POSTS );
	}
} );

test( 'refuses a corrupt entry and what is not a ZIP', () => {
	assert.throws(
		() => readZip( zip( packageFiles(), { 'posts.jsonl': true } ) ),
		/corrupt entry/
	);
	assert.throws(
		() =>
			readZip(
				Buffer.from( 'not a zip at all, not even close to one.' )
			),
		/Not a ZIP/
	);
} );

test( 'checks the manifest, the checksums and the counts', () => {
	const checked = checkPackage( readZip( zip( packageFiles() ) ) );
	assert.equal( checked.manifest.site.cid, 'QU-ABCDEFGH-12345' );
	assert.deepEqual( checked.collections, [
		{ name: 'posts', lines: POSTS.trim().split( '\n' ) },
	] );

	const wrongSum = packageFiles( {
		collections: {
			posts: { file: 'posts.jsonl', count: 2, sha256: sha256( 'x' ) },
		},
	} );
	assert.throws(
		() => checkPackage( readZip( zip( wrongSum ) ) ),
		/checksum does not match/
	);
	const wrongCount = packageFiles( {
		collections: {
			posts: { file: 'posts.jsonl', count: 3, sha256: sha256( POSTS ) },
		},
	} );
	assert.throws(
		() => checkPackage( readZip( zip( wrongCount ) ) ),
		/2 documents, the manifest says 3/
	);
	const wrongClient = packageFiles( {
		client: { file: 'client.json', sha256: sha256( '{}' ) },
	} );
	assert.throws(
		() => checkPackage( readZip( zip( wrongClient ) ) ),
		/client.json/
	);
	const unknownFormat = packageFiles( { format: 'something-else' } );
	assert.throws(
		() => checkPackage( readZip( zip( unknownFormat ) ) ),
		/Unsupported package/
	);
	const extra = { ...packageFiles(), 'notes.txt': 'x' };
	assert.throws(
		() => checkPackage( readZip( zip( extra ) ) ),
		/not listed/
	);
} );

test( 'checks a folder of files: its count and its digest', () => {
	const images = {
		'gamification/assets/b.png': 'bb',
		'gamification/assets/a.png': 'a',
	};
	const digest = sha256(
		[ sha256( 'a' ), sha256( 'bb' ) ]
			.sort()
			.map( ( value ) => value + '\n' )
			.join( '' )
	);
	const withFolder = ( entry ) => {
		const files = packageFiles( {
			collections: {
				posts: {
					file: 'posts.jsonl',
					count: 2,
					sha256: sha256( POSTS ),
				},
				gamificationassets: {
					dir: 'gamification/assets/',
					count: 2,
					sha256: digest,
					...entry,
				},
			},
		} );
		return readZip( zip( { ...images, ...files } ) );
	};

	const checked = checkPackage( withFolder( {} ) );
	assert.deepEqual( checked.folders, [
		{
			name: 'gamificationassets',
			dir: 'gamification/assets/',
			files: [ 'a.png', 'b.png' ],
		},
	] );
	assert.deepEqual(
		checked.collections.map( ( { name } ) => name ),
		[ 'posts' ]
	);
	assert.throws(
		() => checkPackage( withFolder( { count: 3 } ) ),
		/2 files, the manifest says 3/
	);
	assert.throws(
		() => checkPackage( withFolder( { sha256: sha256( 'x' ) } ) ),
		/gamificationassets: the checksum does not match/
	);
	for ( const name of [ '../x.png', 'a//b.png', '/x.png', 'a/' ] ) {
		assert.throws(
			() => readZip( zip( { [ name ]: 'x' } ) ),
			/unexpected entry name/
		);
	}
} );

test( 'prepares a Client with only the config keys the cloud accepts', () => {
	const { client, dropped } = clientFields(
		JSON.parse( CLIENT ),
		'QU-ABCDEFGH-12345'
	);
	assert.deepEqual( dropped, [ 'followers', 'richContent' ] );
	assert.deepEqual( Object.keys( client.config ), [ 'translation' ] );
	assert.equal( client.description.length, 50 );
	assert.equal( client.cid, 'QU-ABCDEFGH-12345' );
	assert.throws(
		() => clientFields( JSON.parse( CLIENT ), 'local' ),
		/not a cloud client id/
	);
} );

test( 'writes the loader input as a header and one line per document', () => {
	const lines = [
		...loaderInput( { client: { cid: 'QU-ABCDEFGH-12345' } }, [
			{ name: 'posts', lines: [ 'a', 'b' ] },
		] ),
	];
	assert.equal( lines.length, 3 );
	assert.deepEqual( JSON.parse( lines[ 1 ] ), { c: 'posts', d: 'a' } );
	assert.ok( lines.every( ( line ) => line.endsWith( '\n' ) ) );
} );

test( 'makes a random cid in the cloud format', () => {
	assert.match(
		randomCid( ( n ) => Math.floor( Math.random() * n ) ),
		/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/
	);
	assert.equal(
		randomCid( () => 0 ),
		'QU-AAAAAAAA-AAAAA'
	);
} );

test( 'writes a package of the cloud that the checks read back', () => {
	const lines = [
		'{"_id":{"$oid":"6a0000000000000000000a01"},"text":"Ñandú"}',
		'{"_id":{"$oid":"6a0000000000000000000a02"}}',
	];
	const files = cloudPackage(
		{
			cid: 'QU-SYNTHETI-CSITE',
			siteUrl: 'https://example.test',
			excluded: { enterpriseprofiles: 2 },
			excludedFields: [ 'profiles.password' ],
			client: { config: { translation: { apiKey: '********' } } },
		},
		new Map( [
			[ 'comments', lines ],
			[ 'profilelikes', [] ],
		] ),
		new Date( '2026-01-02T03:04:05.678Z' )
	);

	const checked = checkPackage( readZip( writeZip( files ) ) );

	assert.equal( checked.manifest.direction, 'cloud-to-self-hosted' );
	assert.equal( checked.manifest.created_at, '2026-01-02T03:04:05.678Z' );
	assert.equal( checked.manifest.site.cid, 'QU-SYNTHETI-CSITE' );
	assert.deepEqual( checked.manifest.excluded, {
		enterpriseprofiles: 2,
		fields: [ 'profiles.password' ],
	} );
	assert.deepEqual(
		checked.collections.map( ( { name, lines: read } ) => [ name, read ] ),
		[
			[ 'comments', lines ],
			[ 'profilelikes', [] ],
		]
	);
	assert.equal( checked.client.config.translation.apiKey, '********' );
} );
