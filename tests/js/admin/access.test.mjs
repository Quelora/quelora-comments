/**
 * Settings → Access protection's form rules (admin-app/src/components/Settings/accessRules.js, task 6.9, decision
 * D140): which read limits the form accepts, and whether a block list value covers the administrator's address.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	blockCovers,
	limitError,
	parseAddress,
} from '../../../admin-app/src/components/Settings/accessRules.js';

test( 'read limits: 0 or 10 to 1,000,000', () => {
	for ( const ok of [ '0', '10', '300', '6000', '1000000' ] ) {
		assert.equal( limitError( ok ), false, ok );
	}
	for ( const bad of [
		'',
		'9',
		'1',
		'-5',
		'1000001',
		'12.5',
		'abc',
		'1e3',
	] ) {
		assert.equal( limitError( bad ), true, bad );
	}
} );

test( 'addresses parse as IPv4 or IPv6, IPv4-mapped as IPv4', () => {
	assert.deepEqual( parseAddress( '203.0.113.7' ), {
		value: 0xcb007107n,
		bits: 32,
	} );
	assert.deepEqual( parseAddress( '::ffff:203.0.113.7' ), {
		value: 0xcb007107n,
		bits: 32,
	} );
	assert.equal( parseAddress( '2001:db8::1' ).bits, 128 );
	assert.equal(
		parseAddress( '2001:db8::1' ).value,
		parseAddress( '2001:0db8:0:0:0:0:0:1' ).value
	);
	assert.equal( parseAddress( '::' ).value, 0n );
	for ( const bad of [
		'203.0.113.256',
		'203.0.113',
		'2001:db8::1::2',
		'2001:db8:1:2:3:4:5:6:7',
		'example.com',
		'',
	] ) {
		assert.equal( parseAddress( bad ), null, bad );
	}
} );

test( 'a value that covers the administrator is noticed', () => {
	assert.equal( blockCovers( '203.0.113.7', '203.0.113.7' ), true );
	assert.equal( blockCovers( '203.0.113.0/24', '203.0.113.7' ), true );
	assert.equal(
		blockCovers( '::ffff:203.0.113.0/120', '203.0.113.7' ),
		true
	);
	assert.equal( blockCovers( '2001:db8::/32', '2001:db8:1::5' ), true );
	assert.equal( blockCovers( '203.0.113.8', '203.0.113.7' ), false );
	assert.equal( blockCovers( '198.51.100.0/24', '203.0.113.7' ), false );
	assert.equal( blockCovers( '2001:db8::/32', '203.0.113.7' ), false );
	assert.equal( blockCovers( '203.0.113.0/24', '' ), false );
	assert.equal( blockCovers( 'nonsense', '203.0.113.7' ), false );
	assert.equal( blockCovers( '203.0.113.0/x', '203.0.113.7' ), false );
} );
