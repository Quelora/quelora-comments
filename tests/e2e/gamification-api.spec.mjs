/**
 * Gamification's admin switch and members' reads on a real server (task 7.6, specs/gamification.md §5, §6): an
 * administrator turns the extension on through `PUT /admin/gamification/config` (the extension registry runs its
 * migration and defaults in that request), a member's comment earns once the tick ran, the member reads their state
 * and the leaderboard, an administrator adds coins and reads the member's state, and once turned off again the
 * members' routes no longer exist.
 *
 * Turning gamification on is site-wide, so the test runs with the `@global-state` ones and turns it off again; its
 * tables and rows stay, as turning it off keeps the data.
 */
import { test, expect } from '@playwright/test';
import { APP_PATH, logIn } from './lib/admin.mjs';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/**
 * A request to the admin API as the logged-in administrator of the page, with the REST nonce.
 *
 * @param {import('@playwright/test').Page} page   The administrator's page, on the plugin's screen.
 * @param {string}                          method HTTP method.
 * @param {string}                          path   Path under the admin API.
 * @param {Object}                          [body] JSON body.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
function asAdmin( page, method, path, body ) {
	return page.evaluate(
		async ( { verb, route, json } ) => {
			const { restRoot, nonce } = window.QueloraCommentsAdmin;
			const response = await window.fetch( restRoot + route, {
				method: verb,
				headers: {
					'X-WP-Nonce': nonce,
					'Content-Type': 'application/json',
				},
				body: json ? JSON.stringify( json ) : undefined,
			} );
			return { status: response.status, body: await response.json() };
		},
		{ verb: method, route: path, json: body }
	);
}

test.describe( 'gamification admin switch and reads', GLOBAL_STATE, () => {
	/** @type {import('@playwright/test').BrowserContext} */
	let context;
	/** @type {import('@playwright/test').Page} */
	let admin;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {number} */
	let postId;

	test.beforeAll( async ( { browser } ) => {
		context = await browser.newContext();
		admin = await context.newPage();
		await logIn( admin, 'admin' );
		await admin.goto( APP_PATH );
	} );

	test.afterAll( async () => {
		if ( admin ) {
			await asAdmin( admin, 'PUT', 'gamification/config', {
				enabled: false,
			} );
		}
		await context?.close();
		await removeMember( member );
		if ( postId ) {
			wp( [ 'post', 'delete', String( postId ), '--force' ] );
		}
	} );

	test( 'the switch, a member state, the leaderboard and an adjustment', async ( {
		browser,
	} ) => {
		const on = await asAdmin( admin, 'PUT', 'gamification/config', {
			enabled: true,
		} );
		expect( on.status, JSON.stringify( on.body ) ).toBe( 200 );
		expect( on.body.config ).toMatchObject( {
			cid: 'local',
			enabled: true,
		} );

		const stamp = Date.now();
		const post = newPost( `Quelora e2e gamification reads ${ stamp }` );
		postId = post.id;
		member = await newMember( browser, `quelora-e2e-gamir-${ stamp }` );
		await comment( member, post.entity, 'A comment that earns' );
		const prefix = wp( [ 'db', 'prefix' ] );
		const [ profileId, author ] = sql(
			`SELECT _id, author FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
		).split( '\t' );
		wp( [
			'cron',
			'event',
			'run',
			'quelora_comments_job_gamification-tick',
		] );
		runJobs();

		const state = await asMember( member, 'GET', 'gamification/me' );
		expect( state.status, JSON.stringify( state.body ) ).toBe( 200 );
		const coins = state.body.walletBalance;
		expect( state.body ).toMatchObject( {
			isGuest: false,
			lifetimePoints: 150,
			streak: 1,
		} );
		expect( coins ).toBeGreaterThan( 0 );

		const board = await asMember(
			member,
			'GET',
			'gamification/leaderboard?period=lifetime&limit=50'
		);
		expect( board.status ).toBe( 200 );
		const own = [
			...board.body.leaderboard,
			...( board.body.userRank ? [ board.body.userRank ] : [] ),
		].filter( ( entry ) => author === entry.profile.author );
		expect( own, JSON.stringify( board.body ) ).toHaveLength( 1 );
		expect( own[ 0 ].points ).toBe( 150 );

		const adjusted = await asAdmin(
			admin,
			'POST',
			'gamification/adjustment',
			{
				profileId,
				amount: 5,
				description: 'E2E gift',
			}
		);
		expect( adjusted ).toEqual( { status: 200, body: { success: true } } );
		const status = await asAdmin(
			admin,
			'GET',
			`gamification/status/${ author }`
		);
		expect( status.status ).toBe( 200 );
		expect( status.body.status.walletBalance ).toBe( coins + 5 );
		const ledger = await asAdmin(
			admin,
			'GET',
			`gamification/ledger/${ author }`
		);
		expect( ledger.body.data[ 0 ] ).toMatchObject( {
			type: 'ADJUSTMENT',
			source: 'ADMIN',
			amount: 5,
			description: 'E2E gift',
		} );

		const off = await asAdmin( admin, 'PUT', 'gamification/config', {
			enabled: false,
		} );
		expect( off.body.config.enabled ).toBe( false );
		const gone = await asMember( member, 'GET', 'gamification/me' );
		expect( [ gone.status, gone.body.code ] ).toEqual( [
			404,
			'rest_no_route',
		] );
		// The settings stay reachable while off: they turn it on.
		expect(
			( await asAdmin( admin, 'GET', 'gamification/config' ) ).body
				.enabled
		).toBe( false );
	} );
} );
