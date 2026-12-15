/**
 * The push key file of Settings → Push notifications (admin-app/src/components/Settings/pushKeyFile.js, decision D153):
 * the download's name and text, a chosen file read before it is sent, and the messages of the import's answers.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync } from 'node:crypto';
import {
	KEY_FILE_MAX_BYTES,
	importErrorKey,
	importOutcome,
	keyFileName,
	keyFileText,
	readKeyFile,
} from '../../../admin-app/src/components/Settings/pushKeyFile.js';

/**
 * An export's answer for a pair made now (no key is a fixture).
 *
 * @return {Object} The answer.
 */
function exported() {
	const { privateKey } = generateKeyPairSync( 'ec', {
		namedCurve: 'prime256v1',
	} );
	const jwk = privateKey.export( { format: 'jwk' } );
	const point = Buffer.concat( [
		Buffer.from( [ 4 ] ),
		Buffer.from( jwk.x, 'base64url' ),
		Buffer.from( jwk.y, 'base64url' ),
	] );
	return {
		format: 'quelora-push-keys',
		version: 1,
		publicKey: point.toString( 'base64url' ),
		privateKey: jwk.d,
		createdAt: 1800000000,
	};
}

test( 'the download is named after the site and the day the keys were made', () => {
	assert.equal(
		keyFileName( 'News.Example.test', 1800000000 ),
		'quelora-push-keys-news.example.test-2027-01-15.json'
	);
	assert.equal(
		keyFileName( 'xn--bcher-kva.example', 0 ),
		'quelora-push-keys-xn--bcher-kva.example.json'
	);
	assert.equal( keyFileName( '', null ), 'quelora-push-keys.json' );
	assert.equal(
		keyFileName( '../a b/', 1800000000 ),
		'quelora-push-keys-a-b-2027-01-15.json'
	);
} );

test( "the file holds the export's five fields in order, and reads back as them", () => {
	const answer = exported();
	const text = keyFileText( { ...answer, success: true, extra: 'x' } );

	assert.ok( text.endsWith( '}\n' ) );
	assert.deepEqual( Object.keys( JSON.parse( text ) ), [
		'format',
		'version',
		'publicKey',
		'privateKey',
		'createdAt',
	] );
	assert.deepEqual( readKeyFile( text ), { file: answer } );
	assert.deepEqual( readKeyFile( '\uFEFF' + text ), { file: answer } );
} );

test( 'a file that is not JSON, not an object or far too large is refused before it is sent', () => {
	assert.deepEqual( readKeyFile( 'not json' ), { error: 'invalid_json' } );
	assert.deepEqual( readKeyFile( '' ), { error: 'invalid_json' } );
	assert.deepEqual( readKeyFile( undefined ), { error: 'invalid_json' } );
	assert.deepEqual( readKeyFile( '[1]' ), { error: 'invalid_format' } );
	assert.deepEqual( readKeyFile( 'null' ), { error: 'invalid_format' } );
	assert.deepEqual( readKeyFile( '"quelora-push-keys"' ), {
		error: 'invalid_format',
	} );
	assert.deepEqual(
		readKeyFile(
			JSON.stringify( { pad: 'x'.repeat( KEY_FILE_MAX_BYTES ) } )
		),
		{ error: 'invalid_format' }
	);
} );

test( "every refusal of the site has its own message, other failures the server's text", () => {
	const codes = [
		'invalid_json',
		'invalid_format',
		'unsupported_version',
		'invalid_encoding',
		'invalid_private_key',
		'invalid_public_key',
		'key_mismatch',
	];
	const keys = codes.map( importErrorKey );

	assert.ok(
		keys.every( ( key ) => /^admin\.settings\.push_import_/.test( key ) )
	);
	assert.equal( new Set( keys ).size, codes.length );
	assert.equal( importErrorKey( 'cloud_mode' ), null );
	assert.equal( importErrorKey( 'toString' ), null );
	assert.equal( importErrorKey( undefined ), null );
} );

test( 'an accepted import says whether anything changed and how many subscriptions went', () => {
	assert.deepEqual( importOutcome( { imported: 'unchanged', removed: 0 } ), {
		key: 'admin.settings.push_import_unchanged',
		values: {},
		severity: 'info',
	} );
	assert.equal(
		importOutcome( { imported: 'restored', removed: 0 } ).key,
		'admin.settings.push_import_restored'
	);
	assert.equal(
		importOutcome( { imported: 'replaced', removed: 0 } ).key,
		'admin.settings.push_import_replaced'
	);
	assert.deepEqual( importOutcome( { imported: 'replaced', removed: 3 } ), {
		key: 'admin.settings.push_import_replaced_removed',
		values: { number: 3 },
		severity: 'success',
	} );
} );
