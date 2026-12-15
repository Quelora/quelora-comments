/**
 * Read abuse and scraping (task 6.9, decision D140): the site's own widget still loads and comments with the CORS
 * policy and the read limits on; a foreign `Origin` gets no `Access-Control-Allow-Origin` or `-Credentials` on the
 * plugin's namespace (the headers that let a page read the answer), while the site's own origin and core's routes
 * keep them; Settings → Access protection adds and removes block list
 * entries, and an entry that covers the browser's address answers 403 on the public API until it is removed.
 */
import { test, expect } from '@playwright/test';
import { GLOBAL_STATE, wp } from './lib/site.mjs';
import { logIn, openScreen } from './lib/admin.mjs';
import { Visitor } from './lib/browser.mjs';

const ACCESS = '&tab=settings&section=access';

const FOREIGN = 'https://evil.example';

/**
 * The CORS headers that let a page of another origin read an answer, by lowercase name. Core also sends
 * `Access-Control-Allow-Headers` and `-Expose-Headers` from the REST server itself; without an allowed origin they
 * grant nothing.
 *
 * @param {import('@playwright/test').APIResponse} response The answer.
 * @return {Object<string, string>} Its `access-control-allow-origin` and `-credentials` headers.
 */
function corsHeaders( response ) {
	return Object.fromEntries(
		Object.entries( response.headers() ).filter( ( [ name ] ) =>
			[
				'access-control-allow-origin',
				'access-control-allow-credentials',
			].includes( name )
		)
	);
}

test( 'the site’s own widget loads the thread and comments', async ( {
	browser,
} ) => {
	const reader = await Visitor.create( browser );
	await reader.openPost();
	await reader.openThread();
	expect( reader.errors ).toEqual( [] );
	await reader.context.close();

	const member = await Visitor.create( browser, 'a' );
	await member.logIn();
	await member.openPost();
	await member.openThread();
	const created = await member.send( `Read limits e2e ${ Date.now() }` );
	expect( created._id ).toMatch( /^[0-9a-f]{24}$/ );
	expect( member.foreignRequests() ).toEqual( [] );
	expect( member.errors ).toEqual( [] );
	await member.context.close();
} );

test( 'a foreign origin gets no CORS headers on the comment API', async ( {
	request,
	baseURL,
} ) => {
	const own = new URL( baseURL ).origin;
	const clientId = wp( [ 'option', 'get', 'quelora_client_id' ] );
	const config = ( origin ) =>
		request.get( '/wp-json/quelora/v1/config', {
			headers: { Origin: origin, 'X-Client-Id': clientId },
		} );
	const preflight = ( origin ) =>
		request.fetch( '/wp-json/quelora/v1/config', {
			method: 'OPTIONS',
			headers: {
				Origin: origin,
				'Access-Control-Request-Method': 'GET',
				'Access-Control-Request-Headers': 'x-client-id',
			},
		} );

	const foreign = await config( FOREIGN );
	expect( foreign.status() ).toBe( 200 );
	expect( corsHeaders( foreign ) ).toEqual( {} );
	expect( corsHeaders( await preflight( FOREIGN ) ) ).toEqual( {} );

	const ours = await config( own );
	expect( ours.status() ).toBe( 200 );
	expect( corsHeaders( ours ) ).toMatchObject( {
		'access-control-allow-origin': own,
		'access-control-allow-credentials': 'true',
	} );
	expect( corsHeaders( await preflight( own ) ) ).toMatchObject( {
		'access-control-allow-origin': own,
	} );

	// Core's own routes are left as WordPress serves them.
	const core = await request.get( '/wp-json/wp/v2/types/post', {
		headers: { Origin: FOREIGN },
	} );
	expect( core.headers()[ 'access-control-allow-origin' ] ).toBe( FOREIGN );
} );

test.describe( 'Settings → Access protection', GLOBAL_STATE, () => {
	test.afterEach( () => {
		wp( [ 'option', 'delete', 'quelora_comments_access' ] );
	} );

	test( 'adds and removes block list entries, and a blocked address gets 403', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await openScreen( page, ACCESS, 'qlc-settings-access' );
		await expect( page.getByTestId( 'qlc-settings-heading' ) ).toHaveText(
			'Access protection'
		);
		await expect( page.getByTestId( 'qlc-access-per-minute' ) ).toHaveValue(
			'300'
		);
		await expect( page.getByTestId( 'qlc-access-per-hour' ) ).toHaveValue(
			'6000'
		);
		await expect( page.getByTestId( 'qlc-access-empty' ) ).toBeVisible();

		// A range, normalised by the server; an invalid value is refused with its reason.
		await page
			.getByTestId( 'qlc-access-address' )
			.fill( '203.0.113.77/24' );
		await page.getByTestId( 'qlc-access-note' ).fill( 'e2e scraper' );
		await page.getByTestId( 'qlc-access-add' ).click();
		const entry = page.locator(
			'[data-testid="qlc-access-entry"][data-value="203.0.113.0/24"]'
		);
		await expect( entry ).toContainText( 'e2e scraper' );
		await page.getByTestId( 'qlc-access-address' ).fill( '10.0.0.0/4' );
		await page.getByTestId( 'qlc-access-add' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'CIDR range'
		);
		await expect( page.getByTestId( 'qlc-access-entry' ) ).toHaveCount( 1 );

		await page.reload();
		await expect( entry ).toBeVisible();

		// The browser's own address: the screen asks first, then the public API refuses it.
		const address = (
			await page.getByTestId( 'qlc-access-your-address' ).textContent()
		)
			.split( ': ' )
			.pop()
			.trim();
		expect( address ).not.toBe( '' );
		await page.getByTestId( 'qlc-access-address' ).fill( address );
		await page.getByTestId( 'qlc-access-add' ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toBeVisible();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-access-entry' ) ).toHaveCount( 2 );

		const clientId = wp( [ 'option', 'get', 'quelora_client_id' ] );
		const health = () =>
			page.request.get( '/wp-json/quelora/v1/config', {
				headers: { 'X-Client-Id': clientId },
			} );
		const blocked = await health();
		expect( blocked.status() ).toBe( 403 );
		expect( await blocked.json() ).toEqual( {
			message: 'Access from this address is blocked.',
		} );

		// Removed from the screen: the API answers again, and the range goes too.
		await page
			.locator(
				`[data-testid="qlc-access-entry"][data-value="${ address }"]`
			)
			.getByTestId( 'qlc-access-remove' )
			.click();
		await expect( page.getByTestId( 'qlc-access-entry' ) ).toHaveCount( 1 );
		expect( ( await health() ).status() ).toBe( 200 );
		await entry.getByTestId( 'qlc-access-remove' ).click();
		await expect( page.getByTestId( 'qlc-access-empty' ) ).toBeVisible();
	} );

	test( 'saves the read limits', async ( { page } ) => {
		await logIn( page, 'admin' );
		await openScreen( page, ACCESS, 'qlc-settings-access' );
		const save = page.getByTestId( 'qlc-access-limits-save' );
		await expect( save ).toBeDisabled();

		await page.getByTestId( 'qlc-access-per-minute' ).fill( '5' );
		await expect( save ).toBeDisabled();
		await page.getByTestId( 'qlc-access-per-minute' ).fill( '600' );
		await page.getByTestId( 'qlc-access-per-hour' ).fill( '0' );
		await save.click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'saved'
		);

		await page.reload();
		await expect( page.getByTestId( 'qlc-access-per-minute' ) ).toHaveValue(
			'600'
		);
		await expect( page.getByTestId( 'qlc-access-per-hour' ) ).toHaveValue(
			'0'
		);
	} );
} );
