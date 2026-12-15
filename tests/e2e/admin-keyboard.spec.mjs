/**
 * The admin app with the keyboard only (specs/admin-ui-porting.md T21): from wp-admin's "Skip to main content" link
 * to the tab bar, whose tabs move with the arrow keys, Home and End and open with Enter or Space; a dialog that takes
 * the focus, keeps it inside, closes with Escape and gives it back to its button; a confirmation that offers the safe
 * answer first; the shared table's sort and page size; the setup alert's link, which moves the focus to the section
 * it opens; and the names of icon-only controls.
 *
 * Mouse clicks are not used; `focus()` is not either, except where noted.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, openScreen, record, ROOT } from './lib/admin.mjs';
import { listedRows } from './lib/moderation.mjs';

/**
 * Moves the focus to the page's content through wp-admin's "Skip to main content" link, so the Tab presses that follow
 * do not depend on how long wp-admin's menu is.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function skipToContent( page ) {
	await page.keyboard.press( 'Tab' );
	await expect( page.locator( ':focus' ) ).toHaveAttribute(
		'href',
		'#wpbody-content'
	);
	await page.keyboard.press( 'Enter' );
}

/**
 * Presses Tab until the focused element matches, and fails after `max` presses.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector A CSS selector the focused element must match.
 * @param {number}                          [max]    Most presses.
 */
async function tabTo( page, selector, max = 80 ) {
	for ( let i = 0; i < max; i++ ) {
		await page.keyboard.press( 'Tab' );
		if (
			await page.evaluate(
				( sel ) =>
					document.querySelector( ':focus' )?.matches( sel ) ?? false,
				selector
			)
		) {
			return;
		}
	}
	throw new Error(
		`No focus on ${ selector } after ${ max } presses of Tab`
	);
}

/**
 * Whether the focused element matches a selector.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector A CSS selector.
 * @return {Promise<boolean>} Whether it does.
 */
function focusIs( page, selector ) {
	return page.evaluate(
		( sel ) => document.querySelector( ':focus' )?.matches( sel ) ?? false,
		selector
	);
}

/**
 * Visible buttons, switches, comboboxes and inputs inside the app without an accessible name: no text, no
 * `aria-label`, no `aria-labelledby` with text, no `<label>` and no `title`.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} The start of their markup.
 */
function unnamedControls( page ) {
	return page.evaluate( ( root ) => {
		const text = ( element ) => ( element?.textContent || '' ).trim();
		return [
			...document
				.querySelector( root )
				.querySelectorAll(
					'button, [role="button"], [role="tab"], [role="combobox"], [role="switch"], input:not([type="hidden"]):not([aria-hidden="true"]), textarea'
				),
		]
			.filter( ( element ) => {
				const box = element.getBoundingClientRect();
				if (
					box.width === 0 ||
					box.height === 0 ||
					element.closest( '[aria-hidden="true"]' )
				) {
					return false;
				}
				const labelledBy = (
					element.getAttribute( 'aria-labelledby' ) || ''
				)
					.split( /\s+/ )
					.filter( Boolean )
					.map( ( id ) => text( document.getElementById( id ) ) )
					.join( '' );
				return ! (
					( element.getAttribute( 'aria-label' ) || '' ).trim() ||
					labelledBy ||
					element.title ||
					[ ...( element.labels || [] ) ].some( text ) ||
					( ! [ 'INPUT', 'TEXTAREA' ].includes( element.tagName ) &&
						text( element ) )
				);
			} )
			.map( ( element ) => element.outerHTML.slice( 0, 160 ) );
	}, ROOT );
}

