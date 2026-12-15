/**
 * Settings → E-mail notifications' form rules (admin-app/src/components/Settings/emailRules.js, task 4.12, decision
 * D155): the notification types, the brand color's check and the message of a test e-mail's answer.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	colorError,
	colorValue,
	EMAIL_TYPES,
	pickerValue,
	SMTP_PLUGINS_URL,
	testFailure,
} from '../../../admin-app/src/components/Settings/emailRules.js';

test( 'every type the plugin sends by e-mail has a label', () => {
	assert.deepEqual(
		EMAIL_TYPES.map( ( type ) => type.key ),
		[
			'reply',
			'comment',
			'mention',
			'follower',
			'follow_request',
			'follow_approved',
		]
	);
	for ( const type of EMAIL_TYPES ) {
		assert.equal(
			type.labelKey,
			`admin.settings.email_type_${ type.key }`
		);
	}
} );

test( 'the brand color is empty or a hexadecimal color, as the server checks it', () => {
	for ( const ok of [ '', '  ', '#abc', '#ABC', '#0a7d4f', ' #0A7D4F ' ] ) {
		assert.equal( colorError( ok ), false, ok );
	}
	for ( const bad of [
		'0a7d4f',
		'#0a7d4',
		'#0a7d4f0',
		'#ggg',
		'red',
		'#fff;color:red',
		'rgb(0,0,0)',
		'#ff f',
	] ) {
		assert.equal( colorError( bad ), true, JSON.stringify( bad ) );
	}
	assert.equal( colorValue( '' ), null );
	assert.equal( colorValue( '  ' ), null );
	assert.equal( colorValue( ' #0A7D4F ' ), '#0a7d4f' );
} );

test( 'the color picker takes #rrggbb, else the default', () => {
	assert.equal( pickerValue( '#abc', '#1fa8f5' ), '#aabbcc' );
	assert.equal( pickerValue( '#0A7D4F', '#1fa8f5' ), '#0a7d4f' );
	assert.equal( pickerValue( '', '#1fa8f5' ), '#1fa8f5' );
	assert.equal( pickerValue( 'red', '#1fa8f5' ), '#1fa8f5' );
} );

test( 'a refused test e-mail says why, and points to an SMTP plugin only when wp_mail() failed', () => {
	const failure = ( data ) => ( { response: { data } } );

	assert.deepEqual( testFailure( failure( { code: 'mail_failed' } ) ), {
		key: 'admin.settings.email_test_failed',
		values: {},
		smtp: true,
	} );
	assert.match( SMTP_PLUGINS_URL, /^https:\/\/wordpress\.org\/plugins\// );
	assert.deepEqual(
		testFailure( failure( { code: 'rate_limited', retryAfter: 61 } ) ),
		{
			key: 'admin.settings.email_test_rate_limited',
			values: { minutes: 2 },
			smtp: false,
		}
	);
	assert.equal(
		testFailure( failure( { code: 'rate_limited', retryAfter: 5 } ) ).values
			.minutes,
		1
	);
	assert.equal(
		testFailure( failure( { code: 'no_address' } ) ).key,
		'admin.settings.email_test_no_address'
	);
	assert.deepEqual(
		testFailure( failure( { code: 'cloud_mode', error: 'Cloud.' } ) ),
		{
			key: 'admin.settings.email_error',
			values: { detail: 'Cloud.' },
			smtp: false,
		}
	);
	assert.deepEqual( testFailure( new Error( 'Network Error' ) ).values, {
		detail: 'Network Error',
	} );
} );
