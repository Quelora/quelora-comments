/**
 * What members see of gamification in the widget (task 7.8, specs/gamification.md §8): the community widget's
 * gamification chunk, which `/config` lists in `plugins.ui` only while the extension is on (§8.2).
 *
 * - Off: `/config` lists no UI module, and the member's browser requests no byte of the chunk (script, stylesheet,
 *   translations) and no gamification route; the profile menu has no "Karma" entry.
 * - On: a member comments from the widget, the tick pays the comment, and the panel opened from the profile menu shows
 *   the level, the progress to the next level, the wallet and the points the API answers; this month's leaderboard
 *   lists the member; a daily quest completed by the comment is claimed from the panel once (a second press sends
 *   nothing) and stays claimed; the own profile shows the level badge with a button back to the panel. Every view is
 *   reached by keyboard and named for screen readers.
 *
 * Screenshots of each view in light, dark and Hebrew (right to left) are saved in the test's results, or in the folder
 * named by `QUELORA_E2E_SHOTS`, for review.
 *
 * Turning gamification on is site-wide, so the tests run with the `@global-state` ones and turn it off again; its
 * tables and rows stay, as turning it off keeps the data.
 */
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { randomBytes } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { API_PATH } from './lib/browser.mjs';
import {
	asMember,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The chunk's files in the vendored build. */
const CHUNK = /\/widget\/extensions\/gamification\.(js|css)(\?|$)/;

/** The chunk's translations. */
const TRANSLATIONS = /\/widget\/locales\/[a-z]+\/gamification\.json/;

/** The gamification routes of the public API. */
const ROUTES = /\/wp-json\/quelora\/v1\/gamification\//;

/**
 * Turns the extension on or off through the plugin's extension registry, as the admin switch does (task 7.6).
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
 * Saves a screenshot of an element for review.
 *
 * @param {import('@playwright/test').Locator}  locator  What to take.
 * @param {import('@playwright/test').TestInfo} testInfo The test.
 * @param {string}                              name     The file's name.
 */
async function shot( locator, testInfo, name ) {
	const folder = process.env.QUELORA_E2E_SHOTS;
	if ( folder ) {
		mkdirSync( folder, { recursive: true } );
	}
	await locator.screenshot( {
		path: folder ? join( folder, name ) : testInfo.outputPath( name ),
		animations: 'disabled',
	} );
}

/**
 * Sets the widget's theme as its settings do.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {'light'|'dark'}                  name The theme.
 */
async function theme( page, name ) {
	await page.evaluate( ( value ) => {
		document
			.getElementById( 'ql-theme-root' )
			.setAttribute( 'data-theme', value );
	}, name );
}

/**
 * Opens the profile menu from the comment bar's avatar with the keyboard and picks its "Karma" entry.
 *
 * @param {import('./lib/browser.mjs').Visitor} member The member.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function openPanel( member ) {
	const { page } = member;
	await member.ensureThread();
	const avatar = page.locator( '#ql-comments .profile-settings' );
	await avatar.focus();
	await page.keyboard.press( 'Enter' );
	// The menu's first entry takes the focus ("My profile"); "Karma" follows it.
	await expect(
		page.locator(
			'#ql-comments .ql-profile-dropup__item[data-action="view-profile"]'
		)
	).toBeFocused();
	await page.keyboard.press( 'Tab' );
	const entry = page.locator(
		'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
	);
	await expect( entry ).toBeFocused();
	await expect( entry ).toHaveAttribute( 'role', 'button' );
	await page.keyboard.press( 'Enter' );
	const panel = page.locator( '#ql-gamification' );
	await expect( panel ).toHaveClass( /\bactive\b/ );
	await expect( panel.locator( '.ql-gamification' ) ).toBeFocused();
	await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
		'aria-busy',
		'false'
	);
	return panel;
}

test.describe( 'gamification in the widget', GLOBAL_STATE, () => {
	/** @type {string} */
	let prefix;
	/** @type {string} */
	let quest;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {{id: number, entity: string, title: string}} */
	let post;

	test.beforeAll( async ( { browser } ) => {
		switchGamification( false );
		prefix = wp( [ 'db', 'prefix' ] );
		const stamp = Date.now();
		post = newPost( `Quelora e2e gamification widget ${ stamp }` );
		member = await newMember( browser, `quelora-e2e-gamiw-${ stamp }` );
		member.post = {
			id: post.id,
			url: wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] ),
		};
	} );

	// The widget's own scripts throw nothing on any page of the spec: a module that reads an import before it is
	// initialised (a circular import) shows only as an error of the page.
	test.afterEach( async () => {
		expect( member.errors ).toEqual( [] );
	} );

	test.afterAll( async () => {
		if ( quest ) {
			sql(
				`UPDATE ${ prefix }quelora_gamification_quests SET active = 0 WHERE _id = '${ quest }'`
			);
		}
		switchGamification( false );
		await removeMember( member );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'nothing of it loads or shows while gamification is off', async () => {
		const { page } = member;
		await member.openPost();
		const config = ( await asMember( member, 'GET', 'config' ) ).body;
		expect( config.plugins?.ui ?? [] ).toEqual( [] );
		await member.openThread();
		await page.locator( '#ql-comments .profile-settings' ).click();
		await expect(
			page.locator( '#ql-comments .ql-profile-dropup--visible' )
		).toBeVisible();
		await expect(
			page.locator(
				'.ql-profile-dropup__item[data-action="gamification"]'
			)
		).toHaveCount( 0 );
		await page.keyboard.press( 'Escape' );

		const urls = member.requests.map( ( request ) => request.url );
		expect( urls.filter( ( url ) => CHUNK.test( url ) ) ).toEqual( [] );
		expect( urls.filter( ( url ) => TRANSLATIONS.test( url ) ) ).toEqual(
			[]
		);
		expect( urls.filter( ( url ) => ROUTES.test( url ) ) ).toEqual( [] );
		await expect( page.locator( '#ql-gamification' ) ).toHaveCount( 0 );
	} );

	test( 'a member earns points by commenting, sees the level and the leaderboard, and claims a quest once', async ( {}, testInfo ) => {
		switchGamification( true );
		quest = randomBytes( 12 ).toString( 'hex' );
		sql(
			`INSERT INTO ${ prefix }quelora_gamification_quests (_id, title, icon, frequency, active, ` +
				'criteria_actionType, criteria_targetCount, rewards_xp, rewards_coins, sort_order, created_at) ' +
				`VALUES ('${ quest }', 'Comment once <b>today</b>', 'comment', 'DAILY', 1, 'COMMENT_CREATED', 1, 30, 10, ` +
				'-1, UTC_TIMESTAMP(3))'
		);
		const { page } = member;
		member.requests.length = 0;
		await page.reload();
		await member.openPost();
		const config = ( await asMember( member, 'GET', 'config' ) ).body;
		expect( config.plugins.ui ).toEqual( [
			{ name: 'Gamification', path: expect.stringMatching( CHUNK ) },
		] );
		await expect
			.poll(
				() =>
					member.requests.filter( ( request ) =>
						CHUNK.test( request.url )
					).length
			)
			.toBe( 2 );

		// The comment is paid by the tick: its WP-Cron event queues a run, the runner applies it.
		await member.openThread();
		await member.send( 'A comment that earns points' );
		wp( [
			'cron',
			'event',
			'run',
			'quelora_comments_job_gamification-tick',
		] );
		runJobs();
		const me = ( await asMember( member, 'GET', 'gamification/me' ) ).body;
		expect( me.lifetimePoints ).toBeGreaterThan( 0 );

		// The menu entry, as members see it.
		await page.locator( '#ql-comments .profile-settings' ).click();
		const menu = page.locator( '#ql-comments .ql-profile-dropup' );
		await expect(
			menu.locator( '[data-action="gamification"]' )
		).toContainText( 'Karma' );
		await shot( menu, testInfo, 'menu-dark.png' );
		await page.keyboard.press( 'Escape' );
		await expect( menu ).toBeHidden();

		// The panel, from the profile menu by keyboard.
		const panel = await openPanel( member );
		await expect( page.locator( '#ql-gamification-title' ) ).toContainText(
			'Karma'
		);
		const summary = panel.locator( '.ql-gamification__summary' );
		await expect(
			summary.locator( '.ql-gamification__level-badge' )
		).toContainText( me.level.name );
		const bar = panel.locator(
			'.ql-gamification__progress [role="progressbar"]'
		);
		await expect( bar ).toHaveAttribute(
			'aria-valuenow',
			String( me.progress )
		);
		await expect( bar ).toHaveAttribute(
			'aria-label',
			new RegExp( me.nextLevel ? me.nextLevel.name : '.' )
		);
		await expect(
			summary.locator( '.ql-gamification__wallet' )
		).toHaveAttribute( 'data-balance', String( me.walletBalance ) );
		// The wallet counts up to the new balance.
		await expect(
			summary.locator( '.ql-gamification__wallet-value' )
		).toHaveText( String( me.walletBalance ) );
		await expect(
			panel.locator( '.ql-gamification__stat-value' ).last()
		).toHaveText(
			new Intl.NumberFormat( 'en', {
				notation: 'compact',
				maximumFractionDigits: 1,
			} ).format( me.lifetimePoints )
		);

		// This month's leaderboard lists the member (among the first five, or as their own row after them).
		const mine = panel.locator( '.ql-gamification__lb-item--me' );
		await expect( mine ).toHaveCount( 1 );
		await expect( mine ).toContainText( 'You' );

		// The quest the comment completed: its title as text, both rewards, a claim button named after it.
		const row = panel.locator(
			`.ql-gamification__quest[data-quest-id="${ quest }"]`
		);
		await expect( row ).toHaveClass( /ql-gamification__quest--claimable/ );
		await expect(
			row.locator( '.ql-gamification__quest-title' )
		).toHaveText( 'Comment once <b>today</b>' );
		await expect(
			row.locator( '.ql-gamification__quest-reward' )
		).toContainText( '+10' );
		await expect(
			row.locator( '.ql-gamification__quest-reward' )
		).toContainText( '+30 XP' );
		const claim = row.getByRole( 'button', {
			name: 'Claim reward: Comment once <b>today</b>',
		} );
		await expect( claim ).toBeVisible();
		await theme( page, 'dark' );
		await shot( panel, testInfo, 'panel-dark.png' );
		await theme( page, 'light' );
		await shot( panel, testInfo, 'panel-light.png' );

		// Claimed once: a double press sends one request; the quest shows its check, the wallet the reward.
		const claims = () =>
			member.requestsTo( API_PATH + 'gamification/claim', 'POST' ).length;
		await claim.focus();
		await Promise.all( [
			page.waitForResponse( ( response ) =>
				/\/gamification\/claim/.test( response.url() )
			),
			page.keyboard.press( 'Enter' ),
			page.keyboard.press( 'Enter' ),
		] );
		await expect( row ).toHaveClass( /ql-gamification__quest--completed/ );
		await expect(
			row.locator( '.ql-gamification__quest-done' )
		).toContainText( 'Reward claimed' );
		await expect(
			summary.locator( '.ql-gamification__wallet' )
		).toHaveAttribute( 'data-balance', String( me.walletBalance + 10 ) );
		await expect(
			summary.locator( '.ql-gamification__wallet-value' )
		).toHaveText( String( me.walletBalance + 10 ) );
		await expect( panel.locator( '[role="status"]' ) ).toContainText(
			'Reward claimed!'
		);
		expect( claims() ).toBe( 1 );
		await shot( panel, testInfo, 'panel-claimed-light.png' );
		const profile = sql(
			`SELECT _id FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
		);
		expect(
			sql(
				`SELECT COUNT(*) FROM ${ prefix }quelora_gamification_ledgers WHERE profile_id = '${ profile }' ` +
					`AND type = 'QUEST_REWARD' AND reference_id = '${ quest }'`
			)
		).toBe( '1' );

		// Escape closes the panel and gives the focus back; opened again, the quest stays claimed.
		await page.keyboard.press( 'Escape' );
		await expect( panel ).not.toHaveClass( /\bactive\b/ );
		await expect(
			page.locator( '#ql-comments .profile-settings' )
		).toBeFocused();
		const again = await openPanel( member );
		await expect(
			again.locator(
				`.ql-gamification__quest[data-quest-id="${ quest }"]`
			)
		).toHaveClass( /ql-gamification__quest--completed/ );
		expect( claims() ).toBe( 1 );

		// The own profile: the level badge, and a button that opens the panel.
		await page.keyboard.press( 'Escape' );
		await page.locator( '#ql-comments .profile-settings' ).click();
		await page
			.locator(
				'#ql-comments .ql-profile-dropup__item[data-action="view-profile"]'
			)
			.click();
		const badges = page.locator( '#ql-profile .ql-gamification-badges' );
		await expect( badges ).toBeVisible();
		await expect( badges ).toContainText( me.level.name );
		await theme( page, 'dark' );
		await shot(
			page.locator( '#ql-community-profile' ),
			testInfo,
			'profile-badges-dark.png'
		);
		await badges.getByRole( 'button', { name: 'Karma' } ).click();
		await expect( panel ).toHaveClass( /\bactive\b/ );
		await page.keyboard.press( 'Escape' );
		await expect( panel ).not.toHaveClass( /\bactive\b/ );
		await expect(
			badges.getByRole( 'button', { name: 'Karma' } )
		).toBeFocused();

		expect( member.foreignRequests() ).toEqual( [] );
	} );

	test( 'the panel reads right to left in Hebrew', async ( {}, testInfo ) => {
		const { page } = member;
		// The site in Hebrew for this member, and the member's own language Hebrew (a profile keeps the language it
		// started with, D74); the widget's copy of the profile is dropped so it reads the new one.
		sql(
			`UPDATE ${ prefix }quelora_profiles SET settings_interface_defaultLanguage = 'he' WHERE wp_user_id = ${ member.user.id }`
		);
		await page.evaluate( () =>
			window.sessionStorage.removeItem( 'ql_profile' )
		);
		await member.context.addCookies( [
			{
				name: 'quelora_e2e_locale',
				value: 'he_IL',
				url: member.origin,
			},
		] );
		await page.reload();
		await member.openPost();
		await expect( page.locator( '#ql-theme-root' ) ).toHaveAttribute(
			'dir',
			'rtl'
		);
		const panel = await openPanel( member );
		await expect( page.locator( '#ql-theme-root' ) ).toHaveAttribute(
			'lang',
			'he'
		);
		await expect( panel ).toHaveCSS( 'direction', 'rtl' );
		await expect( panel.locator( '.ql-gamification' ) ).not.toContainText(
			/\{\{\w+\}\}/
		);
		// Mirrored: the avatar on the right, the wallet on the left.
		const avatar = await panel
			.locator( '.ql-gamification__avatar-box' )
			.boundingBox();
		const wallet = await panel
			.locator( '.ql-gamification__wallet' )
			.boundingBox();
		expect( avatar.x ).toBeGreaterThan( wallet.x );
		await theme( page, 'light' );
		await shot( panel, testInfo, 'panel-rtl-he-light.png' );
		await theme( page, 'dark' );
		await shot( panel, testInfo, 'panel-rtl-he-dark.png' );
		await page.keyboard.press( 'Escape' );
		await member.context.clearCookies( { name: 'quelora_e2e_locale' } );
	} );
} );
