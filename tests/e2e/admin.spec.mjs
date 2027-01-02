/**
 * The admin app in wp-admin (stage 3): it loads without errors or requests to other hosts, its styles stay inside
 * its root element and wp-admin's stay out, its accent follows the user's admin color scheme (D79), its popups open
 * inside the root and above the admin bar, it speaks the user's language, and it shows each user the sections their capabilities allow, with URLs that survive a
 * reload and the browser's back and forward (specs/admin-ui-porting.md T1–T3, T5).
 *
 * The component checks use the kitchen sink of the admin app (`tab=components`), there because the tests site runs
 * with WP_DEBUG.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, KITCHEN_SINK, logIn, record, ROOT } from './lib/admin.mjs';
import { site, wp } from './lib/site.mjs';

/**
 * Computed styles of an element.
 *
 * @param {import('@playwright/test').Page} page       The page.
 * @param {string}                          selector   The element.
 * @param {string[]}                        properties CSS properties.
 * @return {Promise<Object>} Property → value.
 */
function stylesOf( page, selector, properties ) {
	return page.evaluate(
		( [ sel, props ] ) => {
			const style = window.getComputedStyle(
				document.querySelector( sel )
			);
			return Object.fromEntries(
				props.map( ( prop ) => [
					prop,
					style.getPropertyValue( prop ),
				] )
			);
		},
		[ selector, properties ]
	);
}

/**
 * Popups (dialogs, menus, popovers, poppers, tooltips) rendered outside the app's root element.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<number>} How many.
 */
function popupsOutsideRoot( page ) {
	return page.evaluate(
		( root ) =>
			[
				...document.querySelectorAll(
					'.MuiModal-root, .MuiPopover-root, .MuiPopper-root, [role="tooltip"], [role="dialog"]'
				),
			].filter( ( element ) => ! element.closest( root ) ).length,
		ROOT
	);
}

/**
 * Sets the WordPress language of a test user.
 *
 * @param {string} key    The user's key in the prepared site.
 * @param {string} locale A WordPress locale, or an empty string for the site's.
 */
function setUserLocale( key, locale ) {
	wp( [
		'user',
		'meta',
		'update',
		site().users[ key ].login,
		'locale',
		locale,
	] );
}

/** The administrator whose language and color scheme the tests change: one of their own (tests/e2e/site/setup.php). */
const PREFS = 'admin-prefs';

