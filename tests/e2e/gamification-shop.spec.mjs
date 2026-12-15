/**
 * The gamification shop on a real server (task 7.4, specs/gamification.md §5.6–§5.11, §8.3, §8.4, §9.4), with the
 * community widget's chunk:
 *
 * - a member opens the Shop tab of the Karma panel by keyboard, previews a frame on the avatar, buys it through the
 *   confirmation dialog, finds it in the Bag and equips it; the wallet, the panel's avatar and the thread show it (the
 *   comment's avatar wears the frame, squared as the item says);
 * - with `effects.gifRequiresItem` on, the GIF button is hidden and a comment with a GIF is refused until the member
 *   buys and equips the GIF unlock; the unlock is sold only while the switch is on;
 * - purchases sent at once, each in its own PHP process and database connection, wait for each other on the member's
 *   gamification row: the balance never goes below zero and a permanent item is owned once.
 *
 * Screenshots of the Shop and Bag tabs and of the dialog in light, dark and Hebrew (right to left) are saved in the
 * test's results, or in the folder named by `QUELORA_E2E_SHOTS`, for review.
 *
 * Turning gamification on is site-wide, so the tests run with the `@global-state` ones and turn it off again; the
 * items they created are deleted and the GIF settings restored.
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

/** The gamification settings option (autoloaded since 7.4). */
const CONFIG = 'quelora_gamification_config';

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
 * Sets `effects.gifRequiresItem`, as the Shop section's switch does.
 *
 * @param {boolean} required Whether GIFs need the unlock.
 */
function requireGifUnlock( required ) {
	wp( [
		'eval',
		`$config = get_option( '${ CONFIG }', array() );
		$config['effects'] = array( 'gifRequiresItem' => ${ required ? 'true' : 'false' } );
		update_option( '${ CONFIG }', $config, true );`,
	] );
}

/**
 * Stores a frame image in the extension's image folder, as an upload does, and answers its path: a gold ring drawn
 * with GD when the server has it, a one-pixel PNG otherwise.
 *
 * @return {string} The image's path (`/gamification/<file>.png`).
 */
