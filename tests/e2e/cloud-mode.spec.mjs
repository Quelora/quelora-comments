/**
 * The widget in cloud mode (stages 5.3 and 5.7, specs/cloud-mode.md §5 and §6.5): the site moves to the mock cloud
 * (the PHPUnit suites' double, answering in WordPress, tests/e2e/site/mu-plugin.php) as an administrator does it with
 * WP-CLI (`wp quelora-comments mode start`, `export --wait`, `handover`, `test`, `switch cloud`), and back (`switch
 * local`, which needs the acknowledgement that the cloud's data is not imported). The browser's requests to the cloud
 * public API are answered here.
 *
 * - While the site is in cloud mode its own public API is closed (503), so a page loaded before the switch cannot
 *   write into the frozen local tables.
 *
 * - In local mode the widget boots on the page's configuration and does not store it (decision D143); in cloud mode it
 *   fetches the cloud's `/config`, with the site's `cid`, and back in local mode it uses the page's configuration
 *   again and drops the cloud's stored copy.
 * - The page stays the same for every visitor, without a token, a nonce or a secret.
 * - The token is signed with the cloud widget secret, without the e-mail address, and the first one queues the
 *   member's profile sync, which the queue sends to the cloud.
 *
 * It switches the whole site, so it runs with the tests of the site's shared state, alone (GLOBAL_STATE).
 */
import { createHmac } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { MINT_PATH, Visitor, withoutNonceUrl } from './lib/browser.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** The mock cloud's public API (tests/unit/Doubles/MockCloud.php). */
const CLOUD_API = 'https://cloud-api.example.test';

/** The mock cloud's widget secret, with which cloud tokens are signed. */
const WIDGET_SECRET = 'synthetic-mock-cloud-widget-secret';

/**
 * The cloud's `/config` for the site after the switch set its login values: the shape of the cloud's
 * `getClientWidgetConfig`.
 *
 * @param {string} origin The site's origin.
 * @return {Object} The body.
 */
function cloudConfig( origin ) {
	return {
		login: {
			queloraSession: false,
			providers: [],
			baseUrl: '',
			loginUrl: `${ origin }/wp-login.php`,
			logoutUrl: `${ origin }/wp-login.php?action=logout`,
			providerDetails: {},
		},
		captcha: { enabled: false, provider: '', siteKey: '' },
		geolocation: { enabled: false, provider: 'none', apiKey: '' },
		authWidget: {},
		language: {},
		entityConfig: {},
		features: {},
		audio: {},
		comments: { allowGif: false },
		vapid: { publicKey: null },
		nostr: { relays: [] },
		// The cloud lists modules of its own builds, which the plugin does not ship.
		plugins: {
			ui: [ { name: 'Survey', path: '../enterprise/survey/survey.js' } ],
			worker: [
				{
					name: 'ActivitiesWorkerDB',
					path: '../enterprise/sse/worker/notifications/activitiesWorker.db.js',
				},
			],
		},
	};
}

/**
 * The claims of a token, after checking its signature with the secret.
 *
 * @param {string} token  The JWT.
 * @param {string} secret The HMAC key.
 * @return {Object} The claims.
 */
function verified( token, secret ) {
	const [ header, payload, signature ] = token.split( '.' );
	const expected = createHmac( 'sha256', secret )
		.update( `${ header }.${ payload }` )
		.digest( 'base64url' );
	expect( signature, 'Signed with the cloud widget secret.' ).toBe(
		expected
	);
	return JSON.parse( Buffer.from( payload, 'base64url' ).toString() );
}

/**
 * What the plugin prints in a post's page: the inline configuration and the loader.
 *
 * @param {string} html The page.
 * @return {string[]} Both scripts.
 */
