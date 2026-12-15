/**
 * The admin app's building blocks on its Components section (specs/admin-ui-porting.md T6, T7): confirmations,
 * prompts and toasts that show text as text and answer as the dashboard's popups did, and the common components
 * of the list and statistics screens.
 */
import { expect, test } from '@playwright/test';
import { KITCHEN_SINK, logIn, record, ROOT } from './lib/admin.mjs';

const MARKUP = '<img src=x onerror=alert(1)>';

test.describe( 'admin app components @kitchen-sink', () => {
	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
		await page.goto( KITCHEN_SINK );
		await expect( page.getByTestId( 'qlc-kitchen-sink' ) ).toBeVisible();
	} );

	test( 'confirms with OK, Cancel, Escape and a click outside, as text', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			dialog.dismiss();
		} );
		const trigger = page.getByTestId( 'qlc-open-confirm' );
		const answer = page.getByTestId( 'qlc-notify-answer' );
		const confirm = page.getByTestId( 'qlc-confirm' );

		await trigger.click();
		await expect( confirm.getByRole( 'dialog' ) ).toContainText( MARKUP );
		expect(
			await page
				.locator( `${ ROOT } [data-testid="qlc-confirm"] img` )
				.count()
		).toBe( 0 );
		// A destructive action focuses the safe answer.
		await expect( page.getByTestId( 'qlc-confirm-cancel' ) ).toBeFocused();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( answer ).toHaveText( 'true' );
		await expect( confirm ).toHaveCount( 0 );
		await expect( trigger ).toBeFocused();

		await trigger.click();
		await page.getByTestId( 'qlc-confirm-cancel' ).click();
		await expect( answer ).toHaveText( 'false' );
		await expect( trigger ).toBeFocused();

		await trigger.click();
		await expect( confirm ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( answer ).toHaveAttribute( 'data-count', '3' );
		await expect( answer ).toHaveText( 'false' );
		await expect( trigger ).toBeFocused();

		await trigger.click();
		await expect( confirm ).toBeVisible();
		// The backdrop, beside the dialog.
		await page.mouse.click( 5, 300 );
		await expect( answer ).toHaveAttribute( 'data-count', '4' );
		await expect( answer ).toHaveText( 'false' );

		expect( dialogs ).toEqual( [] );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'prompts for a text and resolves null when dismissed', async ( {
		page,
	} ) => {
		const trigger = page.getByTestId( 'qlc-open-prompt' );
		const answer = page.getByTestId( 'qlc-notify-answer' );
		const prompt = page.getByTestId( 'qlc-prompt' );

		await trigger.click();
		await expect( prompt.getByRole( 'dialog' ) ).toContainText( MARKUP );
		await expect( page.getByTestId( 'qlc-prompt-input' ) ).toBeFocused();
		// Required: no empty answer.
		await expect( page.getByTestId( 'qlc-prompt-ok' ) ).toBeDisabled();
		await page.getByTestId( 'qlc-prompt-input' ).fill( MARKUP );
		await page.getByTestId( 'qlc-prompt-ok' ).click();
		await expect( answer ).toHaveText( JSON.stringify( MARKUP ) );
		await expect( trigger ).toBeFocused();

		await trigger.click();
		await page.keyboard.press( 'Escape' );
		await expect( answer ).toHaveText( 'null' );
		await expect( trigger ).toBeFocused();

		await trigger.click();
		await page.getByTestId( 'qlc-prompt-cancel' ).click();
		await expect( answer ).toHaveAttribute( 'data-count', '3' );
		await expect( answer ).toHaveText( 'null' );
	} );

	test( 'shows a toast as text inside the root', async ( { page } ) => {
		await page.getByTestId( 'qlc-open-toast' ).click();
		const toast = page.locator( ROOT ).getByTestId( 'qlc-toast' );
		await expect( toast ).toContainText( MARKUP );
		expect( await toast.locator( 'img' ).count() ).toBe( 0 );
	} );

	test( 'sorts, searches and pages the sample table', async ( { page } ) => {
		const rows = page.getByTestId( 'qlc-sample-row' );
		await expect( rows ).toHaveCount( 10 );
		await expect( rows.first() ).toContainText( 'Sample post 23' );

		await page
			.getByRole( 'columnheader', { name: 'Client Posts' } )
			.click();
		await expect( rows.first() ).toContainText( 'Sample post 01' );

		await page.getByRole( 'button', { name: /next page/i } ).click();
		await expect( rows.first() ).toContainText( 'Sample post 11' );
		await expect( page.locator( ROOT ) ).toContainText( '11-20 of 23' );

		await page.getByTestId( 'qlc-sample-search' ).fill( 'post 2' );
		await expect( rows ).toHaveCount( 4 );
		await expect( page.locator( ROOT ) ).toContainText( '1-4 of 4' );
	} );

	test( 'switches dark mode from the shell', async ( { page } ) => {
		const root = page.locator( ROOT );
		const before = await root.getAttribute( 'data-theme' );
		await page.getByTestId( 'qlc-theme-switch' ).click();
		await expect( root ).toHaveAttribute(
			'data-theme',
			before === 'dark' ? 'light' : 'dark'
		);
		await page.getByTestId( 'qlc-theme-switch' ).click();
		await expect( root ).toHaveAttribute( 'data-theme', before );
	} );
} );