test.describe( 'admin app', () => {
	test.afterAll( () => setUserLocale( PREFS, '' ) );

	test( 'loads with the user and nothing from other hosts @kitchen-sink', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( APP_PATH );

		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		await page.goto( KITCHEN_SINK );
		await expect( page.getByTestId( 'qlc-kitchen-sink' ) ).toBeVisible();
		// Admin notices go after the static header, outside the element React manages.
		await expect(
			page.locator( '.wrap > hr.wp-header-end + ' + ROOT )
		).toHaveCount( 1 );
		expect( recorded.errors ).toEqual( [] );
		const origin = new URL( page.url() ).origin;
		expect(
			recorded.requests.filter(
				( url ) =>
					! /^(data|blob):/.test( url ) &&
					new URL( url ).origin !== origin
			)
		).toEqual( [] );
		expect(
			recorded.requests.filter( ( url ) =>
				/\/build\/locale-/.test( url )
			)
		).toEqual( [] );
	} );

	test( 'keeps its styles in and wp-admin styles out @kitchen-sink', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		const outside = [
			'font-family',
			'font-size',
			'color',
			'background-color',
			'line-height',
			'margin',
		];
		await page.goto( '/wp-admin/options-general.php' );
		const coreBody = await stylesOf( page, 'body', outside );
		const coreMenu = await stylesOf( page, '#adminmenu', outside );
		await expect(
			page.locator( 'link#quelora-comments-admin-css' )
		).toHaveCount( 0 );

		await page.goto( KITCHEN_SINK );
		await expect( page.getByTestId( 'qlc-kitchen-sink' ) ).toBeVisible();
		expect( await stylesOf( page, 'body', outside ) ).toEqual( coreBody );
		expect( await stylesOf( page, '#adminmenu', outside ) ).toEqual(
			coreMenu
		);

		// forms.css gives text inputs a 40 px minimum height, a border and a focus ring; the outlined input draws
		// its own border and ring (the notched outline) and gets its 40 px from the app's theme, the height of
		// WordPress's default controls (20 px of text and 10 px of padding above and below), not from forms.css.
		const input = page.getByTestId( 'qlc-text-field' ).locator( 'input' );
		await input.focus();
		const field = await input.evaluate( ( element ) => {
			const style = window.getComputedStyle( element );
			return {
				boxShadow: style.boxShadow,
				borderTopWidth: style.borderTopWidth,
				minHeight: style.minHeight,
				height: element.getBoundingClientRect().height,
			};
		} );
		expect( field ).toEqual( {
			boxShadow: 'none',
			borderTopWidth: '0px',
			minHeight: '0px',
			height: 40,
		} );
	} );

	test( "paints its primary buttons in the user's admin color scheme @kitchen-sink", async ( {
		page,
	} ) => {
		const login = site().users[ PREFS ].login;
		let original = '';
		try {
			original = wp( [ 'user', 'meta', 'get', login, 'admin_color' ] );
		} catch {
			// No scheme saved: WordPress's default.
		}
		// The scheme's color as core paints it: its CSS variable (WordPress 7.1), or a primary button (6.x).
		const coreColor = () =>
			page.evaluate( () => {
				const probe = document.createElement( 'button' );
				probe.className = 'button button-primary';
				document.body.appendChild( probe );
				const button = window.getComputedStyle( probe ).backgroundColor;
				probe.remove();
				const variable = window
					.getComputedStyle( document.body )
					.getPropertyValue( '--wp-admin-theme-color' )
					.trim();
				if ( ! variable ) {
					return button;
				}
				const swatch = document.createElement( 'span' );
				swatch.style.color = variable;
				document.body.appendChild( swatch );
				const color = window.getComputedStyle( swatch ).color;
				swatch.remove();
				return color;
			} );
		const appColor = () =>
			page
				.getByTestId( 'qlc-open-dialog' )
				.evaluate(
					( element ) =>
						window.getComputedStyle( element ).backgroundColor
				);

		await logIn( page, PREFS );
		const colors = [];
		try {
			for ( const scheme of [ 'modern', 'ocean' ] ) {
				wp( [
					'user',
					'meta',
					'update',
					login,
					'admin_color',
					scheme,
				] );
				await page.goto( KITCHEN_SINK );
				await expect(
					page.getByTestId( 'qlc-kitchen-sink' )
				).toBeVisible();
				const color = await appColor();
				expect( color ).toBe( await coreColor() );
				colors.push( color );
			}
		} finally {
			if ( original ) {
				wp( [
					'user',
					'meta',
					'update',
					login,
					'admin_color',
					original,
				] );
			} else {
				wp( [ 'user', 'meta', 'delete', login, 'admin_color' ] );
			}
		}
		expect( colors[ 0 ] ).not.toBe( colors[ 1 ] );
	} );

	test( 'opens popups inside its root and above the admin bar @kitchen-sink', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await page.goto( KITCHEN_SINK );
		// Popups are looked for inside the root (wp-admin's admin bar has menus of its own), and counted outside it.
		const app = page.locator( ROOT );

		await page.getByTestId( 'qlc-open-menu' ).click();
		await expect( app.getByRole( 'menu' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );
		await page.keyboard.press( 'Escape' );

		await page.getByTestId( 'qlc-select' ).click();
		await expect( app.getByRole( 'listbox' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );
		await page.keyboard.press( 'Escape' );

		await page.getByTestId( 'qlc-tooltip-target' ).hover();
		await expect( app.getByRole( 'tooltip' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );

		await page.getByTestId( 'qlc-autocomplete' ).locator( 'input' ).click();
		await expect( app.getByRole( 'listbox' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );
		await page.keyboard.press( 'Escape' );

		// The first date picker is the original sample; the common components sample adds two more.
		await page
			.getByRole( 'button', { name: /choose date/i } )
			.first()
			.click();
		await expect( app.getByRole( 'dialog' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );
		await page.keyboard.press( 'Escape' );

		await page.getByTestId( 'qlc-open-snackbar' ).click();
		await expect( app.getByRole( 'alert' ).last() ).toBeVisible();

		await page.getByTestId( 'qlc-open-dialog' ).click();
		await expect( app.getByRole( 'dialog' ) ).toBeVisible();
		expect( await popupsOutsideRoot( page ) ).toBe( 0 );
		// The dialog's backdrop covers the admin bar.
		const onAdminBar = await page.evaluate( () => {
			const bar = document
				.getElementById( 'wpadminbar' )
				.getBoundingClientRect();
			return (
				document
					.elementFromPoint(
						bar.left + 200,
						bar.top + bar.height / 2
					)
					.closest( '.MuiDialog-root' ) !== null
			);
		} );
		expect( onAdminBar ).toBe( true );
	} );

	test( 'darkens its own page in dark mode and no other @kitchen-sink', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await page.goto( KITCHEN_SINK );
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'light'
		);
		const light = await stylesOf( page, 'body', [ 'background-color' ] );
		expect(
			await page.getByTestId( 'qlc-dark-mode' ).count(),
			'the kitchen sink has no second dark-mode switch'
		).toBe( 0 );

		await page.getByTestId( 'qlc-theme-switch' ).check();
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'dark'
		);
		expect(
			await stylesOf( page, 'body', [ 'background-color' ] )
		).toEqual( { 'background-color': 'rgb(30, 30, 30)' } );
		expect( await stylesOf( page, '.wrap > h1', [ 'color' ] ) ).toEqual( {
			color: 'rgb(240, 240, 240)',
		} );

		// The head script marks the page before the app starts, so a reload does not flash the light page.
		await page.reload( { waitUntil: 'commit' } );
		await page.waitForSelector( 'body' );
		expect(
			await page.evaluate( () =>
				document.documentElement.classList.contains(
					'quelora-comments-dark'
				)
			)
		).toBe( true );
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'dark'
		);

		await page.goto( '/wp-admin/options-general.php' );
		expect(
			await stylesOf( page, 'body', [ 'background-color' ] )
		).toEqual( light );

		await page.goto( KITCHEN_SINK );
		await page.getByTestId( 'qlc-theme-switch' ).uncheck();
		expect(
			await stylesOf( page, 'body', [ 'background-color' ] )
		).toEqual( light );
	} );

	for ( const [ locale, language, posts, rtl ] of [
		[ 'es_ES', 'es', 'Publicaciones', false ],
		[ 'pt_BR', 'pt', 'Publicações', false ],
		[ 'he_IL', 'he', 'פוסטים', true ],
	] ) {
		test( `speaks ${ locale } @kitchen-sink`, async ( { page } ) => {
			setUserLocale( PREFS, locale );
			const recorded = record( page );
			await logIn( page, PREFS );
			await page.goto( KITCHEN_SINK );

			await expect( page.getByTestId( 'qlc-tab-posts' ) ).toHaveText(
				posts
			);
			await expect(
				page.getByTestId( 'qlc-kitchen-sink' )
			).toBeVisible();
			await expect( page.locator( ROOT ) ).toHaveAttribute(
				'dir',
				rtl ? 'rtl' : 'ltr'
			);
			// MUI is mirrored too: the outlined field's label sits on the right in a right-to-left language.
			const label = await stylesOf(
				page,
				'[data-testid="qlc-text-field"] label',
				[ 'left', 'right' ]
			);
			expect( label[ rtl ? 'right' : 'left' ] ).toBe( '0px' );
			expect(
				recorded.requests
					.filter( ( url ) =>
						// The catalog is its own build of the app (build/catalog/).
						/\/build\/(catalog\/)?locale-/.test( url )
					)
					.map( ( url ) =>
						new URL( url ).pathname.split( '/' ).pop()
					)
			).toEqual( [ `locale-${ language }-index-js.js` ] );
			expect( recorded.errors ).toEqual( [] );
		} );
	}
	test( 'shows a moderator the moderation and analytics sections only', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'moderator' );
		await page.goto( APP_PATH );

		expect( await submenuLabels( page ) ).toEqual( [ 'Comments' ] );
		await expect( page.getByTestId( 'qlc-status-link' ) ).toHaveCount( 0 );
		expect( await tabSlugs( page ) ).toEqual( [
			'dashboard',
			'posts',
			'reports',
			'users',
			'trash',
			'analytics',
		] );
		for ( const tab of [
			'settings',
			'cloud',
			'jobs',
			'usage',
			'setup',
			'components',
		] ) {
			await page.goto( `${ APP_PATH }&tab=${ tab }` );
			// The release zip has no component catalog (tests/release/run.sh): there its URL shows the default
			// section, as any unknown section does.
			await expect(
				page.getByTestId(
					tab === 'components' && process.env.QUELORA_E2E_RELEASE
						? 'qlc-dashboard'
						: 'qlc-not-allowed'
				)
			).toBeVisible();
		}
		expect( recorded.errors ).toEqual( [] );

		// WordPress refuses the Status page itself (a 403 document).
		await page.goto( '/wp-admin/admin.php?page=quelora-comments-status' );
		await expect( page.locator( 'body' ) ).toContainText(
			'Sorry, you are not allowed to access this page.'
		);
	} );

	test( 'shows an administrator every section', async ( { page } ) => {
		await logIn( page, 'admin' );
		await page.goto( APP_PATH );

		expect( await submenuLabels( page ) ).toEqual( [ 'Comments' ] );
		expect( await tabSlugs( page ) ).toEqual( [
			'dashboard',
			'posts',
			'reports',
			'users',
			'trash',
			'analytics',
			'settings',
			'cloud',
			'jobs',
			'usage',
			'gamification',
		] );
		// The component catalog has no tab either; on a site with WP_DEBUG it opens from its URL. The release zip does
		// not ship it (tests/release/run.sh): there its URL shows the default section.
		await page.goto( KITCHEN_SINK );
		const sink = page.getByTestId( 'qlc-kitchen-sink' );
		await ( process.env.QUELORA_E2E_RELEASE
			? expect( sink ).toHaveCount( 0 )
			: expect( sink ).toBeVisible() );
		// The setup wizard has no tab; on a site that is set up it opens from its URL, under the tab bar.
		await page.goto( `${ APP_PATH }&tab=setup` );
		await expect( page.getByTestId( 'qlc-setup-wizard' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeVisible();
		await page.getByTestId( 'qlc-status-link' ).click();
		await expect( page.locator( '.wrap h1' ) ).toHaveText(
			'Quelora status'
		);
		// The Status page is no entry of the menu, which stays open at "Comments"; its title links back to the app.
		expect( await submenuLabels( page ) ).toEqual( [ 'Comments' ] );
		expect( await currentSubmenu( page ) ).toEqual( [ 'Comments' ] );
		await page.locator( '.wrap .page-title-action' ).click();
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
	} );

	test( 'says that WordPress keeps comments closed and where to open them', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( APP_PATH );
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		const alert = page.getByTestId( 'qlc-comments-closed' );
		await expect( alert ).toHaveCount( 0 );

		// The state comes with the page (ClosedCommentsTest covers how it is read); closing the comments of the whole
		// site would disturb the other tests.
		await page.addInitScript( () => {
			let data;
			Object.defineProperty( window, 'QueloraCommentsAdmin', {
				get: () => data,
				set: ( value ) => {
					data = {
						...value,
						commentsClosed: {
							newPosts: true,
							published: true,
							settingsUrl: '/wp-admin/options-discussion.php',
							postsUrl: '/wp-admin/edit.php',
						},
					};
				},
			} );
		} );
		await page.goto( `${ APP_PATH }&tab=settings` );
		await expect( alert ).toContainText(
			'Comments are closed in WordPress'
		);
		await page.goto( APP_PATH );
		await expect( alert ).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-comments-closed-settings' )
		).toHaveAttribute( 'href', '/wp-admin/options-discussion.php' );
		await page.getByTestId( 'qlc-comments-closed-posts' ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/edit\.php$/ );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'keeps the section in the URL, the history and the menu', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=reports` );
		await page.reload();

		await expect( page.getByTestId( 'qlc-reports' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-reports' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		expect( await currentSubmenu( page ) ).toEqual( [ 'Comments' ] );

		// A marker on the window survives navigation without a reload only.
		await page.evaluate( () => ( window.qlcSamePage = true ) );
		await page.getByTestId( 'qlc-tab-users' ).click();
		await expect( page.getByTestId( 'qlc-users' ) ).toBeVisible();
		expect( new URL( page.url() ).searchParams.get( 'tab' ) ).toBe(
			'users'
		);
		expect( await currentSubmenu( page ) ).toEqual( [ 'Comments' ] );

		await page.getByTestId( 'qlc-tab-dashboard' ).click();
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		expect( new URL( page.url() ).search ).toBe( '?page=quelora-comments' );
		expect( await currentSubmenu( page ) ).toEqual( [ 'Comments' ] );

		await page.goBack();
		await expect( page.getByTestId( 'qlc-users' ) ).toBeVisible();
		await page.goBack();
		await expect( page.getByTestId( 'qlc-reports' ) ).toBeVisible();
		expect( await currentSubmenu( page ) ).toEqual( [ 'Comments' ] );
		await page.goForward();
		await expect( page.getByTestId( 'qlc-users' ) ).toBeVisible();
		expect( await page.evaluate( () => window.qlcSamePage ) ).toBe( true );

		// The tabs are links: opened in a new browser tab, they load the section's URL.
		await expect( page.getByTestId( 'qlc-tab-analytics' ) ).toHaveAttribute(
			'href',
			/[?&]page=quelora-comments&tab=analytics$/
		);
		expect( recorded.errors ).toEqual( [] );
	} );
} );

/**
 * Labels of the Quelora submenu entries.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} The labels, in order.
 */
function submenuLabels( page ) {
	return page
		.locator( '#toplevel_page_quelora-comments .wp-submenu li a' )
		.allInnerTexts();
}

/**
 * Labels of the highlighted Quelora submenu entries.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} The labels.
 */
function currentSubmenu( page ) {
	return page
		.locator( '#toplevel_page_quelora-comments .wp-submenu li.current a' )
		.allInnerTexts();
}

/**
 * Slugs of the app's tab bar.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} The slugs, in order.
 */
async function tabSlugs( page ) {
	const tabs = page.locator( `${ ROOT } [role="tab"]` );
	await expect( tabs.first() ).toBeVisible();
	return tabs.evaluateAll( ( elements ) =>
		elements.map( ( element ) =>
			element.dataset.testid.replace( 'qlc-tab-', '' )
		)
	);
}
