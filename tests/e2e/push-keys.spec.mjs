/**
 * The push key file (decision D153) in Chromium, end to end: the administrator exports the site's VAPID keys after a
 * confirmation and imports the file again (nothing changes); after a move to a server with other salts and an empty
 * subscriptions table, importing the file makes the key readable again and a returning member's browser, which still
 * holds its subscription made with the same key, sends it to the site again once in its session (widget change W33);
 * importing another pair removes the subscriptions, `/config` serves the new public key and the member's browser
 * subscribes again with it. Files that are not a key file are refused with their own message.
 *
 * The browser's push service is stubbed as in push.spec.mjs. The keys of the other pair are made by the test at run
 * time and written to a temporary folder, removed afterwards. Push is a site setting, so the test is `@global-state`;
 * it puts push back off without keys.
 */
import { createECDH, generateKeyPairSync, randomBytes } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn } from './lib/admin.mjs';
import { API_PATH } from './lib/browser.mjs';
import { newMember, newPost, removeMember, sql } from './lib/moderation.mjs';
import {
	pushSwitch,
	storedEndpoints,
	stubPushService,
	turn,
} from './lib/push.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

const SETTINGS = `${ APP_PATH }&tab=settings&section=push`;

/** The browser's push subscription: its keys, which only the test (the "browser") holds. */
const browserKeys = createECDH( 'prime256v1' );
browserKeys.generateKeys();
const ENDPOINT = `https://push.example.test/send/${ randomBytes( 8 ).toString(
	'hex'
) }`;

/** Where the downloaded and the made key files go; removed after the tests. */
const folder = mkdtempSync( join( tmpdir(), 'qlc-push-keys-' ) );

/** @type {{id: number, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} The member who subscribed. */
let member;
/** @type {string} The exported file's path. */
let exportedPath;
/** @type {Object} The exported file's fields. */
let exported;

/**
 * The site's push options as stored.
 *
 * @return {{state: Object, cipher: string}} The public state and the encrypted private key.
 */
function stored() {
	return {
		state: JSON.parse( wp( [ 'option', 'get', 'quelora_comments_push' ] ) ),
		cipher: wp( [ 'option', 'get', 'quelora_comments_push_private_key' ] ),
	};
}

/**
 * A key file of a new pair, made with Node's crypto (no key is a fixture).
 *
 * @return {Object} The file's fields.
 */
function newKeyFile() {
	const { privateKey } = generateKeyPairSync( 'ec', {
		namedCurve: 'prime256v1',
	} );
	const jwk = privateKey.export( { format: 'jwk' } );
	return {
		format: 'quelora-push-keys',
		version: 1,
		publicKey: Buffer.concat( [
			Buffer.from( [ 4 ] ),
			Buffer.from( jwk.x, 'base64url' ),
			Buffer.from( jwk.y, 'base64url' ),
		] ).toString( 'base64url' ),
		privateKey: jwk.d,
		createdAt: Math.floor( Date.now() / 1000 ),
	};
}

/**
 * Writes a file to the temporary folder.
 *
 * @param {string} name     The file name.
 * @param {string} contents The text.
 * @return {string} Its path.
 */
function writeFile( name, contents ) {
	const path = join( folder, name );
	writeFileSync( path, contents, { mode: 0o600 } );
	return path;
}

/**
 * Chooses a file in the Push section's import and accepts the confirmation; returns the import's answer.
 *
 * @param {import('@playwright/test').Page} page The administrator's page.
 * @param {string}                          path The file.
 * @return {Promise<import('@playwright/test').Response>} The answer.
 */
async function importFile( page, path ) {
	await page
		.getByTestId( 'qlc-settings-push-import-file' )
		.setInputFiles( path );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText(
		'Import the push keys from this file?'
	);
	await expect( dialog ).toContainText( 'every subscription is removed' );
	const answer = page.waitForResponse( /settings\/push\/import/ );
	await dialog.getByRole( 'button', { name: 'Import keys' } ).click();
	return answer;
}

/**
 * The POSTs of the member's browser that sent a subscription to the site.
 *
 * @return {number} How many.
 */
function subscribeRequests() {
	return member.requestsTo( `${ API_PATH }notifications/subscribe`, 'POST' )
		.length;
}

/**
 * The answer to the member's next subscription POST, sent by the widget's worker (so it is awaited on the browser
 * context, which sees the worker's requests). Once it is in, the request is counted by `subscribeRequests()`: the
 * stored row alone does not say so, because `wp()` blocks the test's event loop while the browser's request event
 * waits to be delivered.
 *
 * @return {Promise<import('@playwright/test').Response>} The answer.
 */
