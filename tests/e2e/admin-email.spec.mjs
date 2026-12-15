/**
 * Settings → E-mail notifications (task 4.12, decision D155): the preview shows, in a frame that runs no script, the
 * e-mail the site sends; switching the language shows it in that language; the test e-mail goes to the administrator's
 * own address and is that preview. The site's e-mails are caught before they are sent (`pre_wp_mail` in
 * tests/e2e/site/mu-plugin.php), so the test reads what `wp_mail()` was given.
 *
 * Tagged `@global-state`: the caught e-mails are a list the whole site shares. The administrator's test count is
 * removed afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { clearCaptures, mails } from './lib/services.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

const SECTION = `${ APP_PATH }&tab=settings&section=email`;

/** The administrator's recent tests (EmailSettingsController::TEST_META). */
const TEST_META = 'quelora_comments_email_tests';

test.describe( 'admin e-mail notifications', GLOBAL_STATE, () => {
	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
	} );

	test.afterAll( () => {
		wp( [ 'user', 'meta', 'delete', site().users.admin.login, TEST_META ] );
		clearCaptures();
	} );

	test( 'previews an e-mail, switches its language and sends it to the administrator', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const address = wp( [
			'user',
			'get',
			site().users.admin.login,
			'--field=user_email',
		] );
		clearCaptures();

		await page.goto( SECTION );
		const section = page.getByTestId( 'qlc-settings-email' );
		await expect( page.getByTestId( 'qlc-settings-heading' ) ).toHaveText(
			'E-mail notifications'
		);
		await expect( section ).toContainText( 'Branding' );

		// The reply e-mail in English first, in a frame that may not run scripts.
		const frame = page.getByTestId( 'qlc-settings-email-preview' );
		await expect( frame ).toHaveAttribute( 'sandbox', '' );
		await expect( frame ).toHaveAttribute( 'title', 'E-mail preview' );
		await expect(
			page.getByTestId( 'qlc-settings-email-subject' )
		).toHaveText( 'Subject: New comment' );
		const preview = page.frameLocator(
			'[data-testid="qlc-settings-email-preview"]'
		);
		await expect(
			preview.getByRole( 'heading', { name: 'New comment' } )
		).toBeVisible();
		await expect( preview.locator( 'strong' ) ).toHaveText(
			'sample_member'
		);
		await expect(
			preview.getByRole( 'link', { name: 'View reply' } )
		).toBeVisible();

		// Spanish: the server composes it again.
		const spanish = page.waitForResponse(
			( response ) =>
				/settings(%2F|\/)email(%2F|\/)preview/.test( response.url() ) &&
				/language=es/.test( response.url() )
		);
		await page.getByRole( 'combobox', { name: 'Language' } ).click();
		await page.getByRole( 'option', { name: 'Español' } ).click();
		expect( ( await spanish ).status() ).toBe( 200 );
		await expect(
			page.getByTestId( 'qlc-settings-email-subject' )
		).toHaveText( 'Subject: Nuevo comentario' );
		await expect(
			preview.getByRole( 'link', { name: 'Ver respuesta' } )
		).toBeVisible();
		await expect( frame ).toHaveAttribute( 'srcdoc', /<html lang="es"/ );
		const html = await frame.getAttribute( 'srcdoc' );
		expect( html ).not.toMatch( /<script/i );

		// The test e-mail: to the administrator only, the preview itself.
		const sending = page.waitForResponse(
			/settings(%2F|\/)email(%2F|\/)test/
		);
		await page.getByTestId( 'qlc-settings-email-test' ).click();
		const answer = await sending;
		expect( answer.status() ).toBe( 200 );
		expect( await answer.json() ).toEqual( {
			success: true,
			sent: true,
			to: address,
		} );
		await expect(
			page.getByTestId( 'qlc-settings-email-test-result' )
		).toContainText(
			`WordPress accepted the test e-mail for ${ address }`
		);

		const sent = mails();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].to ).toEqual( [ address ] );
		expect( sent[ 0 ].subject ).toBe( 'Nuevo comentario' );
		expect( sent[ 0 ].message ).toBe( html );
		expect( sent[ 0 ].queue ).toBe( false );
		expect( sent[ 0 ].headers ).toEqual(
			expect.arrayContaining( [
				'Content-Type: text/html; charset=UTF-8',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			] )
		);
		expect( recorded.errors ).toEqual( [] );
	} );
} );
