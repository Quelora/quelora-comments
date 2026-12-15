/**
 * The session the loader hands to the widget (specs/widget-integration.md §5.3, §7.2, decision D143): one token for
 * the whole of one WordPress login, reused across page views and tabs, so the widget's encrypted profile cache stays
 * readable and a page view costs no mint; a new token and nothing of the previous member after a logout and another
 * login; a renewal when a tab comes back after its token expired; a widget that starts as a guest when the mint is
 * slow and gets the session when it arrives; and no `GET /health` at boot.
 *
 * The tests make their own post and members, and change nothing the whole site shares.
 */
import { createHash, randomBytes } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { API_PATH, MINT_PATH } from './lib/browser.mjs';
import { newMember, newPost, removeMember } from './lib/moderation.mjs';
import { site, wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

/** The loader's copy of the session (its cookie path is the site's, `/` in wp-env). */
const COPY_KEY = 'quelora_loader_session:/';

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor[]} */
const members = [];
/** Users to delete besides each member's current one. */
const users = [];

/**
 * A member of the test's own, logged in, reading the test's post.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string}                             name    A part of the login.
 * @return {Promise<import('./lib/browser.mjs').Visitor>} Their browser.
 */
async function member( browser, name ) {
	// Unique per call, so copies of this file (`--repeat-each`, workers in parallel) never create the same login.
	const visitor = await newMember(
		browser,
		`qlc-session-${ name }-${ site().run }-${ randomBytes( 3 ).toString(
			'hex'
		) }`
	);
	visitor.post = post;
	members.push( visitor );
	return visitor;
}

/**
 * The `author` id of a user.
 *
 * @param {number} id The user id.
 * @return {string} The id the token's `sub` carries.
 */
function author( id ) {
	return createHash( 'sha256' ).update( String( id ) ).digest( 'hex' );
}

/**
 * The requests of a visitor for their own profile.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The visitor.
 * @return {Object[]} The requests.
 */
function ownProfileRequests( visitor ) {
	return visitor.requestsTo( API_PATH + 'profile/get', 'GET' );
}

/**
 * Waits until the widget's application has loaded (it reads the member's profile then) and a moment more.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function appLoaded( page ) {
	await page.waitForFunction( () => !! window.QueloraApp );
	await page.waitForTimeout( 1500 );
}

/**
 * What the page's storage holds of the session and the member.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<Object>} The loader's copy and the widget's keys.
 */
function stored( page ) {
	return page.evaluate( ( key ) => {
		const copy = JSON.parse( window.localStorage.getItem( key ) || 'null' );
		return {
			copy,
			token: window.localStorage.getItem( 'ql_sso_token' ),
			blocked: window.localStorage.getItem( 'ql_blocked_users' ),
			profile: window.sessionStorage.getItem( 'ql_profile' ),
		};
	}, COPY_KEY );
}

test.beforeAll( () => {
	post = newPost( `Quelora e2e session ${ Date.now() }` );
	post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
} );

test.afterAll( async () => {
	for ( const visitor of members ) {
		await removeMember( visitor );
	}
	for ( const id of users ) {
		wp( [ 'user', 'delete', String( id ), '--yes' ] );
	}
	if ( post ) {
		wp( [ 'post', 'delete', String( post.id ), '--force' ] );
	}
} );

test( 'two page views of one login mint once and read the profile from its cache', async ( {
	browser,
} ) => {
	const a = await member( browser, 'a' );
	const warnings = [];
	a.page.on( 'console', ( message ) => warnings.push( message.text() ) );

	// The login comes back to a post with the widget (the run's post, `logIn`'s redirect): that is the login's first
	// page view, and its loader mints. Wait until that page has its session and the profile in its cache, so the
	// counts do not depend on how far it got before the next navigation.
	await expect( a.page ).toHaveURL( site().post.url );
	await a.page
		.locator( '[data-entity-anchor]' )
		.first()
		.scrollIntoViewIfNeeded();
	await appLoaded( a.page );
	await expect
		.poll( async () => ( await stored( a.page ) ).copy?.sub )
		.toBe( author( a.user.id ) );
	// The widget encrypts the profile into its cache a moment after the answer.
	await expect
		.poll( async () => ( await stored( a.page ) ).profile )
		.not.toBeNull();
	expect( a.requestsTo( MINT_PATH ) ).toHaveLength( 1 );
	expect( ownProfileRequests( a ) ).toHaveLength( 1 );
	const first = await stored( a.page );
	expect( first.copy.hint ).toMatch( /^[0-9a-f]{32}$/ );

	// A page view of another post: the same session and the cached profile.
	await a.page.goto( post.url );
	await a.openPost();
	await appLoaded( a.page );
	expect( a.requestsTo( MINT_PATH ), 'no mint on another post' ).toHaveLength(
		1
	);
	expect( ownProfileRequests( a ) ).toHaveLength( 1 );

	await a.page.reload();
	await a.openPost();
	await appLoaded( a.page );

	expect( a.requestsTo( MINT_PATH ), 'no second mint' ).toHaveLength( 1 );
	expect(
		ownProfileRequests( a ),
		'the profile came from the cache the same token encrypted'
	).toHaveLength( 1 );
	expect( ( await stored( a.page ) ).token ).toBe( first.token );
	expect(
		warnings.filter( ( text ) => /Cache decryption failed/.test( text ) )
	).toEqual( [] );

	// Another tab of the same browser takes the same session.
	const tab = await a.context.newPage();
	await tab.goto( post.url );
	await tab.locator( '[data-entity-anchor]' ).scrollIntoViewIfNeeded();
	await expect(
		tab.locator(
			'[data-entity-anchor] .ql-deterministic[data-entity-ready="true"]'
		)
	).toHaveCount( 1 );
	await appLoaded( tab );
	expect( a.requestsTo( MINT_PATH ) ).toHaveLength( 1 );
	await tab.close();

	// The boot sends no health check: neither resilience nor P2P is on.
	expect( a.requestsTo( API_PATH + 'health' ) ).toEqual( [] );
} );

