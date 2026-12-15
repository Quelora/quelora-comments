/**
 * Site verification (decision D156, the portal's ADR 0058): an administrator pastes the token the Quelora portal
 * shows on the Cloud tab's Connection section, without any connection; a visitor then finds it in
 * `/.well-known/quelora-site-verification.txt` (plain text, never cached, not indexed) and in the home page's meta
 * tag; after Remove, the file is WordPress's 404 again and the tag is gone.
 *
 * Tagged `@global-state`: the token is a site option the home page shows. It is removed afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

const SECTION = `${ APP_PATH }&tab=cloud&section=connection`;

/** The option the tokens live in (OptionNames::SITE_VERIFICATION). */
const OPTION = 'quelora_comments_site_verification';

const FILE = '/.well-known/quelora-site-verification.txt';

/** A synthetic token in the portal's form: 32 bytes, base64url without padding. */
const TOKEN = 'e2eSiteVerification_Token-0123456789abcdef';

/**
 * Removes the stored tokens, whether or not there are any.
 */
function forgetTokens() {
	try {
		wp( [ 'option', 'delete', OPTION ] );
	} catch {
		// Nothing was stored.
	}
}

test.describe( 'admin site verification', GLOBAL_STATE, () => {
	test.beforeAll( forgetTokens );
	test.afterAll( forgetTokens );

	test( 'publishes a pasted token in the file and the home page until it is removed', async ( {
		page,
		request,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( SECTION );

		const card = page.getByTestId( 'qlc-cloud-site-verification' );
		await expect( card ).toHaveAttribute( 'data-status', 'none' );
		await expect(
			card.getByRole( 'heading', { name: 'Site verification' } )
		).toBeVisible();
		expect( ( await request.get( FILE ) ).status() ).toBe( 404 );

		// Every control of the card has a name.
		await expect(
			card.getByRole( 'textbox', {
				name: 'Token from the Quelora portal',
			} )
		).toBeVisible();
		await expect(
			card.getByRole( 'button', { name: 'Publish the token' } )
		).toBeDisabled();
		await expect(
			card.getByRole( 'link', { name: /opens in a new tab/ } )
		).toHaveCount( 2 );

		// A value that is not a token is refused in the page.
		const field = page.getByTestId( 'qlc-cloud-verification-token' );
		await field.fill( 'not a token' );
		await field.blur();
		await expect( card ).toContainText(
			'The token is 22 to 64 letters, digits'
		);

		await field.fill( ` ${ TOKEN } ` );
		const saved = page.waitForResponse(
			( response ) =>
				/site-verification/.test( response.url() ) &&
				response.request().method() === 'PUT'
		);
		await page.getByTestId( 'qlc-cloud-verification-save' ).click();
		expect( ( await saved ).status() ).toBe( 200 );
		await expect( card ).toHaveAttribute( 'data-status', 'pasted' );
		await expect(
			page.getByTestId( 'qlc-cloud-verification-published' )
		).toHaveText( TOKEN );
		await expect(
			page.getByTestId( 'qlc-cloud-verification-status' )
		).toContainText( 'The pasted token is published until' );

		// The two addresses the card names serve the proof to a visitor.
		const fileUrl = await page
			.getByTestId( 'qlc-cloud-verification-file' )
			.getAttribute( 'href' );
		const pageUrl = await page
			.getByTestId( 'qlc-cloud-verification-page' )
			.getAttribute( 'href' );
		expect( new URL( fileUrl ).pathname ).toBe( FILE );
		const file = await request.get( fileUrl );
		expect( file.status() ).toBe( 200 );
		expect( await file.text() ).toBe( `${ TOKEN }\n` );
		expect( file.headers()[ 'content-type' ] ).toBe(
			'text/plain; charset=utf-8'
		);
		expect( file.headers()[ 'cache-control' ] ).toBe( 'no-store' );
		expect( file.headers()[ 'x-robots-tag' ] ).toBe( 'noindex' );
		const home = await ( await request.get( pageUrl ) ).text();
		expect( home ).toContain(
			`<meta name="quelora-site-verification" content="${ TOKEN }">`
		);

		// Remove: both are gone.
		await card
			.getByRole( 'button', { name: 'Remove the pasted token' } )
			.click();
		await expect( card ).toHaveAttribute( 'data-status', 'none' );
		await expect(
			page.getByTestId( 'qlc-cloud-verification-remove' )
		).toHaveCount( 0 );
		expect( ( await request.get( fileUrl ) ).status() ).toBe( 404 );
		expect( await ( await request.get( pageUrl ) ).text() ).not.toContain(
			'quelora-site-verification'
		);
		expect( recorded.errors ).toEqual( [] );
	} );
} );
