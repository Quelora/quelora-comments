/**
 * The admin app in dark mode and in the right-to-left languages (specs/admin-ui-porting.md T21): every screen keeps
 * its text readable on its background in dark mode, and in Arabic and Hebrew every screen is mirrored without
 * overflowing the page, with left-to-right content (fields, comments, the charts) still in its own order.
 *
 * DOM checks: computed colors, directions and boxes. Each right-to-left screen is also saved as a screenshot in the
 * test's results (`tests/e2e/.results/`, `<locale>-<screen>.png`) for review; nothing is compared with them.
 */
import { expect, test } from '@playwright/test';
import {
	logIn,
	lowContrast,
	openScreen,
	overflow,
	record,
	ROOT,
} from './lib/admin.mjs';
import { listedRows } from './lib/moderation.mjs';
import { site, wp } from './lib/site.mjs';

/** The screens checked, as `[name, query, test id of something the screen shows once loaded]`. */
const SCREENS = [
	[ 'dashboard', '', 'qlc-dashboard' ],
	[ 'posts', '&tab=posts', 'qlc-post-row' ],
	[ 'reports', '&tab=reports', 'qlc-report-row' ],
	[ 'users', '&tab=users', 'qlc-user-row' ],
	[ 'trash', '&tab=trash', null ],
	[ 'post analytics', '&tab=analytics&section=posts', 'qlc-post-stats' ],
	[
		'moderation analytics',
		'&tab=analytics&section=moderation',
		'qlc-moderation-analytics',
	],
	[ 'settings', '&tab=settings&section=general', 'qlc-settings-tab-general' ],
	[
		'toxicity settings',
		'&tab=settings&section=toxicity',
		'qlc-settings-tab-toxicity',
	],
	[
		'comment defaults',
		'&tab=settings&section=defaults',
		'qlc-settings-defaults',
	],
	[ 'cloud', '&tab=cloud', 'qlc-cloud-status' ],
	[ 'cloud move', '&tab=cloud&section=move', 'qlc-cloud-flow' ],
	[
		'cloud connection',
		'&tab=cloud&section=connection',
		'qlc-cloud-connect-form',
	],
	[ 'cloud import', '&tab=cloud&section=import', 'qlc-cloud-import' ],
	[ 'jobs', '&tab=jobs', 'qlc-jobs-table' ],
	[ 'usage', '&tab=usage', 'qlc-usage-advice' ],
	[ 'setup wizard', '&tab=setup&step=3', 'qlc-setup-wizard' ],
];

/** The administrator whose language the tests change: one of their own (tests/e2e/site/setup.php). */
const MIRRORED = 'admin-rtl';

/**
 * Sets the WordPress language of that administrator.
 *
 * @param {string} locale A WordPress locale, or an empty string for the site's.
 */
function setLocale( locale ) {
	wp( [
		'user',
		'meta',
		'update',
		site().users[ MIRRORED ].login,
		'locale',
		locale,
	] );
}

/**
 * The row of this file's own post on the posts screen, found with the screen's search: the first row may be another
 * spec's post, deleted while this one opens it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{title: string, entity: string}} post The post (listedRows).
 * @return {Promise<import('@playwright/test').Locator>} The row.
 */
async function ownPostRow( page, post ) {
	await openScreen( page, '&tab=posts', 'qlc-post-row' );
	await page
		.locator( `${ ROOT } input[type="text"]` )
		.first()
		.fill( post.title );
	const row = page.locator(
		`[data-testid="qlc-post-row"][data-entity="${ post.entity }"]`
	);
	await expect( row ).toBeVisible();
	return row;
}

test.describe( 'admin app in dark mode and right to left', () => {
	// Each test opens every screen and checks each one: about 20 seconds alone, but up to the default 60-second
	// limit while the other specs run beside it.
	test.describe.configure( { timeout: 120 * 1000 } );

	/** Removes the rows made for the posts, reports and users screens. */
	let removeRows;

	test.beforeAll( async ( { browser } ) => {
		removeRows = await listedRows( browser, 'rtl' );
	} );

	test.afterAll( async () => {
		setLocale( '' );
		await removeRows?.();
	} );

	test( 'keeps every screen’s text readable in dark mode', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await openScreen( page, '', 'qlc-dashboard' );
		await page.getByTestId( 'qlc-theme-switch' ).check();
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'dark'
		);

		for ( const [ name, query, testId ] of SCREENS ) {
			await openScreen( page, query, testId );
			expect( await lowContrast( page ), name ).toEqual( [] );
		}
		// A dialog's title and a card's heading are headings, which wp-admin colors dark.
		const row = await ownPostRow( page, removeRows.post );
		await row.getByRole( 'button', { name: 'Edit' } ).click();
		await expect( page.getByTestId( 'qlc-post-modal' ) ).toBeVisible();
		expect( await lowContrast( page ), 'post form' ).toEqual( [] );
		await page.keyboard.press( 'Escape' );
		await openScreen( page, '&tab=users', 'qlc-user-row' );
		await page.getByTestId( 'qlc-user-view' ).first().click();
		await expect(
			page.getByTestId( 'qlc-user-stats-chart' )
		).toBeVisible();
		expect( await lowContrast( page ), 'member modal' ).toEqual( [] );

		await page.keyboard.press( 'Escape' );
		await page.getByTestId( 'qlc-theme-switch' ).uncheck();
		expect( recorded.errors ).toEqual( [] );
	} );

	for ( const locale of [ 'ar', 'he_IL' ] ) {
		test( `mirrors every screen in ${ locale } without breaking it`, async ( {
			page,
		}, testInfo ) => {
			setLocale( locale );
			const recorded = record( page );
			await logIn( page, MIRRORED );

			for ( const [ name, query, testId ] of SCREENS ) {
				await openScreen( page, query, testId );
				await expect( page.locator( ROOT ) ).toHaveAttribute(
					'dir',
					'rtl'
				);
				expect( await overflow( page ), name ).toEqual( {
					scrolls: false,
					outside: [],
				} );
				await page.screenshot( {
					path: testInfo.outputPath(
						`${ locale }-${ name.replace( / /g, '-' ) }.png`
					),
					fullPage: true,
				} );
			}

			// The charts read left to right; a field orders its own text (a URL keeps its slashes in place).
			await openScreen( page, '', 'qlc-dashboard' );
			await expect(
				page.locator( `${ ROOT } .recharts-wrapper` ).first()
			).toHaveCSS( 'direction', 'ltr' );
			await openScreen(
				page,
				'&tab=settings&section=general',
				'qlc-settings-tab-general'
			);
			await expect(
				page.locator( `${ ROOT } .MuiInputBase-input` ).first()
			).toHaveCSS( 'unicode-bidi', 'plaintext' );

			// The back arrow of a post's comments points right, the way back in a right-to-left page.
			const row = await ownPostRow( page, removeRows.post );
			await row.locator( 'button' ).first().click();
			await expect(
				page.getByTestId( 'qlc-post-comments-back' ).locator( 'svg' )
			).toHaveCSS( 'transform', 'matrix(-1, 0, 0, 1, 0, 0)' );
			expect( recorded.errors ).toEqual( [] );
		} );
	}
} );