function pluginScripts( html ) {
	return [
		// The configuration, the enqueued loader's inline script, then the loader file.
		/<script[^>]* id=["']quelora-comments-loader-js-before["'][^>]*>[\s\S]*?<\/script>/,
		/<script(?=[^>]* id=["']quelora-comments-loader-js["'])[^>]* src=["'][^"']*\/src\/Frontend\/loader\.js\?ver=[^"']*["'][^>]*><\/script>/,
	].map( ( pattern ) => {
		const match = html.match( pattern );
		expect( match, `${ pattern } in the page` ).not.toBeNull();
		return match[ 0 ];
	} );
}

/**
 * Runs WP-CLI; a failure's message also carries what the command printed on its standard output.
 *
 * @param {string[]} args The arguments.
 * @return {string} The output.
 */
function wpExplained( args ) {
	try {
		return wp( args );
	} catch ( error ) {
		throw new Error( `${ error.message }\n${ error.stdout ?? '' }` );
	}
}

/**
 * Opens the post and scrolls to the anchor, which loads the widget.
 *
 * @param {Visitor} visitor The visitor.
 */
async function openPost( visitor ) {
	await visitor.page.goto( visitor.post.url );
	await visitor.page
		.locator( '[data-entity-anchor]' )
		.scrollIntoViewIfNeeded();
}

test(
	'switching modes moves the widget to the cloud configuration and back',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { users } = site();
		const member = await Visitor.create( browser, 'a' );
		const anonymous = await Visitor.create( browser );
		const cloudRequests = [];
		await member.context.route( `${ CLOUD_API }/**`, ( route ) => {
			const request = route.request();
			const path = new URL( request.url() ).pathname;
			cloudRequests.push( { path, headers: request.headers() } );
			return path === '/config'
				? route.fulfill( { json: cloudConfig( member.origin ) } )
				: route.fulfill( {
						status: 503,
						json: { message: 'Mock cloud.' },
					} );
		} );

		const missingModules = [];
		member.context.on( 'request', ( request ) => {
			if ( request.url().includes( '/widget/enterprise/' ) ) {
				missingModules.push( request.url() );
			}
		} );

		// Local mode: the widget boots on the page's configuration and does not store it.
		await member.logIn();
		await member.openPost();
		expect(
			await member.page.evaluate( () =>
				window.localStorage.getItem( 'ql_widget_config' )
			),
			"The page's configuration is not stored."
		).toBeNull();
		const local = await member.page.evaluate( () => window.QUELORA_CONFIG );
		expect( local.bootstrapConfig ).toBeTruthy();

		wp( [ 'option', 'update', 'quelora_e2e_cloud', '1' ] );
		try {
			const connected = JSON.parse(
				wp( [
					'eval-file',
					'tests/e2e/site/cloud.php',
					'connect',
					users.admin.login,
				] )
					.split( '\n' )
					.pop()
			);
			expect(
				connected,
				'Connect sets the login and CORS values.'
			).toEqual( { applied: true } );

			// The move, step by step; the switch refuses until the checklist has no blocker.
			expect( () =>
				wp( [ 'quelora-comments', 'mode', 'switch', 'cloud' ] )
			).toThrow( /not_migrating/ );
			expect( wp( [ 'quelora-comments', 'mode', 'start' ] ) ).toContain(
				'Mode: migrating'
			);
			const exported = wp( [
				'quelora-comments',
				'mode',
				'export',
				'--wait',
			] );
			const sha256 = exported.match( /SHA-256 ([0-9a-f]{64})/ )?.[ 1 ];
			expect( sha256, exported ).toBeTruthy();
			expect(
				wp( [
					'quelora-comments',
					'mode',
					'handover',
					`--sha256=${ sha256 }`,
				] )
			).toContain( 'Hand-over confirmed' );
			expect(
				wpExplained( [
					'quelora-comments',
					'mode',
					'test',
					`--user=${ users.admin.login }`,
				] )
			).toContain( 'The connection works' );
			expect(
				wpExplained( [ 'quelora-comments', 'mode', 'switch', 'cloud' ] )
			).toContain( 'Mode: cloud' );

			// The site's own public API is closed: a page still open on the local configuration cannot write.
			const closed = await member.context.request.get(
				`${ local.apiUrl }/posts/e2e-closed/thread`,
				{ headers: { 'X-Client-Id': local.cid } }
			);
			expect( closed.status() ).toBe( 503 );
			expect( closed.headers()[ 'cache-control' ] ).toContain(
				'no-store'
			);

			// Cloud mode: the widget fetches the cloud's configuration.
			const minted = member.page.waitForResponse(
				( response ) =>
					response.url().endsWith( MINT_PATH ) &&
					response.request().method() === 'POST'
			);
			await openPost( member );
			const config = await member.page.evaluate(
				() => window.QUELORA_CONFIG
			);
			expect( config.apiUrl ).toBe( CLOUD_API );
			expect( config.cid ).toBe( local.cid );
			expect( config.bootstrapConfig ).toBeUndefined();
			expect( config.configVersion ).toMatch( /-cloud-[0-9a-f]{8}$/ );
			expect( config.overrides.login.loginUrl ).toBe(
				`${ member.origin }/wp-login.php`
			);
			await expect
				.poll(
					() =>
						cloudRequests.filter( ( r ) => r.path === '/config' )
							.length
				)
				.toBe( 1 );
			expect(
				cloudRequests.find( ( r ) => r.path === '/config' ).headers[
					'x-client-id'
				]
			).toBe( local.cid );

			const { data } = await ( await minted ).json();
			const claims = verified( data.token, WIDGET_SECRET );
			expect( claims.author ).toBe( data.sub );
			expect( claims.uid ).toBe( users.a.id );
			expect( claims.iss ).toBe( CLOUD_API );
			expect( claims ).not.toHaveProperty( 'email' );

			// The first token queued the member's profile sync; the queue sends it.
			wp( [ 'cron', 'event', 'run', 'quelora_comments_run_jobs' ] );
			const synced = JSON.parse(
				wp( [
					'eval-file',
					'tests/e2e/site/cloud.php',
					'synced',
					String( users.a.id ),
				] )
					.split( '\n' )
					.pop()
			);
			expect( synced[ local.cid ] ).toHaveProperty( 'syncedAt' );
			// The same run sent the switch's backfill (posts and users): no sync job waits or failed.
			const sync = JSON.parse(
				wp( [
					'eval-file',
					'tests/e2e/site/cloud.php',
					'sync-status',
					users.admin.login,
				] )
					.split( '\n' )
					.pop()
			);
			expect( sync ).toMatchObject( {
				paused: null,
				pending: 0,
				retrying: 0,
				failed: 0,
			} );

			// The page is still the same for everyone, and holds no credential.
			const forAnonymous = pluginScripts(
				await (
					await anonymous.context.request.get( member.post.url )
				).text()
			);
			const forMember = pluginScripts(
				await (
					await member.context.request.get( member.post.url )
				).text()
			);
			expect( forMember ).toEqual( forAnonymous );
			const scripts = forMember.join( '\n' );
			expect( scripts ).toContain( 'cloud-api.example.test' );
			expect( scripts ).not.toMatch( /eyJ[\w-]+\.[\w-]+\.[\w-]+/ );
			expect( withoutNonceUrl( scripts ) ).not.toMatch( /nonce/i );
			expect( scripts ).not.toContain( WIDGET_SECRET );
			expect( scripts ).not.toContain( users.a.login );

			expect(
				missingModules,
				"The vendored build's modules, not the cloud's list."
			).toEqual( [] );

			// Back to local mode, once the administrator accepts that the cloud's data is not imported: the page's
			// configuration applies again, without the cloud, on the site's own data.
			expect( () =>
				wp( [ 'quelora-comments', 'mode', 'switch', 'local' ] )
			).toThrow( /cloud_data_not_imported/ );
			expect(
				wp( [
					'quelora-comments',
					'mode',
					'switch',
					'local',
					'--acknowledge=cloud_data_not_imported',
				] )
			).toContain( 'Mode: local' );
			await openPost( member );
			await member.waitForBar();
			const back = await member.page.evaluate(
				() => window.QUELORA_CONFIG
			);
			expect( back.apiUrl ).toBe( local.apiUrl );
			expect( back.bootstrapConfig ).toBeTruthy();
			expect(
				cloudRequests.filter( ( r ) => r.path === '/config' ).length,
				"The page's configuration, not the cloud's."
			).toBe( 1 );
			expect(
				await member.page.evaluate( () =>
					window.localStorage.getItem( 'ql_widget_config' )
				),
				"The cloud's stored configuration is dropped."
			).toBeNull();
		} finally {
			wp( [
				'eval-file',
				'tests/e2e/site/cloud.php',
				'disconnect',
				users.admin.login,
			] );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud' ] );
			await member.close();
			await anonymous.close();
		}
	}
);
