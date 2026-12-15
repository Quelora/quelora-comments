/**
 * Gamification's admin screens (task 7.7, specs/gamification.md §6.1): the tab shows while gamification is off, with a
 * short explanation and the switch only; turned on, the section nav opens the overview, the rules (unsupported ones
 * marked), the levels and the quests, each edit is saved and read back, leaving with unsaved changes asks first, and
 * an administrator finds a member, adjusts their coins and moves them to a level, both then in the member's history.
 * The shop (task 7.4): a frame item is created with an uploaded image, changed and deleted after the question, the
 * GIF unlock setting asks before it closes GIFs, and a level gets a frame image and loses it. The screens stay
 * readable in dark mode and unbroken right to left.
 *
 * Turning gamification on is site-wide, so the tests run with the `@global-state` ones and turn it off again; its
 * tables and rows stay, as turning it off keeps the data.
 */
import { expect, test } from '@playwright/test';
import {
	APP_PATH,
	logIn,
	lowContrast,
	openScreen,
	overflow,
	record,
	ROOT,
} from './lib/admin.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/**
 * The address of a gamification section.
 *
 * @param {string} name    The section.
 * @param {string} [extra] More query, `&level=…`.
 * @return {string} The query.
 */
function section( name, extra = '' ) {
	return `&tab=gamification&section=${ name }${ extra }`;
}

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

/**
 * Sets the WordPress language of the right-to-left administrator (tests/e2e/site/setup.php).
 *
 * @param {string} locale A WordPress locale, or an empty string for the site's.
 */
function setLocale( locale ) {
	wp( [
		'user',
		'meta',
		'update',
		site().users[ 'admin-rtl' ].login,
		'locale',
		locale,
	] );
}

/** A 1×1 PNG, as an administrator would upload a frame. */
const PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
	'base64'
);

