/**
 * The Settings tab (specs/admin-ui-porting.md §1.1, T8, T9; specs/admin-api.md S1, S2, S4, S5; decision D117): every
 * section, the comment defaults among them, is on the tab and follows the URL, one save keeps the edits of every
 * section and survives a reload, leaving with unsaved changes asks first, the dashboard's validation messages are
 * shown, the provider tests answer and the server's field errors reach the GIF section. A new GIF URL drops the
 * stored key from the form (finding S-12), and "Delete all data on uninstall" asks before it turns on (task 6.6).
 * Settings this file changes are put back afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

const SETTINGS = `${ APP_PATH }&tab=settings`;

/** Options the tests change, and their values before. */
const OPTIONS = [
	'quelora_settings',
	'quelora_comments_description',
	'quelora_post_config',
	'quelora_comments_delete_data_on_uninstall',
];
const saved = {};

/** The push options (decision D141): the tests start without keys, and push ends off without them. */
const PUSH_OPTIONS = [
	'quelora_comments_push',
	'quelora_comments_push_private_key',
];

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

test.describe( 'admin settings', GLOBAL_STATE, () => {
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
		for ( const name of PUSH_OPTIONS ) {
			wp( [ 'option', 'delete', name ] );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
	} );

	test( 'shows every section on the tab, the comment defaults among them, without a dialog', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto( SETTINGS );
		const panel = page.getByTestId( 'qlc-settings-panel' );
		const nav = page.getByTestId( 'qlc-settings-nav' );
		// The test site has its content sources (the plugin's anchors by default, D17), so its setup is complete
		// whatever optional features are off (D119): no setup alert, and no status card (D147).
		await expect( panel ).toBeVisible();
		await expect( page.getByTestId( 'qlc-setup-alert' ) ).toHaveCount( 0 );
		await expect( page.getByTestId( 'qlc-setup-card' ) ).toHaveCount( 0 );
		// No section in the URL: the first one is open.
		await expect( panel ).toBeVisible();
		await expect( page.getByTestId( 'qlc-settings-heading' ) ).toHaveText(
			'General'
		);
		await expect(
			page.getByTestId( 'qlc-settings-description' )
		).not.toHaveValue( '' );
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );

		// One navigation with every section, in four groups, and no switch hiding half of them.
		await expect(
			page.getByRole( 'navigation', { name: 'Settings sections' } )
		).toBeVisible();
		await expect( nav.getByRole( 'list' ) ).toHaveCount( 4 );
		await expect(
			nav.getByRole( 'list', { name: 'Basics' } ).getByRole( 'link' )
		).toHaveText( [
			'General',
			'Content Sources',
			'Identity Widget',
			'Comment defaults',
			'Profiles',
		] );
		// Four groups (D147): the push section no longer sits among moderation and services.
		for ( const [ name, links ] of [
			[
				'Moderation and security',
				[ 'Toxicity', 'Moderation', 'CAPTCHA', 'Access protection' ],
			],
			[
				'Rich content',
				[ 'GIF / Giphy', 'Embeds and code', 'Audio', 'Translation' ],
			],
			[
				'Notifications',
				[ 'E-mail notifications', 'Push notifications' ],
			],
		] ) {
			await expect(
				nav.getByRole( 'list', { name } ).getByRole( 'link' )
			).toHaveText( links );
		}
		for ( const gone of [
			'qlc-settings-basic',
			'qlc-settings-advanced',
			'qlc-setup-configure',
			'qlc-setup-comments',
		] ) {
			await expect( page.getByTestId( gone ) ).toHaveCount( 0 );
		}
		for ( const gone of [ 'Login', 'CORS', 'API URL', 'Site URL' ] ) {
			await expect(
				panel.getByText( gone, { exact: true } )
			).toHaveCount( 0 );
		}
		await expect( nav.getByText( /Geolocation/ ) ).toHaveCount( 0 );

		// Save and Cancel stay in the window wherever the page is scrolled.
		const save = page.getByTestId( 'qlc-settings-save' );
		await expect( save ).toBeInViewport();
		await expect(
			page.getByTestId( 'qlc-settings-cancel' )
		).toBeDisabled();
		await page.getByTestId( 'qlc-settings-tab-toxicity' ).click();
		await expect( save ).toBeInViewport();
		await page.evaluate( () => window.scrollTo( 0, 0 ) );
		await expect( save ).toBeInViewport();

		// The comment defaults are a section like the others.
		await page.getByTestId( 'qlc-settings-tab-defaults' ).click();
		await expect( page ).toHaveURL( /[?&]section=defaults\b/ );
		const defaults = page.getByTestId( 'qlc-settings-defaults' );
		await expect( defaults ).toBeVisible();
		await expect( page.getByTestId( 'qlc-settings-heading' ) ).toHaveText(
			'Comment defaults'
		);
		await expect( defaults.getByRole( 'tab' ) ).toHaveText( [
			'Comments',
			'Advanced',
		] );
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		await expect( page.getByTestId( 'qlc-post-save' ) ).toHaveCount( 0 );
		await expect( save ).toBeVisible();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'opens each section from the URL and keeps it in the history', async ( {
		page,
	} ) => {
		const recorded = record( page );
		// Every key the settings and comment defaults dialogs used still opens its section; so does "embeds".
		for ( const [ key, heading ] of [
			[ 'general', 'General' ],
			[ 'entity', 'Content Sources' ],
			[ 'widget', 'Identity Widget' ],
			[ 'defaults', 'Comment defaults' ],
			[ 'toxicity', 'Toxicity' ],
			[ 'moderation', 'Moderation' ],
			[ 'captcha', 'CAPTCHA' ],
			[ 'giphy', 'GIF / Giphy' ],
			[ 'embeds', 'Embeds and code' ],
			[ 'audio', 'Audio' ],
			[ 'translation', 'Translation' ],
			[ 'access', 'Access protection' ],
			[ 'email', 'E-mail notifications' ],
			[ 'push', 'Push notifications' ],
			[ 'profiles', 'Profiles' ],
		] ) {
			await page.goto( `${ SETTINGS }&section=${ key }` );
			await expect(
				page.getByTestId( `qlc-settings-tab-${ key }` )
			).toHaveAttribute( 'aria-current', 'page' );
			await expect(
				page.getByTestId( 'qlc-settings-heading' )
			).toHaveText( heading );
			await expect(
				page
					.getByTestId( 'qlc-settings-nav' )
					.locator( '[aria-current="page"]' )
			).toHaveCount( 1 );
		}
		// An unknown section opens the first.
		await page.goto( `${ SETTINGS }&section=cors` );
		await expect(
			page.getByTestId( 'qlc-settings-tab-general' )
		).toHaveAttribute( 'aria-current', 'page' );

		await page.goto( `${ SETTINGS }&section=general` );
		await page.getByTestId( 'qlc-settings-tab-toxicity' ).click();
		await expect( page ).toHaveURL( /[?&]section=toxicity\b/ );
		await page.getByTestId( 'qlc-settings-tab-translation' ).click();
		await expect( page ).toHaveURL( /[?&]section=translation\b/ );
		const panel = page.getByTestId( 'qlc-settings-panel' );
		await expect(
			panel.getByRole( 'tab', { name: 'Translation' } )
		).toBeVisible();

		await page.reload();
		await expect(
			page.getByTestId( 'qlc-settings-tab-translation' )
		).toHaveAttribute( 'aria-current', 'page' );
		await page.goBack();
		await expect(
			page.getByTestId( 'qlc-settings-tab-toxicity' )
		).toHaveAttribute( 'aria-current', 'page' );
		// A section is a link: it opens in a new browser tab too.
		await expect(
			page.getByTestId( 'qlc-settings-tab-widget' )
		).toHaveAttribute( 'href', /[?&]tab=settings&section=widget$/ );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'saves every section at once, and the saved values come back after a reload', async ( {
		page,
	} ) => {
		await page.goto( `${ SETTINGS }&section=general` );
		const panel = page.getByTestId( 'qlc-settings-panel' );
		const unsaved = page.getByTestId( 'qlc-settings-unsaved' );
		const cancel = page.getByTestId( 'qlc-settings-cancel' );
		const description = page.getByTestId( 'qlc-settings-description' );
		await expect( unsaved ).toHaveText( '' );
		await description.fill( 'End-to-end site' );
		await expect( unsaved ).toHaveText( 'You have unsaved changes.' );
		await expect( cancel ).toBeEnabled();

		// Another section keeps what the first has not saved.
		await page.getByTestId( 'qlc-settings-tab-toxicity' ).click();
		const endpoint = page.getByLabel( 'Custom API URL' );
		await endpoint.fill( 'https://scoring.example.org/analyze' );
		await page.getByTestId( 'qlc-settings-tab-general' ).click();
		await expect( description ).toHaveValue( 'End-to-end site' );

		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
			'Settings saved.'
		);
		// The section stays open, with nothing left to save.
		await expect( panel ).toBeVisible();
		await expect( page ).toHaveURL( /[?&]section=general\b/ );
		await expect( unsaved ).toHaveText( '' );
		await expect( cancel ).toBeDisabled();

		await page.goto( `${ SETTINGS }&section=toxicity` );
		await expect( endpoint ).toHaveValue(
			'https://scoring.example.org/analyze'
		);
		await page.getByTestId( 'qlc-settings-tab-general' ).click();
		await expect( description ).toHaveValue( 'End-to-end site' );

		// Cancel puts back the saved values of every section.
		await description.fill( 'Not saved' );
		await page.getByTestId( 'qlc-settings-tab-toxicity' ).click();
		await endpoint.fill( 'https://not-saved.example.org/' );
		await cancel.click();
		await expect( endpoint ).toHaveValue(
			'https://scoring.example.org/analyze'
		);
		await expect( unsaved ).toHaveText( '' );
		await page.getByTestId( 'qlc-settings-tab-general' ).click();
		await expect( description ).toHaveValue( 'End-to-end site' );
		await page.reload();
		await expect( description ).toHaveValue( 'End-to-end site' );
	} );

	test( 'asks before leaving the tab with unsaved changes', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto( `${ APP_PATH }&tab=posts` );
		await page.getByTestId( 'qlc-tab-settings' ).click();
		const description = page.getByTestId( 'qlc-settings-description' );
		await expect( description ).not.toHaveValue( '' );
		const stored = await description.inputValue();

		await description.fill( `${ stored } (edited)` );

		const confirm = page.getByTestId( 'qlc-confirm' );
		await page.getByTestId( 'qlc-tab-users' ).click();
		await expect( confirm ).toContainText( 'Leave without saving?' );
		await page.getByTestId( 'qlc-confirm-cancel' ).click();
		await expect( page ).toHaveURL( /[?&]tab=settings\b/ );
		await expect( description ).toHaveValue( `${ stored } (edited)` );

		// The browser's Back to the Posts tab is asked too, and stays when refused.
		await page.goBack();
		await expect( confirm ).toBeVisible();
		await page.getByTestId( 'qlc-confirm-cancel' ).click();
		await expect( page ).toHaveURL( /[?&]tab=settings\b/ );
		await expect( description ).toHaveValue( `${ stored } (edited)` );

		// Other sections of the tab open at once and keep the edit.
		await page.getByTestId( 'qlc-settings-tab-captcha' ).click();
		await expect( confirm ).toHaveCount( 0 );
		await page.getByTestId( 'qlc-settings-tab-general' ).click();
		await expect( description ).toHaveValue( `${ stored } (edited)` );

		await page.getByTestId( 'qlc-tab-users' ).click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page ).toHaveURL( /[?&]tab=users\b/ );
		await page.getByTestId( 'qlc-tab-settings' ).click();
		await expect( description ).toHaveValue( stored );

		// A reload or a link out of the app gets the browser's own warning.
		await description.fill( `${ stored } (edited)` );
		const unloading = page.waitForEvent( 'dialog' );
		const closing = page.close( { runBeforeUnload: true } );
		const dialog = await unloading;
		expect( dialog.type() ).toBe( 'beforeunload' );
		await dialog.accept();
		await closing;
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'shows the dashboard’s messages for empty selectors', async ( {
		page,
	} ) => {
		await page.goto( `${ SETTINGS }&section=widget` );
		await page.getByLabel( 'Enable Auth Widget' ).check();
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toContainText(
			'Selector is required when enabled'
		);
		await expect(
			page.getByText( 'Selector is required when enabled' ).first()
		).toBeVisible();
		await page.getByTestId( 'qlc-settings-cancel' ).click();

		await page.goto( `${ SETTINGS }&section=entity` );
		const deterministic = page.getByLabel( 'Deterministic Placement' );
		if ( await deterministic.isChecked() ) {
			await deterministic.uncheck();
		}
		await page.getByLabel( 'Entity Selector' ).fill( '' );
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toContainText(
			'selector must be a non-empty string with max length 100'
		);
		await expect(
			page.getByText( 'The entity selector is required' )
		).toBeVisible();
	} );

	test( 'runs the provider tests on the unsaved settings', async ( {
		page,
	} ) => {
		// The toxicity form has no address, so no service answers and the test reports a failure; the language
		// model is asked through WordPress's AI Client, whose provider on the end-to-end site lives in the tests and
		// approves (tests/e2e/site/mu-plugin.php), so nothing leaves the test site. What matters here is that each
		// test reaches its route with the form's settings and shows the answer.
		await page.goto( `${ SETTINGS }&section=toxicity` );
		// No provider to choose: Google's Perspective API ended, and Detoxifi is the one left.
		await expect( page.getByLabel( 'Provider' ) ).toHaveCount( 0 );
		await page.getByLabel( 'Toxicity enabled' ).check();
		await page.getByRole( 'tab', { name: /thresholds/i } ).click();
		// No raw `configJson` editor: nothing reads it (docs/settings-wiring.md).
		await expect(
			page.getByRole( 'tab', { name: 'Advanced', exact: true } )
		).toHaveCount( 0 );
		await page
			.getByPlaceholder( 'Type your test comment here...' )
			.fill( 'A friendly test comment.' );
		const scoring = page.waitForResponse( /test-toxicity/ );
		await page.getByRole( 'button', { name: 'Run Toxicity Test' } ).click();
		const scored = await scoring;
		expect( scored.status() ).toBe( 200 );
		expect( scored.request().postDataJSON() ).toMatchObject( {
			language: 'en',
			toxicityConfig: { enabled: true, provider: 'Detoxifi' },
		} );
		await expect( page.getByText( 'Test Failed' ) ).toBeVisible();

		await page.goto( `${ SETTINGS }&section=moderation` );
		// No provider and no key of the plugin's own: they are the site's, in Settings → Connectors.
		await expect( page.getByLabel( 'API Key' ) ).toHaveCount( 0 );
		await expect( page.getByLabel( 'Provider' ) ).toHaveCount( 0 );
		await page.getByLabel( 'Moderation enabled' ).check();
		await page.getByRole( 'tab', { name: 'Prompt' } ).click();
		await page.getByRole( 'button', { name: 'Test Moderation' } ).click();
		const dialog = page.getByRole( 'dialog' );
		await dialog.getByRole( 'textbox' ).fill( 'A friendly test comment.' );
		const moderating = page.waitForResponse( /client\/moderation/ );
		await dialog
			.getByRole( 'button', { name: 'Test', exact: true } )
			.click();
		const moderated = await moderating;
		expect( moderated.status() ).toBe( 200 );
		expect( moderated.request().postDataJSON().config ).toMatchObject( {
			enabled: true,
		} );
		// A WordPress older than 7.0 has no AI Client: the test says that nothing can answer.
		const { unavailable } = await moderated.json();
		await expect( dialog ).toContainText(
			unavailable
				? 'WordPress 7.0 or later is needed.'
				: 'Comment Approved'
		);
	} );

	test( 'shows the server’s field errors under the GIF fields', async ( {
		page,
	} ) => {
		await page.goto( `${ SETTINGS }&section=giphy` );
		const allowGif = page.getByRole( 'checkbox', { name: /GIF/ } );
		if ( ! ( await allowGif.isChecked() ) ) {
			await allowGif.check();
		}
		await page
			.getByLabel( 'Custom Search URL (optional)' )
			.fill( 'not-a-url' );
		await page.getByTestId( 'qlc-settings-save' ).click();

		await expect(
			page
				.getByText( 'giphy.searchUrl must be a valid HTTP/HTTPS URL' )
				.last()
		).toBeVisible();
		await page
			.getByLabel( 'Custom Search URL (optional)' )
			.fill( 'https://api.giphy.com/v1/gifs/search' );
		await expect(
			page.getByText( 'giphy.searchUrl must be a valid HTTP/HTTPS URL' )
		).toHaveCount( 0 );
	} );
	test( 'a new GIF URL asks for the stored key again', async ( { page } ) => {
		await page.goto( `${ SETTINGS }&section=giphy` );
		const allowGif = page.getByRole( 'checkbox', { name: /GIF/ } );
		if ( ! ( await allowGif.isChecked() ) ) {
			await allowGif.check();
		}
		await page.getByLabel( 'Custom Search URL (optional)' ).fill( '' );
		await page.getByLabel( 'Giphy API Key' ).fill( 'e2e-giphy-key-s12' );
		const saving = page.waitForResponse( /client\/update-cid/ );
		await page.getByTestId( 'qlc-settings-save' ).click();
		expect( ( await saving ).status() ).toBe( 200 );

		await page.reload();
		const key = page.getByLabel( 'Giphy API Key' );
		// The stored key comes back as the mask (D46).
		await expect( key ).toHaveValue( '********' );
		await page
			.getByLabel( 'Custom Search URL (optional)' )
			.fill( 'https://gifs.example.test/v1/search' );
		await expect( key ).toHaveValue( '' );
		await expect(
			page.getByText( 'Enter the API key again for the new URL.' )
		).toBeVisible();
	} );

	test( 'turns "Delete all data on uninstall" on only after confirming, and off at once', async ( {
		page,
	} ) => {
		wp( [
			'option',
			'delete',
			'quelora_comments_delete_data_on_uninstall',
		] );
		await page.goto( `${ SETTINGS }&section=general` );
		const section = page.getByTestId( 'qlc-settings-uninstall' );
		const toggle = page.getByTestId( 'qlc-settings-delete-data' );
		await expect( section ).toContainText( 'Data on uninstall' );
		await expect( toggle ).toBeEnabled();
		await expect( toggle ).not.toBeChecked();
		await expect(
			page.getByTestId( 'qlc-settings-delete-data-warning' )
		).toHaveCount( 0 );

		// Cancel keeps it off and stores nothing.
		await toggle.click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'Delete all data on uninstall?' );
		await expect( dialog ).toContainText( 'This cannot be undone.' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( toggle ).not.toBeChecked();
		expect( option( 'quelora_comments_delete_data_on_uninstall' ) ).toBe(
			null
		);

		// Confirmed, it is stored at once, without Save, and the warning stays.
		await toggle.click();
		const turningOn = page.waitForResponse( /settings\/uninstall/ );
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Delete data on uninstall' } )
			.click();
		expect( ( await turningOn ).status() ).toBe( 200 );
		await expect( toggle ).toBeChecked();
		await expect(
			page.getByTestId( 'qlc-settings-delete-data-warning' )
		).toContainText( 'permanently remove' );
		expect( option( 'quelora_comments_delete_data_on_uninstall' ) ).toBe(
			'1'
		);
		await page.reload();
		await expect( toggle ).toBeChecked();

		// Off needs no confirmation.
		const turningOff = page.waitForResponse( /settings\/uninstall/ );
		await toggle.click();
		expect( ( await turningOff ).status() ).toBe( 200 );
		await expect( toggle ).not.toBeChecked();
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		expect( option( 'quelora_comments_delete_data_on_uninstall' ) ).toBe(
			'0'
		);
	} );

	test( 'turns push notifications on, makes the keys and rotates them only after confirming', async ( {
		page,
	} ) => {
		for ( const name of PUSH_OPTIONS ) {
			wp( [ 'option', 'delete', name ] );
		}
		/**
		 * The site's public VAPID key, as the widget gets it.
		 *
		 * @return {?string} The key.
		 */
		const publicKey = () =>
			JSON.parse( wp( [ 'option', 'get', 'quelora_comments_push' ] ) )
				.publicKey ?? null;

		await page.goto( `${ SETTINGS }&section=push` );
		const section = page.getByTestId( 'qlc-settings-push' );
		const toggle = page.getByTestId( 'qlc-settings-push-enabled' );
		const status = page.getByTestId( 'qlc-settings-push-key-status' );
		await expect( section ).toContainText( 'Offer push notifications' );
		await expect( toggle ).not.toBeChecked();
		await expect( status ).toHaveText(
			'No keys yet: they are made when push notifications are turned on.'
		);
		await expect(
			page.getByTestId( 'qlc-settings-push-count' )
		).toHaveText( 'Subscribed browsers: 0' );
		await expect(
			page.getByTestId( 'qlc-settings-push-rotate' )
		).toHaveCount( 0 );
		await expect(
			page.getByTestId( 'qlc-settings-push-test' )
		).toBeDisabled();

		// On at once, without Save: the site makes its keys; the private key is stored encrypted.
		const turningOn = page.waitForResponse( /settings\/push/ );
		await toggle.click();
		expect( ( await turningOn ).status() ).toBe( 200 );
		await expect( toggle ).toBeChecked();
		await expect( status ).toContainText( "The site's keys were made on" );
		const first = publicKey();
		expect( first ).toMatch( /^B[\w-]{86}$/ );
		const stored = wp( [
			'option',
			'get',
			'quelora_comments_push_private_key',
		] );
		expect( stored ).not.toBe( '' );
		expect( stored ).not.toContain( 'PRIVATE KEY' );
		// Without a subscription of the administrator's own, there is nothing to test.
		await expect(
			page.getByTestId( 'qlc-settings-push-test' )
		).toBeDisabled();
		await expect( section ).toContainText(
			'To send yourself a test, turn push notifications on here'
		);
		await page.reload();
		await expect( toggle ).toBeChecked();

		// Rotating asks first; Cancel keeps the keys.
		await page.getByTestId( 'qlc-settings-push-rotate' ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'Rotate the push keys?' );
		await expect( dialog ).toContainText( 'every subscription is removed' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toHaveCount( 0 );
		expect( publicKey() ).toBe( first );

		const rotating = page.waitForResponse( /settings\/push\/rotate/ );
		await page.getByTestId( 'qlc-settings-push-rotate' ).click();
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Rotate keys' } )
			.click();
		expect( ( await rotating ).status() ).toBe( 200 );
		await expect( page.getByText( 'New keys made.' ) ).toBeVisible();
		expect( publicKey() ).not.toBe( first );
		expect( publicKey() ).toMatch( /^B[\w-]{86}$/ );

		// Off keeps the keys.
		const turningOff = page.waitForResponse( /settings\/push/ );
		await toggle.click();
		expect( ( await turningOff ).status() ).toBe( 200 );
		await expect( toggle ).not.toBeChecked();
		await expect( status ).toContainText( "The site's keys were made on" );
	} );
} );