test.describe( 'admin app with the keyboard', () => {
	/** Removes the rows made for the users screen. */
	let removeRows;

	test.beforeAll( async ( { browser } ) => {
		removeRows = await listedRows( browser, 'kb' );
	} );

	test.afterAll( async () => {
		await removeRows?.();
	} );

	test( 'reaches the tab bar from the skip link and moves through the sections', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( APP_PATH );
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();

		// wp-admin's first focusable element skips to the page's content; the selected tab is the next stop.
		await page.keyboard.press( 'Tab' );
		await expect( page.locator( ':focus' ) ).toHaveAttribute(
			'href',
			'#wpbody-content'
		);
		await page.keyboard.press( 'Enter' );
		await tabTo( page, `${ ROOT } [role="tab"]` );
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeFocused();
		await expect(
			page.getByRole( 'tablist', { name: 'Sections' } )
		).toBeVisible();

		await page.keyboard.press( 'ArrowRight' );
		await expect( page.getByTestId( 'qlc-tab-posts' ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect(
			page.getByTestId( 'qlc-post-row' ).first()
		).toBeVisible();
		expect( new URL( page.url() ).searchParams.get( 'tab' ) ).toBe(
			'posts'
		);

		await page.keyboard.press( 'ArrowRight' );
		await expect( page.getByTestId( 'qlc-tab-reports' ) ).toBeFocused();
		await page.keyboard.press( 'Space' );
		await expect( page.getByTestId( 'qlc-reports' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-reports' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);

		await page.keyboard.press( 'End' );
		await expect( page.locator( ':focus' ) ).toHaveAttribute(
			'data-testid',
			'qlc-tab-gamification'
		);
		await page.keyboard.press( 'Home' );
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();

		// After the tab bar come "What's new" and the light/dark switch, which Space toggles.
		await page.keyboard.press( 'Tab' );
		await expect(
			page.getByTestId( 'qlc-whats-new-button' )
		).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByTestId( 'qlc-theme-switch' ) ).toBeFocused();
		await page.keyboard.press( 'Space' );
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'dark'
		);
		await page.keyboard.press( 'Space' );
		await expect( page.locator( ROOT ) ).toHaveAttribute(
			'data-theme',
			'light'
		);
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'opens the post form, keeps the focus inside and gives it back', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=posts` );
		await expect(
			page.getByTestId( 'qlc-post-row' ).first()
		).toBeVisible();

		const edit = `${ ROOT } [data-testid="qlc-post-row"] button[aria-label="Edit"]`;
		await skipToContent( page );
		await tabTo( page, edit );
		await page.keyboard.press( 'Enter' );
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toHaveAccessibleName( 'Edit Post' );

		// Twice around the dialog's controls, forwards and back: the focus never leaves it.
		for ( const key of [ 'Tab', 'Shift+Tab' ] ) {
			for ( let i = 0; i < 40; i++ ) {
				await page.keyboard.press( key );
				expect(
					await page.evaluate(
						() =>
							document
								.querySelector( ':focus' )
								?.closest( '[role="dialog"]' ) !== null
					)
				).toBe( true );
			}
		}
		// The form's own tabs move with the arrow keys too.
		await tabTo( page, '[role="dialog"] [role="tab"]' );
		await page.keyboard.press( 'ArrowRight' );
		await expect(
			dialog.getByRole( 'tab', { name: 'Comments' } )
		).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect(
			dialog.getByRole( 'tab', { name: 'Comments' } )
		).toHaveAttribute( 'aria-selected', 'true' );

		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toBeHidden();
		expect( await focusIs( page, edit ) ).toBe( true );
	} );

	test( 'offers the safe answer first and gives the focus back after a confirmation', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=posts` );
		const rows = page.getByTestId( 'qlc-post-row' );
		await expect( rows.first() ).toBeVisible();
		const count = await rows.count();

		const trash = `${ ROOT } [data-testid="qlc-post-row"] button[aria-label="Move to Trash"]`;
		await skipToContent( page );
		await tabTo( page, trash );
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'qlc-confirm' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-confirm-cancel' ) ).toBeFocused();
		await page.keyboard.press( 'Escape' );
		await expect( page.getByTestId( 'qlc-confirm' ) ).toBeHidden();
		expect( await focusIs( page, trash ) ).toBe( true );

		// Enter on the focused Cancel dismisses as well; nothing went to the trash.
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'qlc-confirm-cancel' ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'qlc-confirm' ) ).toBeHidden();
		expect( await focusIs( page, trash ) ).toBe( true );
		await expect( rows ).toHaveCount( count );
	} );

	test( 'sorts the table and changes its page size', async ( { page } ) => {
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=users` );
		await expect(
			page.getByTestId( 'qlc-user-row' ).first()
		).toBeVisible();

		// A sortable column header is a button: the list is sorted by date, Enter sorts it by user name, Space reverses it.
		const name = page
			.locator( ROOT )
			.getByRole( 'button', { name: 'Username', exact: true } );
		const column = page.locator( `${ ROOT } th`, {
			has: page.getByRole( 'button', { name: 'Username', exact: true } ),
		} );
		await expect(
			page.locator( `${ ROOT } th[aria-sort="descending"]` )
		).toHaveText( 'Date' );
		await tabTo( page, `${ ROOT } th .MuiTableSortLabel-root` );
		await expect( name ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( column ).toHaveAttribute( 'aria-sort', 'descending' );
		await page.keyboard.press( 'Space' );
		await expect( column ).toHaveAttribute( 'aria-sort', 'ascending' );

		// The page size is a select: Enter opens its list, the arrows move, Enter picks, the focus comes back.
		const size = `${ ROOT } .MuiTablePagination-select[role="combobox"]`;
		await tabTo( page, size );
		await page.keyboard.press( 'Enter' );
		const listbox = page.locator( ROOT ).getByRole( 'listbox' );
		await expect( listbox ).toBeVisible();
		await page.keyboard.press( 'ArrowDown' );
		await page.keyboard.press( 'Enter' );
		await expect( listbox ).toBeHidden();
		expect( await focusIs( page, size ) ).toBe( true );
		await expect( page.locator( size ) ).toHaveText( '25' );
	} );

	test( 'opens a member’s modal and the setup alert’s link, and gives the focus back', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=users` );
		await expect(
			page.getByTestId( 'qlc-user-row' ).first()
		).toBeVisible();

		const view = `${ ROOT } [data-testid="qlc-user-view"]`;
		await tabTo( page, view );
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'qlc-user-modal' ) ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( page.getByTestId( 'qlc-user-modal' ) ).toBeHidden();
		expect( await focusIs( page, view ) ).toBe( true );

		// The setup alert's link (shown while an essential item is missing, D147) opens its section from the
		// keyboard and moves the focus to the section's heading.
		await page.route( /\/admin\/user\/clients/, async ( route ) => {
			const response = await route.fetch();
			const body = await response.json();
			body.clients[ 0 ].config.entityConfig = {
				...body.clients[ 0 ].config.entityConfig,
				selector: '',
				interactionPlacement: { deterministic: false },
			};
			await route.fulfill( { response, json: body } );
		} );
		await page.goto( `${ APP_PATH }&tab=settings&section=captcha` );
		const sources = `${ ROOT } [data-testid="qlc-setup-alert-content_sources"]`;
		await expect( page.locator( sources ) ).toBeVisible();
		await tabTo( page, sources );
		await page.keyboard.press( 'Enter' );
		await expect( page ).toHaveURL( /[?&]section=entity\b/ );
		await expect(
			page.getByTestId( 'qlc-settings-heading' )
		).toBeFocused();
		await page.unroute( /\/admin\/user\/clients/ );
	} );

	test( 'names every icon-only control', async ( { page } ) => {
		// It walks thirteen admin screens: about 17 s alone, but past the default 60 s under the parallel load of
		// e2e-all, where a failure here also kept the global-state project from running. Same checks, more time.
		test.setTimeout( 3 * 60 * 1000 );
		await logIn( page, 'admin' );
		// Each screen with something it shows once loaded.
		for ( const [ query, testId ] of [
			[ '', 'qlc-dashboard' ],
			[ '&tab=posts', 'qlc-post-row' ],
			[ '&tab=reports', 'qlc-report-row' ],
			[ '&tab=users', 'qlc-user-row' ],
			[ '&tab=trash', null ],
			[ '&tab=analytics&section=moderation', 'qlc-moderation-analytics' ],
			[ '&tab=jobs', 'qlc-jobs-table' ],
			[ '&tab=usage', 'qlc-usage-advice' ],
			[ '&tab=settings&section=widget', 'qlc-settings-tab-widget' ],
			[ '&tab=settings&section=toxicity', 'qlc-settings-tab-toxicity' ],
			[
				'&tab=settings&section=moderation',
				'qlc-settings-tab-moderation',
			],
			[ '&tab=settings&section=captcha', 'qlc-settings-tab-captcha' ],
			[
				'&tab=settings&section=translation',
				'qlc-settings-tab-translation',
			],
		] ) {
			await openScreen( page, query, testId );
			expect(
				await unnamedControls( page ),
				query || 'dashboard'
			).toEqual( [] );
		}
	} );
} );
