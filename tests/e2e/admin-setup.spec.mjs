/**
 * The setup wizard (specs/admin-ui-porting.md T19, specs/admin-api.md S3) on a site waiting for it: an administrator
 * is sent there from any section, Back and Next keep the entered values, a reload keeps the step, finishing saves and
 * lands on the dashboard; a moderator is never sent there; the last step offers the import of the site's WordPress
 * comments (task 4.8). The options and comments this file changes are put back afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** Options the tests change, and their values before. */
const OPTIONS = [
	'quelora_settings',
	'quelora_comments_description',
	'quelora_comments_setup_pending',
];
const saved = {};

/** The name the wizard saves. */
const SITE_NAME = 'Setup wizard site';

/**
 * An option's value, or null when it does not exist.
 *
 * @param {string} name The option.
 * @return {string|null} The value.
 */
function option( name ) {
	try {
		return wp( [ 'option', 'get', name ] );
	} catch {
		return null;
	}
}

/**
 * Marks the site as new, waiting for the wizard (SetupState).
 */
function markPending() {
	if ( option( 'quelora_comments_setup_pending' ) === null ) {
		wp( [
			'option',
			'add',
			'quelora_comments_setup_pending',
			'1',
			'--autoload=no',
		] );
	}
}

test.describe( 'admin setup wizard', GLOBAL_STATE, () => {
	test.beforeAll( () => {
		for ( const name of OPTIONS ) {
			saved[ name ] = option( name );
		}
	} );

	test.afterAll( () => {
		for ( const name of OPTIONS ) {
			if ( saved[ name ] === null ) {
				wp( [ 'option', 'delete', name ] );
			} else {
				wp( [ 'option', 'update', name, saved[ name ] ] );
			}
		}
	} );

	test.beforeEach( () => markPending() );

	test( 'a moderator is never sent to the wizard', async ( { page } ) => {
		const recorded = record( page );
		await logIn( page, 'moderator' );

		await page.goto( APP_PATH );

		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-setup-wizard' ) ).toHaveCount( 0 );
		await page.goto( `${ APP_PATH }&tab=setup` );
		await expect( page.getByTestId( 'qlc-not-allowed' ) ).toBeVisible();
		expect( option( 'quelora_comments_setup_pending' ) ).toBe( '1' );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'an administrator goes through the wizard and lands on the dashboard', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );

		// Any section opens the wizard instead, without the tab bar, and the URL says so.
		await page.goto( `${ APP_PATH }&tab=posts` );
		await expect( page ).toHaveURL( /[?&]tab=setup&step=1$/ );
		await expect(
			page.getByTestId( 'qlc-setup-step-basics' )
		).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeHidden();
		const name = page.getByTestId( 'qlc-setup-site-name' );
		await expect( name ).not.toHaveValue( '' );
		await expect( page.getByTestId( 'qlc-setup-site-url' ) ).toBeDisabled();

		await name.fill( '' );
		await page.getByTestId( 'qlc-setup-next' ).click();
		await expect( page.getByText( 'Site name is required' ) ).toBeVisible();
		await expect( page ).toHaveURL( /[?&]step=1$/ );

		// Back and Next keep what was entered.
		await name.fill( SITE_NAME );
		await page.getByTestId( 'qlc-setup-next' ).click();
		await expect( page ).toHaveURL( /[?&]step=2$/ );
		await expect( page.getByTestId( 'qlc-setup-step-auth' ) ).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-setup-registration' )
		).toBeVisible();
		await page.getByTestId( 'qlc-setup-back' ).click();
		await expect( name ).toHaveValue( SITE_NAME );
		await page.getByTestId( 'qlc-setup-next' ).click();
		await page.getByTestId( 'qlc-setup-next' ).click();
		await expect( page ).toHaveURL( /[?&]step=3$/ );
		await page.getByTestId( 'qlc-setup-mode-selectors' ).click();
		const selector = page.getByTestId( 'qlc-setup-selector' );
		await expect( selector ).toHaveValue( 'article' );
		await expect( page.getByTestId( 'qlc-setup-relative-to' ) ).toHaveValue(
			'.entry-footer'
		);
		await selector.fill( '.wizard-post' );
		await page.getByTestId( 'qlc-setup-back' ).click();
		await expect( page.getByTestId( 'qlc-setup-step-auth' ) ).toBeVisible();
		// The browser's back and forward move between the steps too.
		await page.goBack();
		await expect( page ).toHaveURL( /[?&]step=3$/ );
		await expect( page.getByTestId( 'qlc-setup-selector' ) ).toHaveValue(
			'.wizard-post'
		);
		await page.getByTestId( 'qlc-setup-mode-deterministic' ).click();
		await expect( page.getByTestId( 'qlc-setup-selector' ) ).toHaveCount(
			0
		);

		// A reload keeps the step (the values start again from the saved settings).
		await page.reload();
		await expect( page ).toHaveURL( /[?&]tab=setup&step=3$/ );
		await expect(
			page.getByTestId( 'qlc-setup-step-selectors' )
		).toBeVisible();
		// The last step cannot be opened before the wizard saved.
		await page.goto( `${ APP_PATH }&tab=setup&step=4` );
		await expect( page ).toHaveURL( /[?&]step=3$/ );
		await page.getByTestId( 'qlc-setup-back' ).click();
		await page.getByTestId( 'qlc-setup-back' ).click();
		await page.getByTestId( 'qlc-setup-site-name' ).fill( SITE_NAME );
		await page.getByTestId( 'qlc-setup-next' ).click();
		await page.getByTestId( 'qlc-setup-next' ).click();
		await expect( page.getByTestId( 'qlc-setup-next' ) ).toHaveText(
			'Finish setup'
		);
		await page.getByTestId( 'qlc-setup-next' ).click();

		await expect( page ).toHaveURL( /[?&]step=4$/ );
		await expect( page.getByTestId( 'qlc-setup-step-done' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-setup-summary-name' ) ).toHaveText(
			SITE_NAME
		);
		expect( option( 'quelora_comments_setup_pending' ) ).toBeNull();
		expect( option( 'quelora_comments_description' ) ).toBe( SITE_NAME );
		const settings = JSON.parse( option( 'quelora_settings' ) );
		expect( settings.entityConfig.interactionPlacement.deterministic ).toBe(
			true
		);

		await page.getByTestId( 'qlc-setup-dashboard' ).click();
		await expect( page ).toHaveURL( /page=quelora-comments$/ );
		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-tab-dashboard' ) ).toBeVisible();

		// The site is set up: sections open as asked, and the wizard is still there from the settings.
		await page.goto( `${ APP_PATH }&tab=posts` );
		await expect( page ).toHaveURL( /[?&]tab=posts$/ );
		await page.goto( `${ APP_PATH }&tab=settings` );
		await page.getByTestId( 'qlc-settings-run-wizard' ).click();
		await expect( page ).toHaveURL( /[?&]tab=setup&step=1$/ );
		await expect( page.getByTestId( 'qlc-setup-site-name' ) ).toHaveValue(
			SITE_NAME
		);
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the last step imports the WordPress comments of the site', async ( {
		page,
	} ) => {
		const recorded = record( page );
		// Only this test's comments are importable: the site's other approved comments are held meanwhile.
		const held = wp( [
			'comment',
			'list',
			'--status=approve',
			'--format=ids',
		] )
			.split( /\s+/ )
			.filter( Boolean );
		const post = wp( [
			'post',
			'create',
			'--post_title=Setup wizard import',
			'--post_status=publish',
			'--porcelain',
		] );
		try {
			if ( held.length > 0 ) {
				wp( [ 'comment', 'unapprove', ...held ] );
			}
			for ( const text of [ 'First', 'Second', 'Third' ] ) {
				wp( [
					'comment',
					'create',
					`--comment_post_ID=${ post }`,
					`--comment_content=${ text } synthetic comment`,
					'--comment_author=Synthetic Guest',
					'--comment_approved=1',
				] );
			}
			// WordPress 6.9 and later spawn WP-Cron at the end of a request: held, so the card shows the waiting
			// import before runJobs() runs it.
			wp( [
				'eval',
				'set_transient( "doing_cron", sprintf( "%.22F", microtime( true ) ) );',
			] );
			await logIn( page, 'admin' );

			await page.goto( `${ APP_PATH }&tab=setup&step=1` );
			await page.getByTestId( 'qlc-setup-site-name' ).fill( SITE_NAME );
			for ( const step of [ 2, 3 ] ) {
				await page.getByTestId( 'qlc-setup-next' ).click();
				await expect( page ).toHaveURL(
					new RegExp( `step=${ step }$` )
				);
			}
			await page.getByTestId( 'qlc-setup-next' ).click();
			await expect(
				page.getByTestId( 'qlc-setup-step-done' )
			).toBeVisible();

			const card = page.getByTestId( 'qlc-setup-import' );
			await expect(
				card.getByTestId( 'qlc-setup-import-count' )
			).toHaveText( 'WordPress comments to import: 3' );
			await card.getByTestId( 'qlc-setup-import-start' ).click();
			await expect(
				card.getByTestId( 'qlc-setup-import-waiting' )
			).toBeVisible();
			await expect(
				card.getByTestId( 'qlc-setup-import-status' )
			).toHaveAttribute( 'href', /page=quelora-comments-status$/ );
			expect(
				wp( [ 'quelora-comments', 'import', 'status' ] )
			).toContain( 'Background import: waiting.' );

			// The card reads the progress again on its own until the import is done.
			await expect
				.poll(
					async () => {
						runJobs();
						return card
							.getByTestId( 'qlc-setup-import-idle' )
							.isVisible();
					},
					{ timeout: 60 * 1000, intervals: [ 1000, 2000, 3000 ] }
				)
				.toBe( true );
			await expect(
				card.getByTestId( 'qlc-setup-import-progress' )
			).toHaveText( 'Imported: 3 of 3. Skipped (no text): 0.' );
			// The Done step's own buttons stay.
			await expect(
				page.getByTestId( 'qlc-setup-dashboard' )
			).toBeVisible();
			expect( recorded.errors ).toEqual( [] );
		} finally {
			wp( [ 'transient', 'delete', 'doing_cron' ] );
			if ( held.length > 0 ) {
				wp( [ 'comment', 'approve', ...held ] );
			}
			wp( [ 'post', 'delete', post, '--force' ] );
		}
	} );
} );
