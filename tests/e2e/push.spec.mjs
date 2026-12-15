/**
 * Web Push (decision D141) in Chromium: with push on for the site, a member turns on "Push notifications" in the
 * widget's settings, with the notification permission granted. The browser's push service is stubbed in the page
 * (`PushManager.subscribe` answers a subscription to `push.example.test` with keys the test holds), and the site's
 * push requests are answered by the end-to-end site (tests/e2e/site/mu-plugin.php), which keeps them. The test checks
 * that the site stored the subscription, that a reply to the member's comment is sent as an aes128gcm request the
 * test decrypts with the browser's keys (RFC 8291) and signed with the site's VAPID key (RFC 8292), that a
 * subscription the service reports gone is removed, and that turning the switch off unsubscribes.
 *
 * Push is a site setting, so the test is `@global-state`; it puts push back off.
 */
import {
	createDecipheriv,
	createECDH,
	createPublicKey,
	hkdfSync,
	randomBytes,
	verify,
} from 'node:crypto';
import { test, expect } from '@playwright/test';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import {
	pushSwitch,
	storedEndpoints,
	stubPushService,
	turn,
} from './lib/push.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

/** The browser's push subscription: its keys, which only the test (the "browser") holds. */
const browserKeys = createECDH( 'prime256v1' );
browserKeys.generateKeys();
const P256DH = browserKeys.getPublicKey();
const AUTH = randomBytes( 16 );
const ENDPOINT = `https://push.example.test/send/${ randomBytes( 8 ).toString(
	'hex'
) }`;

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} The member who turns push on. */
let member;
/** @type {import('./lib/browser.mjs').Visitor} The member who replies. */
let replier;
/** @type {Object} The member's comment. */
let memberComment;

/**
 * Base64url without padding.
 *
 * @param {Buffer} bytes The bytes.
 * @return {string} The text.
 */
const base64url = ( bytes ) => Buffer.from( bytes ).toString( 'base64url' );

/**
 * The push requests the site sent, oldest first: `{ url, headers, body }` with the body as bytes.
 *
 * @return {Object[]} The requests.
 */
function pushes() {
	let entries = [];
	try {
		entries = JSON.parse(
			wp( [ 'option', 'get', 'quelora_e2e_push', '--format=json' ] )
		);
	} catch {
		entries = [];
	}
	return entries.map( ( entry ) => ( {
		...entry,
		body: Buffer.from( entry.body, 'base64' ),
	} ) );
}

/**
 * Opens an aes128gcm message (RFC 8188, one record) as the browser does (RFC 8291).
 *
 * @param {Buffer} body The request body.
 * @return {string} The plaintext.
 */
function decrypt( body ) {
	const salt = body.subarray( 0, 16 );
	const recordSize = body.readUInt32BE( 16 );
	const idLength = body[ 20 ];
	const serverKey = body.subarray( 21, 21 + idLength );
	const record = body.subarray( 21 + idLength );
	expect( recordSize ).toBe( 4096 );
	expect( idLength ).toBe( 65 );
	const secret = browserKeys.computeSecret( serverKey );
	const info = Buffer.concat( [
		Buffer.from( 'WebPush: info\0' ),
		P256DH,
		serverKey,
	] );
	const ikm = Buffer.from( hkdfSync( 'sha256', secret, AUTH, info, 32 ) );
	const key = Buffer.from(
		hkdfSync(
			'sha256',
			ikm,
			salt,
			Buffer.from( 'Content-Encoding: aes128gcm\0' ),
			16
		)
	);
	const nonce = Buffer.from(
		hkdfSync(
			'sha256',
			ikm,
			salt,
			Buffer.from( 'Content-Encoding: nonce\0' ),
			12
		)
	);
	const decipher = createDecipheriv( 'aes-128-gcm', key, nonce );
	decipher.setAuthTag( record.subarray( -16 ) );
	const plain = Buffer.concat( [
		decipher.update( record.subarray( 0, -16 ) ),
		decipher.final(),
	] );
	// The last record ends with the delimiter 0x02, then padding (none here).
	expect( plain[ plain.length - 1 ] ).toBe( 2 );
	return plain.subarray( 0, -1 ).toString( 'utf8' );
}

/**
 * Checks the VAPID header: an ES256 token for the push service's origin, signed with the key it names, which is the
 * site's public key in `/config`.
 *
 * @param {string} header    The Authorization header.
 * @param {string} publicKey The site's public key (base64url).
 */