function subscribeAnswer() {
	return member.context.waitForEvent( 'response', {
		predicate: ( response ) =>
			response
				.url()
				.startsWith(
					`${ member.origin }${ API_PATH }notifications/subscribe`
				) && response.request().method() === 'POST',
	} );
}

/**
 * The member comes back in a new tab (a new browser session for the widget) and opens the post.
 */
async function memberReturns() {
	await member.page.close();
	member.page = await member.context.newPage();
	await member.page.goto( member.post.url );
	await member.openPost();
}

/**
 * The stubbed push service's calls in the member's browser.
 *
 * @return {Promise<string[]>} `subscribe` and `unsubscribe`, in order.
 */
function pushCalls() {
	return member.page.evaluate( () => window.__qlcPushCalls() );
}

test.describe( 'push key file', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		wp( [ 'option', 'delete', 'quelora_comments_push' ] );
		wp( [ 'option', 'delete', 'quelora_comments_push_private_key' ] );
		wp( [
			'eval',
			'\\Quelora\\Comments\\Plugin::pushKeys()->setEnabled( true );',
		] );
		const stamp = Date.now();
		post = newPost( `Quelora e2e push keys ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		member = await newMember( browser, `quelora-e2e-pk-${ stamp }` );
		member.post = { id: post.id, url: post.url };
		await member.context.grantPermissions( [ 'notifications' ], {
			origin: member.origin,
		} );
		await stubPushService( member.context, {
			endpoint: ENDPOINT,
			p256dh: browserKeys.getPublicKey(),
			auth: randomBytes( 16 ),
		} );
	} );

	test.afterAll( async () => {
		wp( [ 'option', 'delete', 'quelora_comments_push' ] );
		wp( [ 'option', 'delete', 'quelora_comments_push_private_key' ] );
		await removeMember( member );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
		rmSync( folder, { recursive: true, force: true } );
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
	} );

	test( 'a member subscribes with the site keys', async () => {
		const input = await pushSwitch( member );
		await turn( input, true );
		await expect
			.poll( () => storedEndpoints( member ) )
			.toEqual( [ ENDPOINT ] );
	} );

	test( 'the export asks first and downloads the key file; importing it back changes nothing', async ( {
		page,
	} ) => {
		await page.goto( SETTINGS );
		const exportButton = page.getByTestId( 'qlc-settings-push-export' );

		// Cancel sends nothing.
		await exportButton.click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'Export the push keys?' );
		await expect( dialog ).toContainText( 'Keep it like a password' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		await exportButton.click();
		const answer = page.waitForResponse( /settings\/push\/export/ );
		const download = page.waitForEvent( 'download' );
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Export keys' } )
			.click();
		const response = await answer;
		expect( response.request().method() ).toBe( 'POST' );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		const file = await download;
		expect( file.suggestedFilename() ).toMatch(
			/^quelora-push-keys-[\w.-]+-\d{4}-\d{2}-\d{2}\.json$/
		);
		exportedPath = join( folder, 'exported.json' );
		await file.saveAs( exportedPath );
		exported = JSON.parse( readFileSync( exportedPath, 'utf8' ) );
		expect( Object.keys( exported ) ).toEqual( [
			'format',
			'version',
			'publicKey',
			'privateKey',
			'createdAt',
		] );
		const before = stored();
		expect( exported.format ).toBe( 'quelora-push-keys' );
		expect( exported.version ).toBe( 1 );
		expect( exported.publicKey ).toBe( before.state.publicKey );
		expect( exported.privateKey ).toMatch( /^[\w-]{43}$/ );
		expect( before.cipher ).not.toContain( exported.privateKey );
		await expect( page.getByText( 'Key file downloaded.' ) ).toBeVisible();

		const imported = await importFile( page, exportedPath );
		expect( imported.status() ).toBe( 200 );
		expect( await imported.json() ).toMatchObject( {
			imported: 'unchanged',
			removed: 0,
			subscriptions: 1,
		} );
		await expect(
			page.getByText( "The file holds the site's current keys" )
		).toBeVisible();
		expect( stored() ).toEqual( before );
		expect( storedEndpoints( member ) ).toEqual( [ ENDPOINT ] );
	} );

	test( 'files that are not a key file are refused with their own message', async ( {
		page,
	} ) => {
		await page.goto( SETTINGS );
		const before = stored();
		const imports = [];
		page.on( 'request', ( request ) => {
			if ( /settings\/push\/import/.test( request.url() ) ) {
				imports.push( request.url() );
			}
		} );

		// Not JSON: refused in the page, before anything is sent.
		await page
			.getByTestId( 'qlc-settings-push-import-file' )
			.setInputFiles( writeFile( 'notes.json', 'not a key file' ) );
		await expect( page.getByText( 'it is not JSON' ) ).toBeVisible();
		expect( imports ).toEqual( [] );

		// Two valid keys that are not one pair: refused by the site.
		const mismatched = {
			...exported,
			publicKey: newKeyFile().publicKey,
		};
		const refused = await importFile(
			page,
			writeFile( 'mismatched.json', JSON.stringify( mismatched ) )
		);
		expect( refused.status() ).toBe( 400 );
		expect( ( await refused.json() ).code ).toBe( 'key_mismatch' );
		await expect(
			page.getByText( 'does not belong to its private key' )
		).toBeVisible();
		expect( stored() ).toEqual( before );
	} );

	test( 'after a move to other salts and an empty table, the import restores the key and the member comes back', async ( {
		page,
	} ) => {
		// The same database on a server with other salts: the private key no longer decrypts, and the subscriptions
		// were not kept.
		wp( [
			'option',
			'update',
			'quelora_comments_push_private_key',
			`${ randomBytes( 16 ).toString( 'hex' ) }:${ randomBytes(
				48
			).toString( 'hex' ) }`,
		] );
		sql( 'DELETE FROM wp_quelora_push_subscriptions' );
		await page.goto( SETTINGS );
		await expect(
			page.getByTestId( 'qlc-settings-push-key-unreadable' )
		).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-settings-push-export' )
		).toHaveCount( 0 );

		const imported = await importFile( page, exportedPath );
		expect( imported.status() ).toBe( 200 );
		expect( await imported.json() ).toMatchObject( {
			imported: 'restored',
			removed: 0,
			keyUnreadable: false,
			publicKey: exported.publicKey,
		} );
		await expect(
			page.getByText( 'the private key can be read again' )
		).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-settings-push-key-unreadable' )
		).toHaveCount( 0 );
		await expect(
			page.getByTestId( 'qlc-settings-push-export' )
		).toBeVisible();

		// The member's browser still holds its subscription with the same key: it sends it again in a new session,
		// without subscribing anew, and only once in that session.
		const subscribes = ( await pushCalls() ).filter(
			( call ) => call === 'subscribe'
		).length;
		const sent = subscribeRequests();
		const subscribed = subscribeAnswer();
		await memberReturns();
		const answer = await subscribed;
		expect( answer.status() ).toBe( 200 );
		expect( await answer.json() ).toMatchObject( {
			success: true,
			message: 'Subscription created',
		} );
		expect( storedEndpoints( member ) ).toEqual( [ ENDPOINT ] );
		expect( subscribeRequests() ).toBe( sent + 1 );
		expect(
			( await pushCalls() ).filter( ( call ) => call === 'subscribe' )
				.length
		).toBe( subscribes );
		// The session remembers it: another page view in the same tab sends nothing. Nothing marks the end of the
		// widget's start, so the check waits a few seconds.
		expect(
			await member.page.evaluate( () =>
				window.sessionStorage.getItem( 'ql_push_session_sent' )
			)
		).toBeTruthy();
		await member.page.reload();
		await member.openPost();
		await member.page.waitForTimeout( 3000 );
		expect( subscribeRequests() ).toBe( sent + 1 );
	} );

	test( 'importing another pair removes the subscriptions and serves the new key', async ( {
		page,
	} ) => {
		await page.goto( SETTINGS );
		const other = newKeyFile();

		const imported = await importFile(
			page,
			writeFile( 'other.json', JSON.stringify( other ) )
		);
		expect( imported.status() ).toBe( 200 );
		expect( await imported.json() ).toMatchObject( {
			imported: 'replaced',
			removed: 1,
			subscriptions: 0,
			enabled: true,
			publicKey: other.publicKey,
		} );
		await expect(
			page.getByText( 'Subscriptions removed: 1.' )
		).toBeVisible();
		expect( storedEndpoints( member ) ).toEqual( [] );
		const config = await page.request.get( `${ API_PATH }config`, {
			headers: {
				'X-Client-Id': wp( [ 'option', 'get', 'quelora_client_id' ] ),
			},
		} );
		expect( config.status() ).toBe( 200 );
		expect( ( await config.json() ).vapid.publicKey ).toBe(
			other.publicKey
		);

		// The member's subscription was made with the old key: their browser subscribes again with the new one.
		await memberReturns();
		await expect
			.poll( () => storedEndpoints( member ) )
			.toEqual( [ ENDPOINT ] );
		expect( ( await pushCalls() ).slice( -2 ) ).toEqual( [
			'unsubscribe',
			'subscribe',
		] );
	} );
} );