test( 'a logout and another member on the same browser: a new mint and nothing of the first member', async ( {
	browser,
} ) => {
	const a = members[ 0 ] || ( await member( browser, 'a' ) );
	await a.openPost();
	// The first member's own state: a blocked member, as the widget stores it.
	await a.page.evaluate( () =>
		window.localStorage.setItem(
			'ql_blocked_users',
			JSON.stringify( {
				value: JSON.stringify( [ 'f'.repeat( 64 ) ] ),
				expiry: null,
			} )
		)
	);
	const { copy } = await stored( a.page );
	expect( copy.session.logoutUrl ).toContain( 'action=logout' );

	await a.page.goto( copy.session.logoutUrl );
	const cookies = await a.context.cookies();
	expect( cookies.map( ( cookie ) => cookie.name ) ).not.toContain(
		'quelora_li'
	);

	// Another member logs in on the same browser.
	const login = `qlc-session-b-${ site().run }-${ randomBytes( 3 ).toString( 'hex' ) }`;
	const id = Number(
		wp( [
			'user',
			'create',
			login,
			`${ login }@example.test`,
			'--role=subscriber',
			`--user_pass=${ site().password }`,
			'--porcelain',
		] )
	);
	users.push( a.user.id );
	a.user = { id, login };
	const mintsBefore = a.requestsTo( MINT_PATH ).length;
	await a.logIn();
	await a.openPost();
	await appLoaded( a.page );

	expect( a.requestsTo( MINT_PATH ).length ).toBe( mintsBefore + 1 );
	const after = await stored( a.page );
	expect( after.copy.sub ).toBe( author( id ) );
	expect( after.copy.hint ).not.toBe( copy.hint );
	expect( after.token ).not.toBe( copy.session.token );
	expect( after.blocked, 'the first member blocked list' ).toBeNull();
} );

test( 'a tab that comes back after its token expired renews it', async ( {
	browser,
} ) => {
	const c = await member( browser, 'c' );
	const page = await c.context.newPage();
	await page.clock.install();
	await page.goto( post.url );
	await page.locator( '[data-entity-anchor]' ).scrollIntoViewIfNeeded();
	await expect(
		page.locator(
			'[data-entity-anchor] .ql-deterministic[data-entity-ready="true"]'
		)
	).toHaveCount( 1 );
	await expect
		.poll( async () => ( await stored( page ) ).copy )
		.not.toBeNull();
	const before = ( await stored( page ) ).copy;
	const mints = c.requestsTo( MINT_PATH ).length;

	// The tab was hidden for twenty minutes: its timers did not run.
	await page.clock.setSystemTime( Date.now() + 20 * 60 * 1000 );
	await page.evaluate( () =>
		window.document.dispatchEvent( new window.Event( 'visibilitychange' ) )
	);

	await expect
		.poll( () => c.requestsTo( MINT_PATH ).length )
		.toBe( mints + 1 );
	// A new session counted from the tab's clock (the token itself may be the same when both mints fall in one
	// second of the server's clock).
	await expect
		.poll( async () => ( await stored( page ) ).copy.session.expiresAt )
		.toBeGreaterThan( before.session.expiresAt + 15 * 60 * 1000 );
	await page.close();
} );

test( 'a slow mint: the widget starts as a guest and the session follows', async ( {
	browser,
} ) => {
	const d = await member( browser, 'd' );
	// The page after the login mints a session: once it is there, the browser forgets it and the widget's state, as
	// on a first visit, and the next mint takes ten seconds (the loader waits four).
	await expect
		.poll( async () => ( await stored( d.page ) ).copy )
		.not.toBeNull();
	await d.page.evaluate( ( key ) => {
		window.localStorage.removeItem( key );
		window.localStorage.removeItem( 'ql_sso_token' );
		window.localStorage.removeItem( 'ql_sso_token_expires' );
		window.sessionStorage.removeItem( 'ql_profile' );
	}, COPY_KEY );
	let answered = false;
	await d.context.route( '**' + MINT_PATH, async ( route ) => {
		await new Promise( ( resolve ) => setTimeout( resolve, 10000 ) );
		await route.continue();
		answered = true;
	} );
	const profiles = ownProfileRequests( d ).length;

	await d.page.goto( post.url );
	await d.openPost();

	expect( answered, 'the bar is drawn before the mint answers' ).toBe(
		false
	);
	expect( ( await stored( d.page ) ).token ).toBeNull();
	await expect.poll( () => answered, { timeout: 30000 } ).toBe( true );
	await expect
		.poll( async () => ( await stored( d.page ) ).token )
		.not.toBeNull();
	await expect
		.poll( () => ownProfileRequests( d ).length )
		.toBeGreaterThan( profiles );
	await d.context.unroute( '**' + MINT_PATH );
} );