function frameImage() {
	return wp( [
		'eval',
		`$file = wp_tempnam( 'quelora-frame' );
		if ( function_exists( 'imagecreatetruecolor' ) ) {
			$image = imagecreatetruecolor( 128, 128 );
			imagesavealpha( $image, true );
			imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
			$gold = imagecolorallocate( $image, 226, 168, 24 );
			for ( $size = 108; $size <= 126; $size++ ) {
				imagerectangle( $image, ( 128 - $size ) / 2, ( 128 - $size ) / 2, ( 128 + $size ) / 2 - 1, ( 128 + $size ) / 2 - 1, $gold );
			}
			imagepng( $image, $file );
		} else {
			file_put_contents( $file, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) );
		}
		$folder = new \\Quelora\\Comments\\Extensions\\Gamification\\Assets\\AssetFolder(
			static fn () => untrailingslashit( wp_upload_dir( null, false )['basedir'] ) . '/quelora-comments',
			false
		);
		echo $folder->store( array( 'tmp_name' => $file ) );
		unlink( $file );`,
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
 * Opens the Karma panel from the profile menu.
 *
 * @param {import('./lib/browser.mjs').Visitor} member The member.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function openPanel( member ) {
	const { page } = member;
	await member.ensureThread();
	await page.locator( '#ql-comments .profile-settings' ).click();
	await page
		.locator(
			'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
		)
		.click();
	const panel = page.locator( '#ql-gamification' );
	await expect( panel ).toHaveClass( /\bactive\b/ );
	await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
		'aria-busy',
		'false'
	);
	return panel;
}

/**
 * Sends the same request several times at once from the member's page; answers the statuses and bodies.
 *
 * @param {import('./lib/browser.mjs').Visitor} member The member.
 * @param {string}                              path   The route, after the API path.
 * @param {Object}                              body   The JSON body.
 * @param {number}                              times  How many requests.
 * @return {Promise<Array<{status: number, body: Object}>>} The answers.
 */
async function atOnce( member, path, body, times ) {
	const minted = await member.mint();
	return member.page.evaluate(
		( { url, token, clientId, json, count } ) =>
			Promise.all(
				Array.from( { length: count }, async () => {
					const response = await window.fetch( url, {
						method: 'POST',
						headers: {
							Authorization: `Bearer ${ token }`,
							'Content-Type': 'application/json',
							'X-Client-Id': clientId,
						},
						body: JSON.stringify( json ),
					} );
					return {
						status: response.status,
						body: await response.json(),
					};
				} )
			),
		{
			url: API_PATH + path,
			token: minted.data.token,
			clientId: wp( [ 'option', 'get', 'quelora_client_id' ] ),
			json: body,
			count: times,
		}
	);
}

test.describe( 'the gamification shop', GLOBAL_STATE, () => {
	/** @type {string} */
	let prefix;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {{id: number, entity: string, title: string}} */
	let post;
	/** @type {string} The member's profile id. */
	let profile;
	/** @type {string} The member's first comment. */
	let commentId;
	/** @type {Array<string>} Items the tests created. */
	const items = [];
	/** @type {Array<string>} Images the tests stored. */
	const images = [];
	/** @type {Object<string, string|null>} Options the GIF test changes, as they were. */
	const saved = {};

	/**
	 * Creates an item as the admin route stores it; answers its `_id`.
	 *
	 * @param {Object} fields The columns that differ from a 10-coin cosmetic permanent item.
	 * @return {string} The `_id`.
	 */
	function item( fields ) {
		const id = randomBytes( 12 ).toString( 'hex' );
		const row = {
			name: 'Item',
			priceCoins: 10,
			type: 'PERMANENT',
			effectType: 'PROFILE_FRAME',
			metadata: '{}',
			category: 'COSMETIC',
			active: 1,
			sort_order: -100 + items.length,
			...fields,
		};
		const columns = Object.keys( row );
		const values = columns.map( ( column ) =>
			'number' === typeof row[ column ]
				? String( row[ column ] )
				: `'${ String( row[ column ] ).replace( /'/g, "''" ) }'`
		);
		sql(
			`INSERT INTO ${ prefix }quelora_gamification_shop_items (_id, ${ columns.join(
				', '
			) }, created_at) VALUES ('${ id }', ${ values.join(
				', '
			) }, UTC_TIMESTAMP(3))`
		);
		items.push( id );
		return id;
	}

	/**
	 * Sets the member's coins.
	 *
	 * @param {number} coins The balance.
	 */
	function setBalance( coins ) {
		sql(
			`UPDATE ${ prefix }quelora_gamification_profiles SET walletBalance = ${ coins } WHERE profile_id = '${ profile }'`
		);
	}

	/**
	 * The member's coins.
	 *
	 * @return {number} The balance.
	 */
	function balance() {
		return Number(
			sql(
				`SELECT walletBalance FROM ${ prefix }quelora_gamification_profiles WHERE profile_id = '${ profile }'`
			)
		);
	}

	test.beforeAll( async ( { browser } ) => {
		switchGamification( true );
		prefix = wp( [ 'db', 'prefix' ] );
		for ( const option of [
			CONFIG,
			'quelora_settings',
			'quelora_post_config',
		] ) {
			try {
				saved[ option ] = wp( [
					'option',
					'get',
					option,
					'--format=json',
				] );
			} catch {
				saved[ option ] = null;
			}
		}
		const stamp = Date.now();
		post = newPost( `Quelora e2e gamification shop ${ stamp }` );
		member = await newMember( browser, `quelora-e2e-shop-${ stamp }` );
		member.post = {
			id: post.id,
			url: wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] ),
		};
		await member.openPost();
		await member.openThread();
		commentId = ( await member.send( 'A comment that earns coins' ) )._id;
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
	} );

	// The widget throws nothing while the member shops (see gamification-widget.spec.mjs).
	test.afterEach( async () => {
		expect( member.errors ).toEqual( [] );
	} );

	test.afterAll( async () => {
		if ( items.length ) {
			const list = items.map( ( id ) => `'${ id }'` ).join( ', ' );
			sql(
				`DELETE FROM ${ prefix }quelora_gamification_inventories WHERE item_id IN (${ list })`
			);
			sql(
				`DELETE FROM ${ prefix }quelora_gamification_shop_items WHERE _id IN (${ list })`
			);
		}
		if ( profile ) {
			sql(
				`UPDATE ${ prefix }quelora_gamification_profiles SET equippedFrame_assetUrl = NULL WHERE profile_id = '${ profile }'`
			);
		}
		for ( const path of images ) {
			wp( [
				'eval',
				`wp_delete_file( untrailingslashit( wp_upload_dir( null, false )['basedir'] ) . '/quelora-comments' . '${ path }' );`,
			] );
		}
		for ( const [ option, value ] of Object.entries( saved ) ) {
			if ( null === value ) {
				wp( [ 'option', 'delete', option ] );
			} else {
				wp( [ 'option', 'update', option, value, '--format=json' ] );
			}
		}
		switchGamification( false );
		await removeMember( member );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'a member buys a frame in the shop, equips it in the bag and wears it in the thread', async ( {}, testInfo ) => {
		const image = frameImage();
		images.push( image );
		const frame = item( {
			name: 'Gold <i>ring</i>',
			description: 'A square gold frame',
			priceCoins: 40,
			metadata: JSON.stringify( { assetUrl: image, shape: 'SQUARED' } ),
		} );
		const dear = item( {
			name: 'Diamond frame',
			priceCoins: 100000,
			metadata: JSON.stringify( { assetUrl: image, shape: 'CIRCULAR' } ),
		} );
		setBalance( 100 );
		const { page } = member;
		await page.reload();
		await member.openPost();
		const panel = await openPanel( member );

		// The Shop tab, by keyboard from the tab list.
		const status = panel.getByRole( 'tab', { name: 'Status' } );
		await status.focus();
		await page.keyboard.press( 'ArrowRight' );
		const shopTab = panel.getByRole( 'tab', { name: 'Shop' } );
		await expect( shopTab ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( shopTab ).toHaveAttribute( 'aria-selected', 'true' );
		const card = panel.locator(
			`.ql-gamification__item[data-item-id="${ frame }"]`
		);
		// The name is text, never markup (G27).
		await expect(
			card.locator( '.ql-gamification__item-name' )
		).toHaveText( 'Gold <i>ring</i>' );
		const unaffordable = panel.locator(
			`.ql-gamification__item[data-item-id="${ dear }"]`
		);
		await expect( unaffordable.locator( '[data-buy]' ) ).toBeDisabled();
		await expect(
			unaffordable.locator( '.ql-gamification__item-note' )
		).toBeVisible();

		// The preview puts the frame on the panel's avatar without buying it.
		const preview = card.getByRole( 'button', {
			name: 'Preview on avatar: Gold <i>ring</i>',
		} );
		await preview.click();
		await expect( preview ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect(
			panel.locator( '.ql-gamification__avatar-frame' )
		).toHaveAttribute(
			'style',
			new RegExp( image.replace( /\./g, '\\.' ) )
		);
		await theme( page, 'light' );
		await shot( panel, testInfo, 'shop-light.png' );
		await theme( page, 'dark' );
		await shot( panel, testInfo, 'shop-dark.png' );
		await theme( page, 'light' );

		// Buying asks first; Cancel has the focus, Buy sends one request.
		const buy = card.getByRole( 'button', {
			name: 'Buy Gold <i>ring</i>',
		} );
		await buy.click();
		const dialog = panel.getByRole( 'alertdialog', {
			name: 'Confirm Purchase',
		} );
		await expect( dialog ).toBeVisible();
		await expect(
			dialog.locator( '[data-confirm="cancel"]' )
		).toBeFocused();
		await shot( panel, testInfo, 'shop-confirm-light.png' );
		const [ bought ] = await Promise.all( [
			page.waitForResponse( ( response ) =>
				/\/gamification\/buy$/.test( response.url() )
			),
			dialog.locator( '[data-confirm="buy"]' ).click(),
		] );
		expect( bought.status() ).toBe( 200 );
		expect( await bought.json() ).toMatchObject( {
			success: true,
			balance: 60,
		} );
		await expect( dialog ).toBeHidden();
		await expect(
			card.locator( '.ql-gamification__item-state--owned' )
		).toBeVisible();
		await expect(
			panel.locator( '.ql-gamification__wallet' )
		).toHaveAttribute( 'data-balance', '60' );
		expect( balance() ).toBe( 60 );
		expect(
			member.requestsTo( API_PATH + 'gamification/buy', 'POST' )
		).toHaveLength( 1 );

		// The Bag: the frame, equipped from there; the panel reads the member's state again.
		await panel.getByRole( 'tab', { name: 'Bag' } ).click();
		const owned = panel.locator(
			`.ql-gamification__item[data-item-id="${ frame }"][data-inventory-id]`
		);
		await expect( owned ).toBeVisible();
		const meBefore = member.requestsTo(
			API_PATH + 'gamification/me'
		).length;
		const [ equipped ] = await Promise.all( [
			page.waitForResponse( ( response ) =>
				/\/gamification\/equip$/.test( response.url() )
			),
			owned.locator( '[data-equip][data-action="equip"]' ).click(),
		] );
		expect( equipped.status() ).toBe( 200 );
		await expect( owned ).toHaveClass( /ql-gamification__item--equipped/ );
		await expect(
			owned.locator( '.ql-gamification__item-state--equipped' )
		).toBeVisible();
		await expect
			.poll(
				() => member.requestsTo( API_PATH + 'gamification/me' ).length
			)
			.toBeGreaterThan( meBefore );
		await shot( panel, testInfo, 'bag-light.png' );
		await theme( page, 'dark' );
		await shot( panel, testInfo, 'bag-dark.png' );
		await theme( page, 'light' );
		const me = ( await asMember( member, 'GET', 'gamification/me' ) ).body;
		expect( me.activeEffects.PROFILE_FRAME ).toMatchObject( {
			assetUrl: image,
			shape: 'SQUARED',
		} );

		// The thread: the member's comment wears the frame, squared.
		await page.keyboard.press( 'Escape' );
		await page.reload();
		await member.openPost();
		await member.openThread();
		const avatarFrame = member
			.comment( commentId )
			.locator( '.ql-avatar__frame' )
			.first();
		await expect( avatarFrame ).toHaveClass( /\bsquared\b/ );
		await expect( avatarFrame ).toHaveAttribute(
			'style',
			new RegExp( image.replace( /\./g, '\\.' ) )
		);
		await shot( member.comment( commentId ), testInfo, 'thread-frame.png' );
		const thread = await asMember(
			member,
			'GET',
			`posts/${ post.entity }/thread`
		);
		const mine = thread.body.comments.list.find(
			( entry ) => entry._id === commentId
		);
		expect( mine.profile ).toMatchObject( {
			avatarFrameUrl: image,
			avatarFrameType: 'SQUARED',
		} );
		expect( member.foreignRequests() ).toEqual( [] );
	} );

	test( 'the shop reads right to left in Hebrew', async ( {}, testInfo ) => {
		const { page } = member;
		const language = sql(
			`SELECT COALESCE(settings_interface_defaultLanguage, 'NULL') FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
		);
		sql(
			`UPDATE ${ prefix }quelora_profiles SET settings_interface_defaultLanguage = 'he' WHERE wp_user_id = ${ member.user.id }`
		);
		await page.evaluate( () =>
			window.sessionStorage.removeItem( 'ql_profile' )
		);
		await member.context.addCookies( [
			{ name: 'quelora_e2e_locale', value: 'he_IL', url: member.origin },
		] );
		try {
			await page.reload();
			await member.openPost();
			const panel = await openPanel( member );
			await expect( panel ).toHaveCSS( 'direction', 'rtl' );
			await panel.locator( '[role="tab"][data-tab="shop"]' ).click();
			await expect(
				panel.locator( '.ql-gamification__item' ).first()
			).toBeVisible();
			await expect(
				panel.locator( '.ql-gamification' )
			).not.toContainText( /\{\{\w+\}\}/ );
			await shot( panel, testInfo, 'shop-rtl-he-light.png' );
			await theme( page, 'dark' );
			await shot( panel, testInfo, 'shop-rtl-he-dark.png' );
			await theme( page, 'light' );
			await page.keyboard.press( 'Escape' );
		} finally {
			await member.context.clearCookies( { name: 'quelora_e2e_locale' } );
			sql(
				`UPDATE ${ prefix }quelora_profiles SET settings_interface_defaultLanguage = ${
					'NULL' === language ? 'NULL' : `'${ language }'`
				} WHERE wp_user_id = ${ member.user.id }`
			);
			await page.evaluate( () =>
				window.sessionStorage.removeItem( 'ql_profile' )
			);
		}
	} );

	test( 'GIFs need the unlock while the site requires it', async () => {
		const gif = item( {
			name: 'GIF unlock',
			effectType: 'UNLOCK_MEDIA_GIF',
			category: 'UTILITY',
			priceCoins: 5,
			metadata: '{"value":true}',
		} );
		setBalance( 50 );
		wp( [
			'eval',
			`( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(
				new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),
				new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher( new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() )
			) )->save( array( 'giphy' => array( 'apiKey' => 'e2e-giphy-key', 'searchUrl' => '', 'trendingUrl' => '' ) ) );
			( new \\Quelora\\Comments\\Infrastructure\\Settings\\Post\\SitePostConfigStore(
				new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore()
			) )->save( array( 'comments' => array( 'allowGif' => true ) ) );`,
		] );
		const gifText = 'Look ![GIF](giphy|e2eGifId)';
		const path = `comments/${ post.entity }/comment`;
		const { page } = member;

		// Off: the unlock is not sold and GIFs follow the site's switch.
		requireGifUnlock( false );
		const before = ( await asMember( member, 'GET', 'config' ) ).body;
		expect( before.gamification ).toEqual( { gifRequiresItem: false } );
		const shop = ( await asMember( member, 'GET', 'gamification/shop' ) )
			.body;
		expect( shop.items.items.map( ( entry ) => entry._id ) ).not.toContain(
			gif
		);
		await page.reload();
		await member.openPost();
		await member.openThread();
		await expect(
			page.locator( '.ql-gif-picker-btn' ).first()
		).toBeVisible();

		// On: hidden and refused until the member equips the unlock.
		requireGifUnlock( true );
		const after = ( await asMember( member, 'GET', 'config' ) ).body;
		expect( after.gamification ).toEqual( { gifRequiresItem: true } );
		expect( after.configVersion ).not.toBe( before.configVersion );
		await page.reload();
		await member.openPost();
		await member.openThread();
		await expect(
			page.locator( '.ql-gif-picker-btn' ).first()
		).toBeHidden();
		const refused = await asMember( member, 'POST', path, {
			text: gifText,
		} );
		expect( [ refused.status, refused.body ] ).toEqual( [
			403,
			{ message: 'GIFs are locked' },
		] );

		const panel = await openPanel( member );
		await panel.locator( '[role="tab"][data-tab="shop"]' ).click();
		const card = panel.locator(
			`.ql-gamification__item[data-item-id="${ gif }"]`
		);
		await card.locator( '[data-buy]' ).click();
		await Promise.all( [
			page.waitForResponse( ( response ) =>
				/\/gamification\/buy$/.test( response.url() )
			),
			panel.locator( '[data-confirm="buy"]' ).click(),
		] );
		await panel.locator( '[role="tab"][data-tab="inventory"]' ).click();
		const owned = panel.locator(
			`.ql-gamification__item[data-item-id="${ gif }"][data-inventory-id]`
		);
		await Promise.all( [
			page.waitForResponse( ( response ) =>
				/\/gamification\/equip$/.test( response.url() )
			),
			owned.locator( '[data-equip][data-action="equip"]' ).click(),
		] );
		await expect( owned ).toHaveClass( /ql-gamification__item--equipped/ );
		await page.keyboard.press( 'Escape' );
		// The panel took the new effects: the GIF button is back without a reload.
		await expect(
			page.locator( '.ql-gif-picker-btn' ).first()
		).toBeVisible();
		const allowed = await asMember( member, 'POST', path, {
			text: gifText,
		} );
		expect( allowed.status ).toBe( 201 );
	} );

	test( 'purchases sent at once never take the balance below zero nor buy an item twice', async () => {
		const freeze = item( {
			name: 'Freeze',
			effectType: 'STREAK_FREEZE',
			type: 'CONSUMABLE',
			category: 'UTILITY',
			priceCoins: 30,
			metadata: '{"value":1}',
		} );
		setBalance( 100 );
		const ledgerBefore = Number(
			sql(
				`SELECT COUNT(*) FROM ${ prefix }quelora_gamification_ledgers WHERE profile_id = '${ profile }' AND reference_id = '${ freeze }'`
			)
		);

		const answers = await atOnce(
			member,
			'gamification/buy',
			{ itemId: freeze },
			6
		);

		const paid = answers.filter( ( answer ) => 200 === answer.status );
		expect( paid, JSON.stringify( answers ) ).toHaveLength( 3 );
		expect(
			answers
				.filter( ( answer ) => 200 !== answer.status )
				.map( ( answer ) => [ answer.status, answer.body ] )
		).toEqual(
			Array( 3 ).fill( [
				400,
				{
					success: false,
					message: 'Insufficient funds or profile not found',
				},
			] )
		);
		expect(
			paid
				.map( ( answer ) => answer.body.balance )
				.sort( ( a, b ) => b - a )
		).toEqual( [ 70, 40, 10 ] );
		expect( balance() ).toBe( 10 );
		expect(
			sql(
				`SELECT quantity FROM ${ prefix }quelora_gamification_inventories WHERE profile_id = '${ profile }' AND item_id = '${ freeze }'`
			)
		).toBe( '3' );
		expect(
			Number(
				sql(
					`SELECT COUNT(*) FROM ${ prefix }quelora_gamification_ledgers WHERE profile_id = '${ profile }' AND reference_id = '${ freeze }'`
				)
			)
		).toBe( ledgerBefore + 3 );

		// A permanent item: one purchase, one row, the others refused before any debit.
		const color = item( {
			name: 'Teal name',
			effectType: 'NICKNAME_COLOR',
			priceCoins: 5,
			metadata: '{"value":"#119988"}',
		} );
		setBalance( 100 );
		const once = await atOnce(
			member,
			'gamification/buy',
			{ itemId: color },
			4
		);
		expect(
			once.filter( ( answer ) => 200 === answer.status ),
			JSON.stringify( once )
		).toHaveLength( 1 );
		expect(
			once
				.filter( ( answer ) => 200 !== answer.status )
				.map( ( answer ) => answer.body.message )
		).toEqual( Array( 3 ).fill( 'You already own this item' ) );
		expect( balance() ).toBe( 95 );
		expect(
			sql(
				`SELECT COUNT(*) FROM ${ prefix }quelora_gamification_inventories WHERE profile_id = '${ profile }' AND item_id = '${ color }'`
			)
		).toBe( '1' );
	} );
} );