function expectVapid( header, publicKey ) {
	const match = /^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/.exec(
		header
	);
	expect( match, header ).not.toBeNull();
	const [ , head, claims, signature, key ] = match;
	expect( key ).toBe( publicKey );
	expect( JSON.parse( Buffer.from( head, 'base64url' ) ) ).toEqual( {
		typ: 'JWT',
		alg: 'ES256',
	} );
	const body = JSON.parse( Buffer.from( claims, 'base64url' ) );
	expect( body.aud ).toBe( 'https://push.example.test' );
	expect( body.exp ).toBeGreaterThan( Date.now() / 1000 );
	expect( body.exp ).toBeLessThanOrEqual( Date.now() / 1000 + 24 * 3600 );
	const raw = Buffer.from( key, 'base64url' );
	const verifier = createPublicKey( {
		key: {
			kty: 'EC',
			crv: 'P-256',
			x: base64url( raw.subarray( 1, 33 ) ),
			y: base64url( raw.subarray( 33, 65 ) ),
		},
		format: 'jwk',
	} );
	expect(
		verify(
			'sha256',
			Buffer.from( `${ head }.${ claims }` ),
			{ key: verifier, dsaEncoding: 'ieee-p1363' },
			Buffer.from( signature, 'base64url' )
		)
	).toBe( true );
}

/**
 * The answer to the next POST to a path of the public API, sent by the widget's worker (so it is awaited on the
 * browser context, which sees the worker's requests).
 *
 * @param {string} path The path under the API.
 * @return {Promise<import('@playwright/test').Response>} The answer.
 */
function apiResponse( path ) {
	return member.context.waitForEvent( 'response', {
		predicate: ( response ) =>
			response.url().includes( `/quelora/v1/${ path }` ) &&
			response.request().method() === 'POST',
	} );
}

