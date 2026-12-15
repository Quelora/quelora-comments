/**
 * The setup alert, the comment defaults and the post form (specs/admin-ui-porting.md T10, T11; specs/admin-api.md
 * S2, P2, P3; decisions D117, D119, D147): no status card; one alert on Settings and on the Dashboard while an
 * essential item is missing (the optional features never make it), linking to the item's section and to the setup
 * wizard, and nothing once the setup is complete; a defaults save keeps the GIF switch (C9) and a failed one says it
 * was the defaults, and the post form's dialog shows its tabs in both variants. Settings this file changes are put
 * back afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, KITCHEN_SINK, logIn, record } from './lib/admin.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

const SETTINGS = `${ APP_PATH }&tab=settings`;

/** Options the tests change, and their values before. */
const OPTIONS = [
	'quelora_settings',
	'quelora_post_config',
	'quelora_comments_description',
];
const saved = {};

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

test.describe(
	'admin setup alert, comment defaults and post form',
	GLOBAL_STATE,
	() => {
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

		test.beforeEach( async ( { page } ) => {
			await logIn( page, 'admin' );
		} );

		/**
		 * Answers S1 with the saved settings changed: while `state.missing` is false, the content sources done and
		 * every optional feature off; then no content sources (selector mode without a selector) and every optional
		 * feature on.
		 *
		 * @param {import('@playwright/test').Page} page  The page.
		 * @param {{ missing: boolean }}            state Whether the essential item is missing.
		 */
		async function routeSetup( page, state ) {
			await page.route( /\/admin\/user\/clients/, async ( route ) => {
				const response = await route.fetch();
				const body = await response.json();
				const config = body.clients[ 0 ].config;
				const { missing } = state;
				Object.assign( config, {
					entityConfig: {
						...config.entityConfig,
						selector: missing ? '' : config.entityConfig?.selector,
						interactionPlacement: {
							...config.entityConfig?.interactionPlacement,
							deterministic: ! missing,
						},
					},
					authWidget: { ...config.authWidget, enabled: missing },
					captcha: { ...config.captcha, enabled: missing },
					moderation: { ...config.moderation, enabled: missing },
					toxicity: { ...config.toxicity, enabled: missing },
					translation: { ...config.translation, enabled: missing },
				} );
				await route.fulfill( { response, json: body } );
			} );
		}

		test( 'a complete setup shows no setup alert and no status card, whatever the optional features', async ( {
			page,
		} ) => {
			const recorded = record( page );
			await routeSetup( page, { missing: false } );

			await page.goto( SETTINGS );
			await expect(
				page.getByTestId( 'qlc-settings-panel' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-settings-run-wizard' )
			).toHaveText( 'Run the setup wizard' );
			await expect( page.getByTestId( 'qlc-setup-alert' ) ).toHaveCount(
				0
			);
			// The cloud dashboard's status card is gone (D147): the optional features' state is in their sections.
			for ( const gone of [
				'qlc-setup-card',
				'qlc-setup-toggle',
				'qlc-setup-count',
				'qlc-setup-health',
				'qlc-setup-complete',
			] ) {
				await expect( page.getByTestId( gone ) ).toHaveCount( 0 );
			}
			await expect( page.getByText( 'Setup complete' ) ).toHaveCount( 0 );

			// The Dashboard reads the settings too, and shows nothing about the setup.
			const loaded = page.waitForResponse( /\/admin\/user\/clients/ );
			await page.goto( APP_PATH );
			await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
			await loaded;
			await expect(
				page.getByTestId( 'qlc-dashboard-usage' )
			).toBeVisible();
			await expect( page.getByTestId( 'qlc-setup-alert' ) ).toHaveCount(
				0
			);
			expect( recorded.errors ).toEqual( [] );
		} );

		test( 'a missing essential item shows one alert on Settings and on the Dashboard, linking to its section and the wizard', async ( {
			page,
		} ) => {
			const recorded = record( page );
			await routeSetup( page, { missing: true } );
			const alert = page.getByTestId( 'qlc-setup-alert' );
			const sources = page.getByTestId(
				'qlc-setup-alert-content_sources'
			);

			// Settings: the alert names the item; the wizard is the header's link, not repeated in the alert.
			await page.goto( `${ SETTINGS }&section=captcha` );
			await expect( alert ).toHaveCount( 1 );
			await expect( alert ).toContainText(
				'Setup is not complete. Still to configure: Content sources'
			);
			await expect(
				page.getByTestId( 'qlc-setup-alert-wizard' )
			).toHaveCount( 0 );
			await expect(
				page.getByTestId( 'qlc-settings-run-wizard' )
			).toBeVisible();
			// Every optional feature is on, and none is listed: only essential items make the alert.
			for ( const optional of [
				'CAPTCHA',
				'Auto-translation',
				'Identity widget',
			] ) {
				await expect( alert ).not.toContainText( optional );
			}
			await sources.click();
			await expect( page ).toHaveURL( /[?&]section=entity\b/ );
			await expect(
				page.getByTestId( 'qlc-settings-tab-entity' )
			).toHaveAttribute( 'aria-current', 'page' );
			await expect(
				page.getByTestId( 'qlc-settings-heading' )
			).toBeFocused();

			// Dashboard: the same alert, a real link to the section, and the wizard.
			await page.goto( APP_PATH );
			await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
			await expect( alert ).toHaveCount( 1 );
			await expect( sources ).toHaveAttribute(
				'href',
				/[?&]tab=settings&section=entity$/
			);
			await page.getByTestId( 'qlc-setup-alert-wizard' ).click();
			await expect( page ).toHaveURL( /[?&]tab=setup\b/ );
			await expect(
				page.getByTestId( 'qlc-setup-wizard' )
			).toBeVisible();
			await page.goto( APP_PATH );
			await sources.click();
			await expect( page ).toHaveURL( /[?&]section=entity\b/ );
			await expect(
				page.getByTestId( 'qlc-settings-heading' )
			).toHaveText( /\S/ );
			expect( recorded.errors ).toEqual( [] );
		} );

		test( 'saving the comment defaults keeps the GIF switch and saves auto-translation', async ( {
			page,
		} ) => {
			wp( [
				'option',
				'update',
				'quelora_post_config',
				JSON.stringify( {
					limits: { comment_text: 200, reply_text: 200 },
					comments: { allowGif: true },
				} ),
			] );
			await page.goto( `${ SETTINGS }&section=defaults` );
			const defaults = page.getByTestId( 'qlc-settings-defaults' );
			await expect( defaults.getByRole( 'tab' ) ).toHaveText( [
				'Comments',
				'Advanced',
			] );
			const limit = defaults.getByLabel( 'Comment text limit' );
			await expect( limit ).toHaveValue( '200' );

			// The form's own checks run first, from any section: the save opens the defaults with the problem.
			await limit.fill( '20' );
			await page.getByTestId( 'qlc-settings-tab-giphy' ).click();
			await expect( defaults ).toHaveCount( 0 );
			await page.getByTestId( 'qlc-settings-save' ).click();
			await expect( page ).toHaveURL( /[?&]section=defaults\b/ );
			await expect(
				page.getByTestId( 'qlc-post-form-error' )
			).toBeVisible();
			await expect( limit ).toHaveValue( '20' );
			await expect(
				page.getByTestId( 'qlc-settings-heading' )
			).toBeFocused();

			await limit.fill( '300' );
			// Auto-translation is a comment default too (decision D83).
			await defaults.getByLabel( 'Auto translate' ).check();

			// A server error on the defaults says it was the defaults, with the server's reason; nothing is lost.
			const update = /\/admin\/client\/update-cid/;
			await page.route( update, ( route ) =>
				route.fulfill( {
					status: 400,
					json: {
						error: "'comment_text' in limits must be a non-negative number",
					},
				} )
			);
			await page.getByTestId( 'qlc-settings-save' ).click();
			await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
				"The comment defaults could not be saved: 'comment_text' in limits must be a non-negative number"
			);
			await expect(
				page.getByTestId( 'qlc-settings-unsaved' )
			).toHaveText( 'You have unsaved changes.' );
			await expect( limit ).toHaveValue( '300' );
			await page.unroute( update );

			// Saved, it says the settings are saved, not the old dialog's "general comment configuration".
			await page.getByTestId( 'qlc-settings-save' ).click();
			await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
				'Settings saved.'
			);
			// The section stays open, with nothing left to save.
			await expect( defaults ).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-post-form-error' )
			).toHaveCount( 0 );
			await expect(
				page.getByTestId( 'qlc-settings-unsaved' )
			).toHaveText( '' );

			const stored = JSON.parse( option( 'quelora_post_config' ) );
			expect( stored.limits.comment_text ).toBe( 300 );
			expect( stored.comments ).toEqual( { allowGif: true } );
			expect( stored.language ).toEqual( {
				post_language: 'en',
				auto_translate: true,
			} );

			await page.reload();
			await expect(
				defaults.getByLabel( 'Comment text limit' )
			).toHaveValue( '300' );
			await expect(
				defaults.getByLabel( 'Auto translate' )
			).toBeChecked();
			await page.goto( `${ SETTINGS }&section=giphy` );
			await expect(
				page.getByRole( 'checkbox', { name: /GIF/ } )
			).toBeChecked();
		} );

		test( 'the post form shows its tabs in the admin and editor variants @kitchen-sink', async ( {
			page,
		} ) => {
			const recorded = record( page );
			await page.goto( KITCHEN_SINK );

			await page.getByTestId( 'qlc-sample-post-admin' ).click();
			let modal = page.getByTestId( 'qlc-post-modal' );
			await expect( modal ).toBeVisible();
			await expect( modal.getByRole( 'tab' ) ).toHaveText( [
				'General',
				'Comments',
				'Audio',
				'Advanced',
			] );
			await expect( modal.getByLabel( /^Entity ID/ ) ).toBeVisible();
			await expect( modal.getByLabel( /^Title/ ) ).toHaveValue(
				'Kitchen sink sample post'
			);
			await expect( modal.getByLabel( 'Tags' ) ).toHaveValue(
				'sample, kitchen-sink'
			);

			await page.getByTestId( 'qlc-post-tab-comments' ).click();
			const replies = page.getByTestId( 'qlc-post-allow_replies' );
			await expect( replies ).toBeVisible();
			await page.getByTestId( 'qlc-post-allow_comments' ).click();
			await expect( replies ).toHaveCount( 0 );
			await expect( modal.getByLabel( 'Edit time limit' ) ).toBeVisible();

			await page.getByTestId( 'qlc-post-tab-advanced' ).click();
			await expect( modal.getByText( 'Publishing' ) ).toHaveCount( 0 );
			await modal.getByLabel( 'Enable content moderation' ).check();
			await expect(
				modal.getByLabel( 'Moderation Instructions' )
			).toBeVisible();
			await page.getByTestId( 'qlc-post-cancel' ).click();
			await expect( modal ).toHaveCount( 0 );

			await page.getByTestId( 'qlc-sample-post-editor' ).click();
			modal = page.getByTestId( 'qlc-post-modal' );
			await expect( modal.getByRole( 'tab' ) ).toHaveText( [
				'General',
				'Comments',
				'Audio',
				'Advanced',
			] );
			for ( const hidden of [
				/^Entity ID/,
				/^Title/,
				/^Description/,
				/^Link/,
				'Category',
				'Tags',
			] ) {
				await expect( modal.getByLabel( hidden ) ).toHaveCount( 0 );
			}
			await expect(
				modal.locator( 'label', { hasText: 'Visibility' } )
			).toBeVisible();
			await expect(
				modal.locator( 'label', { hasText: 'Post language' } )
			).toBeVisible();
			await expect( modal.getByLabel( 'Auto translate' ) ).toBeVisible();
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toHaveCount( 0 );
			expect( recorded.errors ).toEqual( [] );
		} );
	}
);