test.describe( 'gamification admin screens', GLOBAL_STATE, () => {
	test.describe.configure( { mode: 'serial', timeout: 120 * 1000 } );

	/** @type {import('@playwright/test').Page} */
	let admin;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {number} */
	let postId;
	/** @type {?Object} The rule the test changes, as it was. */
	let storedRule = null;
	const stamp = Date.now();

	test.beforeAll( async ( { browser } ) => {
		admin = await ( await browser.newContext() ).newPage();
		await logIn( admin, 'admin' );
		await admin.goto( APP_PATH );
		await asAdmin( admin, 'PUT', 'gamification/config', {
			enabled: false,
		} );
	} );

	test.afterAll( async () => {
		if ( admin ) {
			await admin.goto( APP_PATH );
			// The item of a run that failed before deleting it: a later run would list it without its image.
			const items = await asAdmin(
				admin,
				'GET',
				'gamification/shop/items'
			);
			for ( const left of items.body ?? [] ) {
				if ( left.name === `E2E frame ${ stamp }` ) {
					await asAdmin(
						admin,
						'DELETE',
						`gamification/shop/items/${ left._id }`
					);
				}
			}
			if ( storedRule ) {
				const { actionType, xpReward, coinReward, dailyLimit, active } =
					storedRule;
				await asAdmin( admin, 'PUT', 'gamification/rules', {
					actionType,
					xpReward,
					coinReward,
					dailyLimit,
					active,
				} );
			}
			await asAdmin( admin, 'PUT', 'gamification/config', {
				enabled: false,
				effects: { gifRequiresItem: false },
			} );
			await admin.context().close();
		}
		setLocale( '' );
		await removeMember( member );
		if ( postId ) {
			wp( [ 'post', 'delete', String( postId ), '--force' ] );
		}
	} );

	test( 'shows the tab while off, with the explanation and the switch only, and turns it on', async () => {
		const recorded = record( admin );
		await openScreen( admin, '', 'qlc-tab-gamification' );
		await admin.getByTestId( 'qlc-tab-gamification' ).click();
		await expect( admin ).toHaveURL( /[?&]tab=gamification\b/ );
		const intro = admin.getByTestId( 'qlc-gamification-intro' );
		await expect( intro ).toContainText( 'Reward your community' );
		await expect( admin.getByTestId( 'qlc-gamification-nav' ) ).toHaveCount(
			0
		);
		const toggle = admin.getByTestId( 'qlc-gamification-switch' );
		await expect( toggle ).not.toBeChecked();

		// The switch follows the stored state, once the server has answered.
		await toggle.click();
		await expect( toggle ).toBeChecked();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Gamification is on.'
		);
		await expect(
			admin.getByTestId( 'qlc-gamification-nav' )
		).toBeVisible();
		await expect( intro ).toHaveCount( 0 );
		await expect(
			admin.getByTestId( 'qlc-gamification-circulation' )
		).toBeVisible();
		// Packs are imported in their own section now (task 7.5).
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-soon' )
		).toHaveCount( 0 );
		// The submenu names it too.
		await expect(
			admin.locator(
				'#adminmenu a[href$="page=quelora-comments&tab=gamification"]'
			)
		).toHaveText( 'Gamification' );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'edits a rule, asks before leaving it unsaved, and marks unsupported rules', async () => {
		const recorded = record( admin );
		await openScreen( admin, section( 'rules' ), 'qlc-gamification-rules' );
		const before = await asAdmin( admin, 'GET', 'gamification/rules' );
		storedRule = before.body.find(
			( rule ) => 'LIKE_GIVEN' === rule.actionType
		);
		expect( storedRule.supported ).toBe( true );
		const unsupported = before.body.filter( ( rule ) => ! rule.supported );
		await expect(
			admin.getByTestId( 'qlc-gamification-rule-unsupported' )
		).toHaveCount( unsupported.length );
		await expect(
			admin.getByTestId( 'qlc-gamification-unsupported' )
		).toContainText( 'Not supported' );

		const coins = admin.getByTestId(
			'qlc-gamification-rule-LIKE_GIVEN-coins'
		);
		const value = String( ( storedRule.coinReward % 50 ) + 7 );
		await coins.fill( value );
		await expect(
			admin.getByTestId( 'qlc-gamification-rules-unsaved' )
		).not.toHaveText( '' );

		// Another section of the app asks first, and stays when refused.
		await admin.getByTestId( 'qlc-gamification-tab-levels' ).click();
		await expect( admin.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Leave without saving?'
		);
		await admin.getByTestId( 'qlc-confirm-cancel' ).click();
		await expect( admin ).toHaveURL( /[?&]section=rules\b/ );
		await expect( coins ).toHaveValue( value );

		await admin.getByTestId( 'qlc-gamification-rules-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Rules saved.'
		);
		await admin.reload();
		await expect( coins ).toHaveValue( value );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'adds, edits and deletes a level, each at its own address', async () => {
		const recorded = record( admin );
		const name = `E2E level ${ stamp }`;
		const points = String( 900000 + ( stamp % 1000 ) );
		await openScreen(
			admin,
			section( 'levels' ),
			'qlc-gamification-levels'
		);
		await admin.getByTestId( 'qlc-gamification-level-add' ).click();
		await expect( admin ).toHaveURL( /[?&]level=new\b/ );
		await admin.getByTestId( 'qlc-gamification-level-name' ).fill( name );
		await admin
			.getByTestId( 'qlc-gamification-level-points' )
			.fill( points );
		await admin.getByTestId( 'qlc-gamification-level-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Level saved.'
		);
		await expect( admin ).toHaveURL( /[?&]level=[0-9a-f]{24}\b/ );

		// The address opens the level again after a reload.
		await admin.reload();
		const description = admin.getByTestId(
			'qlc-gamification-level-description'
		);
		await expect(
			admin.getByTestId( 'qlc-gamification-level-name' )
		).toHaveValue( name );
		await description.fill( 'Reached by the end-to-end test' );
		await admin.getByTestId( 'qlc-gamification-level-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Level saved.'
		);
		await admin.getByTestId( 'qlc-gamification-levels-back' ).click();
		const row = admin.locator(
			`[data-testid="qlc-gamification-level"][data-name="${ name }"]`
		);
		await expect( row ).toContainText( 'Reached by the end-to-end test' );

		await row.getByRole( 'link' ).first().click();
		await admin.getByTestId( 'qlc-gamification-level-delete' ).click();
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Level deleted.'
		);
		await expect( row ).toHaveCount( 0 );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'adds and edits a quest', async () => {
		const recorded = record( admin );
		const title = `E2E quest ${ stamp }`;
		await openScreen(
			admin,
			section( 'quests' ),
			'qlc-gamification-quests'
		);
		await admin.getByTestId( 'qlc-gamification-quest-add' ).click();
		await admin.getByTestId( 'qlc-gamification-quest-title' ).fill( title );
		await admin.getByTestId( 'qlc-gamification-quest-action' ).click();
		await admin.getByRole( 'option', { name: 'Reply posted' } ).click();
		await admin.getByTestId( 'qlc-gamification-quest-target' ).fill( '3' );
		await admin.getByTestId( 'qlc-gamification-quest-coins' ).fill( '15' );
		await admin.getByTestId( 'qlc-gamification-quest-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Quest saved.'
		);
		await expect( admin ).toHaveURL( /[?&]quest=[0-9a-f]{24}\b/ );

		await admin.getByTestId( 'qlc-gamification-quest-target' ).fill( '4' );
		await admin.getByTestId( 'qlc-gamification-quest-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Quest saved.'
		);
		await admin.getByTestId( 'qlc-gamification-quests-back' ).click();
		const row = admin.locator(
			`[data-testid="qlc-gamification-quest"][data-title="${ title }"]`
		);
		await expect( row ).toContainText( '4 × Reply posted' );
		await expect( row ).toContainText( '15 coins' );

		const quests = await asAdmin( admin, 'GET', 'gamification/quests' );
		const stored = quests.body.find( ( quest ) => title === quest.title );
		expect( stored ).toMatchObject( {
			criteria: { actionType: 'REPLY_CREATED', targetCount: 4 },
			rewards: { coins: 15 },
		} );
		await row.getByRole( 'link' ).first().click();
		await admin.getByTestId( 'qlc-gamification-quest-delete' ).click();
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( row ).toHaveCount( 0 );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'adds a frame item with an uploaded image, changes it and deletes it after asking', async () => {
		const testInfo = test.info();
		const recorded = record( admin );
		const name = `E2E frame ${ stamp }`;
		await openScreen( admin, section( 'shop' ), 'qlc-gamification-shop' );
		await expect(
			admin.getByTestId( 'qlc-gamification-heading' )
		).toHaveText( 'Shop' );
		await admin.getByTestId( 'qlc-gamification-item-add' ).click();
		await expect( admin ).toHaveURL( /[?&]item=new\b/ );
		await admin.getByTestId( 'qlc-gamification-item-name' ).fill( name );
		await admin.getByTestId( 'qlc-gamification-item-price' ).fill( '15' );

		// Saving without the frame's image says what is missing.
		await admin.getByTestId( 'qlc-gamification-item-save' ).click();
		await expect(
			admin.getByTestId( 'qlc-gamification-item-image-field' )
		).toContainText( 'Upload an image.' );

		await admin
			.getByTestId( 'qlc-gamification-item-image-file' )
			.setInputFiles( {
				name: 'frame.png',
				mimeType: 'image/png',
				buffer: PNG,
			} );
		await expect(
			admin.getByTestId( 'qlc-gamification-item-image-preview' )
		).toHaveAttribute(
			'src',
			/\/quelora-comments\/gamification\/[0-9a-f]{32}\.png$/
		);
		await admin.getByTestId( 'qlc-gamification-item-shape' ).click();
		await admin.getByRole( 'option', { name: 'Square' } ).click();
		// The menu fades out; capture once it is gone.
		await expect( admin.getByRole( 'listbox' ) ).toHaveCount( 0 );
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-shop-editor.png' ),
			fullPage: true,
		} );
		await admin.getByTestId( 'qlc-gamification-item-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Item saved.'
		);
		await expect( admin ).toHaveURL( /[?&]item=[0-9a-f]{24}\b/ );

		const items = await asAdmin( admin, 'GET', 'gamification/shop/items' );
		const stored = items.body.find( ( item ) => name === item.name );
		expect( stored ).toMatchObject( {
			priceCoins: 15,
			type: 'PERMANENT',
			effectType: 'PROFILE_FRAME',
			category: 'COSMETIC',
			active: true,
			metadata: { shape: 'SQUARED' },
		} );
		expect( stored.metadata.assetUrl ).toMatch(
			/^\/gamification\/[0-9a-f]{32}\.png$/
		);

		// Taken off sale, it stays listed for the administrator.
		await admin.getByTestId( 'qlc-gamification-item-active' ).uncheck();
		await expect(
			admin.getByTestId( 'qlc-gamification-item-unsaved' )
		).not.toHaveText( '' );
		await admin.getByTestId( 'qlc-gamification-item-save' ).click();
		// The first save's toast may still show: the form is saved once nothing is left unsaved.
		await expect(
			admin.getByTestId( 'qlc-gamification-item-unsaved' )
		).toHaveText( '' );
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Item saved.'
		);
		await admin.getByTestId( 'qlc-gamification-shop-back' ).click();
		const row = admin.locator(
			`[data-testid="qlc-gamification-item"][data-name="${ name }"]`
		);
		await expect( row ).toContainText( 'Avatar frame' );
		await expect( row ).toContainText( 'Off' );
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-shop-list.png' ),
			fullPage: true,
		} );

		// The deletion removes the image file: every picture of it must have loaded before, or a request the busy
		// server answers after the deletion is a 404.
		const loaded = ( image ) =>
			expect
				.poll( () =>
					image.evaluate(
						( element ) =>
							element.complete && element.naturalWidth > 0
					)
				)
				.toBe( true );
		await loaded( row.locator( 'img' ).first() );
		await row.getByRole( 'link' ).first().click();
		await loaded(
			admin.getByTestId( 'qlc-gamification-item-image-preview' )
		);
		await admin.getByTestId( 'qlc-gamification-item-delete' ).click();
		await expect( admin.getByTestId( 'qlc-confirm' ) ).toContainText(
			name
		);
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Item deleted.'
		);
		await expect( row ).toHaveCount( 0 );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'asks before GIFs need the unlock, and saves the setting', async () => {
		const recorded = record( admin );
		await openScreen( admin, section( 'shop' ), 'qlc-gamification-shop' );
		const gif = admin.getByTestId( 'qlc-gamification-shop-gif' );
		await expect( gif ).not.toBeChecked();

		await gif.click();
		await expect( admin.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Make GIFs need the unlock?'
		);
		await admin.getByTestId( 'qlc-confirm-cancel' ).click();
		await expect( gif ).not.toBeChecked();

		await gif.click();
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( gif ).toBeChecked();
		const config = await asAdmin( admin, 'GET', 'gamification/config' );
		expect( config.body.effects ).toEqual( { gifRequiresItem: true } );

		// Turning it off asks nothing: it opens GIFs again.
		await gif.click();
		await expect( gif ).not.toBeChecked();
		await expect( admin.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'Changes saved.'
		);
		const after = await asAdmin( admin, 'GET', 'gamification/config' );
		expect( after.body.effects ).toEqual( { gifRequiresItem: false } );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'gives a level a frame image and removes it', async () => {
		const recorded = record( admin );
		const levels = await asAdmin( admin, 'GET', 'gamification/levels' );
		const level = levels.body[ 0 ];
		await openScreen(
			admin,
			section( 'levels', `&level=${ level._id }` ),
			'qlc-gamification-level-editor'
		);
		await admin
			.getByTestId( 'qlc-gamification-level-frame-file' )
			.setInputFiles( {
				name: 'level.png',
				mimeType: 'image/png',
				buffer: PNG,
			} );
		await expect(
			admin.getByTestId( 'qlc-gamification-level-frame-preview' )
		).toBeVisible();
		await admin.getByTestId( 'qlc-gamification-level-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Level saved.'
		);
		const framed = await asAdmin( admin, 'GET', 'gamification/levels' );
		expect(
			framed.body.find( ( item ) => level._id === item._id )
				.avatarFrameUrl
		).toMatch( /^\/gamification\/[0-9a-f]{32}\.png$/ );

		await admin
			.getByTestId( 'qlc-gamification-level-frame-remove' )
			.click();
		await admin.getByTestId( 'qlc-gamification-level-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'Level saved.'
		);
		const plain = await asAdmin( admin, 'GET', 'gamification/levels' );
		expect(
			plain.body.find( ( item ) => level._id === item._id )
				.avatarFrameUrl ?? null
		).toBeNull();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'adjusts a member’s coins, shown in their history, and moves them to a level', async ( {
		browser,
	} ) => {
		const recorded = record( admin );
		const login = `quelora-e2e-gamiadm-${ stamp }`;
		const post = newPost( `Quelora e2e gamification admin ${ stamp }` );
		postId = post.id;
		member = await newMember( browser, login );
		await comment( member, post.entity, 'A comment that earns' );
		// A name the search finds alone: a login is longer than a profile's name may be.
		const name = `Gami${ String( stamp ).slice( -8 ) }`;
		const prefix = wp( [ 'db', 'prefix' ] );
		sql(
			`UPDATE ${ prefix }quelora_profiles SET name = '${ name }' WHERE wp_user_id = ${ member.user.id }`
		);
		wp( [
			'cron',
			'event',
			'run',
			'quelora_comments_job_gamification-tick',
		] );
		runJobs();

		await openScreen(
			admin,
			section( 'members' ),
			'qlc-gamification-members'
		);
		await admin
			.getByTestId( 'qlc-gamification-member-search' )
			.fill( name );
		await admin.getByRole( 'option', { name } ).click();
		await expect( admin ).toHaveURL( /[?&]member=[0-9a-f]+/ );
		const status = admin.getByTestId( 'qlc-gamification-member-status' );
		await expect( status ).toBeVisible();
		const balance = admin.getByTestId( 'qlc-gamification-member-coins' );
		const before = Number(
			( await balance.textContent() ).replace( /\D/g, '' )
		);

		await admin
			.getByTestId( 'qlc-gamification-adjust-amount' )
			.fill( '25' );
		await admin
			.getByTestId( 'qlc-gamification-adjust-reason' )
			.fill( 'E2E thanks' );
		await admin.getByTestId( 'qlc-gamification-adjust-apply' ).click();
		await expect( admin.getByTestId( 'qlc-confirm' ) ).toContainText(
			name
		);
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Coins adjusted.'
		);
		await expect( balance ).toContainText( String( before + 25 ) );
		const first = admin
			.getByTestId( 'qlc-gamification-ledger-row' )
			.first();
		await expect( first ).toHaveAttribute( 'data-type', 'ADJUSTMENT' );
		await expect( first ).toContainText( 'E2E thanks' );
		await expect( first ).toContainText( 'Administrator' );
		await expect(
			first.getByTestId( 'qlc-gamification-ledger-coins' )
		).toContainText( '25' );

		// Moving to a level is recorded too.
		await admin.getByTestId( 'qlc-gamification-assign-level' ).click();
		const option = admin.getByRole( 'option' ).last();
		// "Oracle (6,000,000 XP)": the level's name, then what it needs.
		const level = ( await option.textContent() ).replace( / \(.*$/, '' );
		await option.click();
		await admin.getByTestId( 'qlc-gamification-assign-apply' ).click();
		await admin.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Member moved to the level.'
		);
		await expect(
			admin.getByTestId( 'qlc-gamification-member-level' )
		).toContainText( level );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'keeps the screens readable in dark mode', async () => {
		const recorded = record( admin );
		await openScreen( admin, section( 'overview' ), 'qlc-gamification' );
		await admin.getByTestId( 'qlc-theme-switch' ).check();
		try {
			for ( const name of [
				'overview',
				'members',
				'currency',
				'rules',
				'levels',
				'quests',
				'shop',
			] ) {
				await openScreen(
					admin,
					section( name ),
					'qlc-gamification-panel'
				);
				expect( await lowContrast( admin ), name ).toEqual( [] );
			}
			for ( const [ name, extra, testId ] of [
				[ 'list', '', 'qlc-gamification-shop' ],
				[ 'editor', '&item=new', 'qlc-gamification-item-editor' ],
			] ) {
				await openScreen( admin, section( 'shop', extra ), testId );
				expect( await lowContrast( admin ), name ).toEqual( [] );
				await admin.screenshot( {
					path: test
						.info()
						.outputPath( `admin-shop-${ name }-dark.png` ),
					fullPage: true,
				} );
			}
		} finally {
			await admin.getByTestId( 'qlc-theme-switch' ).uncheck();
		}
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'mirrors the screens right to left without breaking them', async ( {
		page,
	}, testInfo ) => {
		setLocale( 'he_IL' );
		const recorded = record( page );
		await logIn( page, 'admin-rtl' );
		for ( const name of [
			'overview',
			'members',
			'currency',
			'rules',
			'levels',
			'quests',
			'shop',
		] ) {
			await openScreen( page, section( name ), 'qlc-gamification-panel' );
			await expect( page.locator( ROOT ) ).toHaveAttribute(
				'dir',
				'rtl'
			);
			expect( await overflow( page ), name ).toEqual( {
				scrolls: false,
				outside: [],
			} );
		}
		await openScreen(
			page,
			section( 'levels', '&level=new' ),
			'qlc-gamification-level-editor'
		);
		await expect(
			page.getByTestId( 'qlc-gamification-levels-back' ).locator( 'svg' )
		).toHaveCSS( 'transform', 'matrix(-1, 0, 0, 1, 0, 0)' );
		for ( const [ name, extra, testId ] of [
			[ 'list', '', 'qlc-gamification-shop' ],
			[ 'editor', '&item=new', 'qlc-gamification-item-editor' ],
		] ) {
			await openScreen( page, section( 'shop', extra ), testId );
			expect( await overflow( page ), name ).toEqual( {
				scrolls: false,
				outside: [],
			} );
			await page.screenshot( {
				path: testInfo.outputPath( `admin-shop-${ name }-rtl.png` ),
				fullPage: true,
			} );
		}
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'opens with the keyboard and names every control', async () => {
		await openScreen( admin, section( 'rules' ), 'qlc-gamification-rules' );
		const nav = admin.getByTestId( 'qlc-gamification-tab-levels' );
		await nav.focus();
		await admin.keyboard.press( 'Enter' );
		await expect( admin ).toHaveURL( /[?&]section=levels\b/ );
		await expect(
			admin.getByTestId( 'qlc-gamification-heading' )
		).toHaveText( 'Levels' );
		const unnamedControls = () =>
			admin.evaluate( ( root ) => {
				const text = ( element ) =>
					( element?.textContent || '' ).trim();
				return [
					...document
						.querySelector( root )
						.querySelectorAll(
							'button, a, [role="button"], [role="combobox"], input:not([type="hidden"]):not([aria-hidden="true"])'
						),
				]
					.filter( ( element ) => {
						const box = element.getBoundingClientRect();
						return (
							box.width > 0 &&
							! element.getAttribute( 'aria-label' ) &&
							! element.labels?.length &&
							! text( element ) &&
							! element.getAttribute( 'title' ) &&
							! (
								element.getAttribute( 'aria-labelledby' ) || ''
							)
								.split( ' ' )
								.some( ( id ) =>
									text( document.getElementById( id ) )
								)
						);
					} )
					.map( ( element ) => element.outerHTML.slice( 0, 120 ) );
			}, ROOT );
		expect( await unnamedControls() ).toEqual( [] );

		// The shop's item form: every effect's fields are named too.
		await openScreen(
			admin,
			section( 'shop', '&item=new' ),
			'qlc-gamification-item-editor'
		);
		for ( const effect of [
			'Avatar frame',
			'Name color',
			'Longer comments',
		] ) {
			await admin.getByTestId( 'qlc-gamification-item-effect' ).focus();
			await admin.keyboard.press( 'Enter' );
			await admin.getByRole( 'option', { name: effect } ).click();
			expect( await unnamedControls(), effect ).toEqual( [] );
		}
	} );

	test( 'in cloud mode, says the cloud manages it and links its dashboard', async () => {
		const { users } = site();
		wp( [ 'option', 'update', 'quelora_e2e_cloud', '1' ] );
		try {
			wp( [
				'eval-file',
				'tests/e2e/site/cloud.php',
				'connect',
				users.admin.login,
			] );
			expect(
				wp( [
					'eval-file',
					'tests/e2e/site/cloud.php',
					'mode',
					'cloud',
				] )
			).toContain( 'Mode: cloud' );
			const recorded = record( admin );
			await openScreen(
				admin,
				'&tab=gamification',
				'qlc-gamification-cloud'
			);
			await expect(
				admin.getByTestId( 'qlc-gamification-cloud-link' )
			).toHaveAttribute(
				'href',
				/^https:\/\/cloud-dashboard\.example\.test\b/
			);
			await expect(
				admin.getByTestId( 'qlc-gamification-switch' )
			).toHaveCount( 0 );
			expect( recorded.errors ).toEqual( [] );
		} finally {
			wp( [ 'eval-file', 'tests/e2e/site/cloud.php', 'mode', 'local' ] );
			wp( [
				'eval-file',
				'tests/e2e/site/cloud.php',
				'disconnect',
				users.admin.login,
			] );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud' ] );
		}
	} );
} );