test.describe( 'web push', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		wp( [
			'eval',
			'\\Quelora\\Comments\\Plugin::pushKeys()->setEnabled( true );',
		] );
		wp( [ 'option', 'delete', 'quelora_e2e_push' ] );
		wp( [ 'option', 'delete', 'quelora_e2e_push_status' ] );
		const stamp = Date.now();
		post = newPost( `Quelora e2e push ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		member = await newMember( browser, `quelora-e2e-pu-${ stamp }` );
		replier = await newMember( browser, `quelora-e2e-pr-${ stamp }` );
		for ( const visitor of [ member, replier ] ) {
			visitor.post = { id: post.id, url: post.url };
		}
		await member.context.grantPermissions( [ 'notifications' ], {
			origin: member.origin,
		} );
		// The browser's push service: a subscription with the test's keys, no request to a vendor.
		await stubPushService( member.context, {
			endpoint: ENDPOINT,
			p256dh: P256DH,
			auth: AUTH,
		} );
		memberComment = await comment(
			member,
			post.entity,
			'A comment whose replies are pushed'
		);
	} );

	test.afterAll( async () => {
		wp( [
			'eval',
			'\\Quelora\\Comments\\Plugin::pushKeys()->setEnabled( false );',
		] );
		wp( [ 'option', 'delete', 'quelora_e2e_push' ] );
		wp( [ 'option', 'delete', 'quelora_e2e_push_status' ] );
		await removeMember( member );
		await removeMember( replier );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'a new member is not asked: push is off until they turn it on', async () => {
		const profile = await asMember( member, 'GET', 'profile/get' );
		expect( profile.body.profile.settings.notifications.push ).toBe(
			false
		);
		const input = await pushSwitch( member );
		await expect( input ).not.toBeChecked();
		expect(
			await member.page.evaluate( () => window.__qlcPushCalls() )
		).toEqual( [] );
		await expect(
			member.page.locator( '.ql-permission-modal, #ql-permission-modal' )
		).toHaveCount( 0 );
	} );

	test( 'turning push on subscribes the browser and a reply arrives encrypted and signed', async () => {
		const input = await pushSwitch( member );
		const subscribed = apiResponse( 'notifications/subscribe' );
		await turn( input, true );
		const answer = await subscribed;
		expect( answer.status() ).toBe( 200 );
		expect( ( await answer.json() ).success ).toBe( true );
		await expect
			.poll( () => storedEndpoints( member ) )
			.toEqual( [ ENDPOINT ] );
		await expect
			.poll(
				async () =>
					( await asMember( member, 'GET', 'profile/get' ) ).body
						.profile.settings.notifications.push
			)
			.toBe( true );

		const publicKey = JSON.parse(
			wp( [ 'option', 'get', 'quelora_comments_push' ] )
		).publicKey;
		await comment(
			replier,
			post.entity,
			'A reply that reaches the browser',
			memberComment._id
		);
		runJobs();

		const sent = pushes();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].url ).toBe( ENDPOINT );
		expect( sent[ 0 ].headers[ 'Content-Encoding' ] ).toBe( 'aes128gcm' );
		expect( sent[ 0 ].headers.TTL ).toBe( '86400' );
		expect( sent[ 0 ].headers.Urgency ).toBe( 'normal' );
		expectVapid( sent[ 0 ].headers.Authorization, publicKey );
		const message = JSON.parse( decrypt( sent[ 0 ].body ) );
		expect( message.title ).toBe( 'New comment' );
		expect( message.body ).toContain(
			'commented on your post: A comment whose replies are pushed'
		);
		expect( message.type ).toBe( 'reply' );
		expect( message.url ).toContain(
			`#QUELORA-Q-${ post.entity }-${ memberComment._id }-`
		);
		expect( message.url.startsWith( post.url ) ).toBe( true );
	} );

	test( 'a subscription the push service reports gone is removed', async () => {
		wp( [ 'option', 'update', 'quelora_e2e_push_status', '410' ] );
		await comment(
			replier,
			post.entity,
			'A reply to a browser that left',
			memberComment._id
		);
		runJobs();

		expect( pushes() ).toHaveLength( 2 );
		expect( storedEndpoints( member ) ).toEqual( [] );
		wp( [ 'option', 'delete', 'quelora_e2e_push_status' ] );
	} );

	test( 'turning push off unsubscribes', async () => {
		// Subscribed again (the row was removed above), then off.
		let input = await pushSwitch( member );
		if ( await input.isChecked() ) {
			await turn( input, false );
			await expect.poll( () => storedEndpoints( member ) ).toEqual( [] );
			await expect
				.poll(
					async () =>
						( await asMember( member, 'GET', 'profile/get' ) ).body
							.profile.settings.notifications.push
				)
				.toBe( false );
			input = await pushSwitch( member );
		}
		await turn( input, true );
		await expect
			.poll( () => storedEndpoints( member ) )
			.toEqual( [ ENDPOINT ] );

		const unsubscribed = apiResponse( 'notifications/unsubscribe' );
		await turn( input, false );
		expect( ( await unsubscribed ).status() ).toBe( 200 );
		await expect.poll( () => storedEndpoints( member ) ).toEqual( [] );
		expect(
			await member.page.evaluate( () => window.__qlcPushCalls() )
		).toContain( 'unsubscribe' );
		expect( member.foreignRequests() ).toEqual( [] );
	} );

	test( 'a browser left without a logged-in member drops its subscription', async () => {
		const input = await pushSwitch( member );
		await turn( input, true );
		await expect
			.poll( () => storedEndpoints( member ) )
			.toEqual( [ ENDPOINT ] );
		const before = (
			await member.page.evaluate( () => window.__qlcPushCalls() )
		).filter( ( call ) => call === 'unsubscribe' ).length;

		// The member logged out of WordPress (the hint cookie goes with the logged-in cookie, and a page rendered for
		// a logged-in user sets the hint again): the next page drops the browser's subscription, so a shared browser
		// stops getting their notifications.
		await member.context.clearCookies( {
			name: /^(wordpress_logged_in_.*|quelora_li)$/,
		} );
		await member.page.goto( member.post.url );
		await expect
			.poll(
				async () =>
					(
						await member.page.evaluate( () =>
							window.__qlcPushCalls()
						)
					).filter( ( call ) => call === 'unsubscribe' ).length
			)
			.toBe( before + 1 );
		expect(
			await member.page.evaluate( () =>
				window.localStorage.getItem( '__qlcPushKey' )
			)
		).toBeNull();

		// The push service then reports the endpoint gone, and the site deletes it at its next send.
		wp( [ 'option', 'update', 'quelora_e2e_push_status', '410' ] );
		await comment(
			replier,
			post.entity,
			'A reply after the member left',
			memberComment._id
		);
		runJobs();
		expect( storedEndpoints( member ) ).toEqual( [] );
		wp( [ 'option', 'delete', 'quelora_e2e_push_status' ] );
	} );
} );
