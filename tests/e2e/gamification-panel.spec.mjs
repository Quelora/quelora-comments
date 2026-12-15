/**
 * The Karma panel as the cloud's side panel (task 7.4, D126): from the start side over a backdrop, opened by the
 * profile menu's "Karma" entry or by a swipe from the screen's edge while the comments drawer is on top, closed by
 * a swipe outward, Escape, its close button or a click on the backdrop; mirrored in Hebrew; a labelled modal dialog
 * that keeps the focus inside and gives it back. The swipes run with touch emulation on a phone-sized screen and
 * must leave the comments drawer where it is.
 */
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { test, expect } from '@playwright/test';
import { Visitor } from './lib/browser.mjs';
import { newMember, newPost, removeMember, sql } from './lib/moderation.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** A phone: the comments drawer is a bottom sheet and the panel answers touch. */
const PHONE = {
	viewport: { width: 390, height: 844 },
	hasTouch: true,
	isMobile: true,
};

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
 * Saves a screenshot of the page for review.
 *
 * @param {import('@playwright/test').Page}     page     The page.
 * @param {import('@playwright/test').TestInfo} testInfo The test.
 * @param {string}                              name     The file's name.
 */
async function shot( page, testInfo, name ) {
	const folder = process.env.QUELORA_E2E_SHOTS;
	if ( folder ) {
		mkdirSync( folder, { recursive: true } );
	}
	await page.screenshot( {
		path: folder ? join( folder, name ) : testInfo.outputPath( name ),
		animations: 'disabled',
	} );
}

/**
 * A member of the test's own on a phone, logged in.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string}                             login   Their login.
 * @param {{id: number, url: string}}          post    The post they read.
 * @return {Promise<Visitor>} Their browser.
 */
async function phoneMember( browser, login, post ) {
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
	const context = await browser.newContext( PHONE );
	const visitor = new Visitor( context, await context.newPage(), {
		id,
		login,
	} );
	visitor.post = post;
	await visitor.logIn();
	return visitor;
}

/**
 * A one-finger swipe, sent as the browser's own touch events.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{x: number, y: number}}          from Where the finger lands.
 * @param {{x: number, y: number}}          to   Where it lifts.
 */
async function swipe( page, from, to ) {
	const cdp = await page.context().newCDPSession( page );
	const steps = 12;
	await cdp.send( 'Input.dispatchTouchEvent', {
		type: 'touchStart',
		touchPoints: [ from ],
	} );
	for ( let step = 1; step <= steps; step++ ) {
		await cdp.send( 'Input.dispatchTouchEvent', {
			type: 'touchMove',
			touchPoints: [
				{
					x: from.x + ( ( to.x - from.x ) * step ) / steps,
					y: from.y + ( ( to.y - from.y ) * step ) / steps,
				},
			],
		} );
	}
	await cdp.send( 'Input.dispatchTouchEvent', {
		type: 'touchEnd',
		touchPoints: [],
	} );
	await cdp.detach();
}

/**
 * The panel's box once it has slid in against its side of the screen.
 *
 * @param {import('@playwright/test').Locator} panel         The panel.
 * @param {boolean}                            rtl           Whether it sits on the right.
 * @param {number}                             viewportWidth The screen's width.
 * @return {Promise<{x: number, width: number}>} Its box.
 */
async function openBox( panel, rtl, viewportWidth ) {
	await expect
		.poll( async () => {
			const box = await panel.boundingBox();
			if ( ! box ) {
				return null;
			}
			return Math.round(
				rtl ? viewportWidth - ( box.x + box.width ) : box.x
			);
		} )
		.toBe( 0 );
	return panel.boundingBox();
}

