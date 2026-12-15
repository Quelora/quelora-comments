/**
 * Members' gamification data in WordPress's own personal data tools (task 7.9, specs/gamification.md §11.4), on a real
 * server: an administrator adds an export request for a member who earned coins and owns an item, downloads the
 * personal data from Tools → Export Personal Data and finds the member's points, item and history in the file; then
 * erases the member's data from Tools → Erase Personal Data, after which no gamification row of the member is left.
 *
 * Turning gamification on is site-wide, so the test runs with the `@global-state` ones and turns it off again.
 */
import { readFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { readZip } from '../../tools/cloud-load/package.mjs';
import { logIn } from './lib/admin.mjs';
import { newMember, newPost, removeMember, sql } from './lib/moderation.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The member's gamification tables, the event queue included. */
const TABLES = [
	'profiles',
	'ledgers',
	'inventories',
	'quest_progresses',
	'events',
];

/**
 * Turns the extension on or off through the plugin's extension registry, as the admin switch does.
 *
 * @param {boolean} on Whether to turn it on.
 */
function switchGamification( on ) {
	wp( [
		'eval',
		"\\Quelora\\Comments\\Plugin::extensions( $GLOBALS['wpdb'], new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(), new \\Quelora\\Comments\\Extensions\\ExtensionPoints( static function () {} ) )->" +
			( on ? 'enable' : 'disable' ) +
			"( 'gamification' );",
	] );
}

/**
 * Adds a privacy request for an address on one of WordPress's two tools screens, without the confirmation e-mail,
 * and answers its row.
 *
 * @param {import('@playwright/test').Page} page   The administrator's page.
 * @param {string}                          screen `export-personal-data.php` or `erase-personal-data.php`.
 * @param {string}                          email  The member's address.
 * @return {Promise<import('@playwright/test').Locator>} The request's row.
 */
async function request( page, screen, email ) {
	await page.goto( `/wp-admin/${ screen }` );
	await page.fill( '#username_or_email_for_privacy_request', email );
	await page.uncheck( '#send_confirmation_email' );
	await Promise.all( [
		page.waitForURL( new RegExp( screen ) ),
		page.click( '#submit' ),
	] );
	const row = page.locator( 'tr', { hasText: email } ).first();
	await expect( row ).toBeVisible();
	await row.hover();
	return row;
}

test.describe(
	'gamification data in the personal data tools',
	GLOBAL_STATE,
	() => {
		/** @type {string} */
		let prefix;
		/** @type {import('./lib/browser.mjs').Visitor} */
		let member;
		/** @type {{id: number, entity: string, title: string}} */
		let post;
		/** @type {string} The member's profile id. */
		let profile;
		/** @type {string} */
		let email;
		/** @type {string} The item the member owns. */
		const item = randomBytes( 12 ).toString( 'hex' );
		/** @type {string} The member's inventory row of the item. */
		const owned = randomBytes( 12 ).toString( 'hex' );

		/**
		 * The member's rows in each gamification table.
		 *
		 * @return {Object<string, number>} Rows by table.
		 */
		function rows() {
			return Object.fromEntries(
				TABLES.map( ( table ) => [
					table,
					Number(
						sql(
							`SELECT COUNT(*) FROM ${ prefix }quelora_gamification_${ table } WHERE profile_id = '${ profile }'`
						)
					),
				] )
			);
		}

		test.beforeAll( async ( { browser } ) => {
			switchGamification( true );
			prefix = wp( [ 'db', 'prefix' ] );
			const stamp = Date.now();
			post = newPost( `Quelora e2e gamification privacy ${ stamp }` );
			member = await newMember(
				browser,
				`quelora-e2e-gprivacy-${ stamp }`
			);
			email = `quelora-e2e-gprivacy-${ stamp }@example.test`;
			member.post = {
				id: post.id,
				url: wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] ),
			};
			await member.openPost();
			await member.openThread();
			await member.send( 'A comment that earns coins' );
			wp( [
				'cron',
				'event',
				'run',
				'quelora_comments_job_gamification-tick',
			] );
			runJobs();
			profile = sql(
				`SELECT _id FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
			);
			sql(
				`INSERT INTO ${ prefix }quelora_gamification_shop_items (_id, name, priceCoins, type, effectType, metadata, category, active, sort_order, created_at) VALUES ('${ item }', 'Privacy test frame', 1, 'PERMANENT', 'PROFILE_FRAME', '{}', 'COSMETIC', 1, 0, UTC_TIMESTAMP(3))`
			);
			sql(
				`INSERT INTO ${ prefix }quelora_gamification_inventories (_id, profile_id, item_id, quantity, isActive, metadata, created_at) VALUES ('${ owned }', '${ profile }', '${ item }', 1, 1, '{}', UTC_TIMESTAMP(3))`
			);
		} );

		test.afterAll( async () => {
			sql(
				`DELETE FROM ${ prefix }quelora_gamification_inventories WHERE item_id = '${ item }'`
			);
			sql(
				`DELETE FROM ${ prefix }quelora_gamification_shop_items WHERE _id = '${ item }'`
			);
			wp( [
				'eval',
				`foreach ( get_posts( [ 'post_type' => 'user_request', 'post_status' => 'any', 'numberposts' => -1, 'title' => '${ email }' ] ) as $request ) { wp_delete_post( $request->ID, true ); }`,
			] );
			switchGamification( false );
			await removeMember( member );
			if ( post ) {
				wp( [ 'post', 'delete', String( post.id ), '--force' ] );
			}
		} );

		test( 'an administrator exports and then erases a member’s gamification data', async ( {
			page,
		} ) => {
			test.setTimeout( 120_000 );
			const before = rows();
			expect( before.profiles ).toBe( 1 );
			expect( before.ledgers ).toBeGreaterThan( 0 );
			expect( before.inventories ).toBe( 1 );
			const coins = sql(
				`SELECT walletBalance FROM ${ prefix }quelora_gamification_profiles WHERE profile_id = '${ profile }'`
			);
			await logIn( page, 'admin' );

			// Export: the file WordPress makes holds the member's points, item and history.
			const exportRow = await request(
				page,
				'export-personal-data.php',
				email
			);
			const [ download ] = await Promise.all( [
				page.waitForEvent( 'download', { timeout: 60_000 } ),
				exportRow
					.getByRole( 'button', { name: 'Download personal data' } )
					.click(),
			] );
			const files = readZip( readFileSync( await download.path() ) );
			const html = files.get( 'index.html' ).toString( 'utf8' );
			expect( html ).toContain( 'Points and coins' );
			expect( html ).toContain( 'Shop items' );
			expect( html ).toContain( 'Privacy test frame' );
			expect( html ).toContain( 'Points and coins history' );
			expect( html ).toContain( `<td>${ coins }</td>` );

			// Erasure: nothing of the member is left in the gamification tables.
			const eraseRow = await request(
				page,
				'erase-personal-data.php',
				email
			);
			await eraseRow
				.getByRole( 'button', {
					name: 'Erase personal data',
					exact: true,
				} )
				.click();
			// WordPress shows the outcome in a row of its own under the request once every eraser is done.
			await expect(
				page.locator( 'tr.request-results .notice-success' )
			).toBeVisible( { timeout: 60_000 } );
			expect( rows() ).toEqual( {
				profiles: 0,
				ledgers: 0,
				inventories: 0,
				quest_progresses: 0,
				events: 0,
			} );
		} );
	}
);