test.describe( 'the Karma side panel', GLOBAL_STATE, () => {
	/** @type {{id: number, url: string}} */
	let post;
	/** @type {Visitor[]} */
	const members = [];

	test.beforeAll( async () => {
		switchGamification( true );
		const created = newPost( `Quelora e2e karma panel ${ Date.now() }` );
		post = {
			id: created.id,
			url: wp( [ 'eval', `echo get_permalink( ${ created.id } );` ] ),
		};
	} );

	// The widget throws nothing while the panel slides (see gamification-widget.spec.mjs).
	test.afterEach( async () => {
		for ( const member of members ) {
			expect( member.errors ).toEqual( [] );
		}
	} );

	test.afterAll( async () => {
		switchGamification( false );
		for ( const member of members ) {
			await removeMember( member );
		}
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'on a wide screen the menu entry opens a labelled modal panel on the left that closes and gives the focus back', async ( {
		browser,
	} ) => {
		const member = await newMember(
			browser,
			`quelora-e2e-kpd-${ Date.now() }`
		);
		members.push( member );
		member.post = post;
		const { page } = member;
		await member.openPost();
		await member.ensureThread();
		const avatar = page.locator( '#ql-comments .profile-settings' );
		const panel = page.locator( '#ql-gamification' );
		// Closed: never built yet, or built and not active.
		const closed = page.locator(
			'body:not(:has(#ql-gamification.active))'
		);
		const open = async () => {
			await avatar.focus();
			await page.keyboard.press( 'Enter' );
			// The menu's first entry takes the focus ("My profile"); "Karma" follows it.
			await expect(
				page.locator(
					'#ql-comments .ql-profile-dropup__item[data-action="view-profile"]'
				)
			).toBeFocused();
			await page.keyboard.press( 'Tab' );
			await expect(
				page.locator(
					'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
				)
			).toBeFocused();
			await page.keyboard.press( 'Enter' );
			await expect( panel ).toHaveClass( /\bactive\b/ );
			await expect( panel.locator( '.ql-gamification' ) ).toBeFocused();
		};

		await open();
		await expect(
			page.getByRole( 'dialog', { name: 'Karma' } )
		).toBeVisible();
		await expect( panel ).toHaveAttribute( 'aria-modal', 'true' );
		const box = await openBox( panel, false, 1280 );
		expect( box.width ).toBeLessThanOrEqual( 480 );

		// Tab stays inside: from the last control back to the first, the close button of the header.
		const close = panel.getByRole( 'button', { name: 'Close' } );
		await page.keyboard.press( 'Shift+Tab' );
		await page.keyboard.press( 'Tab' );
		await expect( close ).toBeFocused();
		await page.keyboard.press( 'Shift+Tab' );
		expect(
			await panel.evaluate( ( root ) =>
				root.contains( root.ownerDocument.activeElement )
			)
		).toBe( true );

		// The close button, by keyboard: closed, and the focus is back on the avatar that opened it.
		await close.focus();
		await page.keyboard.press( 'Enter' );
		await expect( closed ).toHaveCount( 1 );
		await expect( avatar ).toBeFocused();
		await expect( panel ).toBeHidden();

		// A click on the backdrop closes it.
		await open();
		await page.mouse.click( 1000, 450 );
		await expect( closed ).toHaveCount( 1 );

		// Escape closes it; the comments drawer stays open.
		await open();
		await page.keyboard.press( 'Escape' );
		await expect( closed ).toHaveCount( 1 );
		await expect( avatar ).toBeFocused();
		await expect( page.locator( '#ql-comments' ) ).toHaveClass(
			/\bactive\b/
		);
	} );

	test( 'on a phone a swipe from the left edge opens it and a swipe back closes it, without moving the comments drawer', async ( {
		browser,
	}, testInfo ) => {
		const member = await phoneMember(
			browser,
			`quelora-e2e-kpm-${ Date.now() }`,
			post
		);
		members.push( member );
		const { page } = member;
		await member.openPost();
		await member.ensureThread();
		const comments = page.locator( '#ql-comments' );
		const panel = page.locator( '#ql-gamification' );
		// Closed: never built yet, or built and not active.
		const closed = page.locator(
			'body:not(:has(#ql-gamification.active))'
		);
		await expect( comments ).toHaveClass( /\bactive\b/ );
		const y = 500;

		// Not from the edge, and not across: nothing opens.
		await swipe( page, { x: 120, y }, { x: 360, y } );
		await swipe( page, { x: 4, y }, { x: 10, y: y - 300 } );
		await expect( closed ).toHaveCount( 1 );
		await expect( comments ).toHaveClass( /\bactive\b/ );

		// From the left edge: it opens, narrower than the screen, over the comments drawer that stays open.
		await swipe( page, { x: 4, y }, { x: 300, y } );
		await expect( panel ).toHaveClass( /\bactive\b/ );
		await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
			'aria-busy',
			'false'
		);
		const box = await openBox( panel, false, PHONE.viewport.width );
		expect( box.width ).toBeLessThan( PHONE.viewport.width );
		await expect( comments ).toHaveClass( /\bactive\b/ );
		await shot( page, testInfo, 'karma-panel-phone.png' );

		// A short swipe back leaves it open; a long one closes it.
		await swipe( page, { x: 250, y }, { x: 220, y } );
		await expect( panel ).toHaveClass( /\bactive\b/ );
		await swipe( page, { x: 250, y }, { x: 20, y } );
		await expect( closed ).toHaveCount( 1 );
		await expect( comments ).toHaveClass( /\bactive\b/ );

		// The menu entry opens it too, and the close button and the backdrop close it.
		const entry = async () => {
			await page.locator( '#ql-comments .profile-settings' ).tap();
			await page
				.locator(
					'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
				)
				.tap();
			await expect( panel ).toHaveClass( /\bactive\b/ );
		};
		await entry();
		await panel.getByRole( 'button', { name: 'Close' } ).tap();
		await expect( closed ).toHaveCount( 1 );
		await entry();
		await page.touchscreen.tap( 375, 300 );
		await expect( closed ).toHaveCount( 1 );

		// Less motion: no slide.
		await page.emulateMedia( { reducedMotion: 'reduce' } );
		expect(
			await panel.evaluate(
				( root ) =>
					root.ownerDocument.defaultView.getComputedStyle( root )
						.transitionDuration
			)
		).toMatch( /^0s(, 0s)*$/ );
	} );

	test( 'in Hebrew it sits on the right and the swipe comes from the right edge', async ( {
		browser,
	}, testInfo ) => {
		const member = await phoneMember(
			browser,
			`quelora-e2e-kph-${ Date.now() }`,
			post
		);
		members.push( member );
		const { page } = member;
		const prefix = wp( [ 'db', 'prefix' ] );
		sql(
			`UPDATE ${ prefix }quelora_profiles SET settings_interface_defaultLanguage = 'he' WHERE wp_user_id = ${ member.user.id }`
		);
		await member.context.addCookies( [
			{ name: 'quelora_e2e_locale', value: 'he_IL', url: member.origin },
		] );
		await page.goto( post.url );
		await member.openPost();
		await expect( page.locator( '#ql-theme-root' ) ).toHaveAttribute(
			'dir',
			'rtl'
		);
		await member.ensureThread();
		const panel = page.locator( '#ql-gamification' );
		// Closed: never built yet, or built and not active.
		const closed = page.locator(
			'body:not(:has(#ql-gamification.active))'
		);
		const width = PHONE.viewport.width;
		const y = 500;

		// The left edge does nothing here.
		await swipe( page, { x: 4, y }, { x: 300, y } );
		await expect( closed ).toHaveCount( 1 );

		await swipe( page, { x: width - 4, y }, { x: 90, y } );
		await expect( panel ).toHaveClass( /\bactive\b/ );
		await expect( panel ).toHaveCSS( 'direction', 'rtl' );
		const box = await openBox( panel, true, width );
		expect( box.width ).toBeLessThan( width );
		await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
			'aria-busy',
			'false'
		);
		await shot( page, testInfo, 'karma-panel-phone-rtl.png' );

		await swipe( page, { x: 150, y }, { x: width - 10, y } );
		await expect( closed ).toHaveCount( 1 );
		await expect( page.locator( '#ql-comments' ) ).toHaveClass(
			/\bactive\b/
		);
	} );
} );
