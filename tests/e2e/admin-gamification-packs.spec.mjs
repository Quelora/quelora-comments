/**
 * Gamification packs in the admin (task 7.5, specs/gamification.md §6.13, §7): on a host whose upload limit is
 * smaller than the pack, the file goes up in slices; an upload cut off half way is still there after a reload and
 * goes on from where it stopped; the import runs as a job and ends in a report of the items added, updated and
 * skipped (each with its reason) and of the images; importing the same pack again first lists the shop items it
 * overwrites and waits for the administrator to accept, then changes nothing; a malicious pack
 * and an address that is not public https are refused with their reason in the administrator's language; WP-CLI
 * imports a pack in the foreground. The section works with the keyboard, in dark mode and right to left.
 *
 * With QUELORA_E2E_LARGE_PACK set to a pack file (the 210 MB reference pack of avatar frames), one more test imports
 * it through the screen on a host whose upload limit is 64 MB, as task 7.5 accepts it.
 *
 * Turning gamification on, the import and the host's limit are site-wide: the tests run with the `@global-state`
 * ones. The items and images they add are removed afterwards, and the list of imported packs restored.
 */
import {
	copyFileSync,
	mkdirSync,
	statSync,
	unlinkSync,
	writeFileSync,
} from 'node:fs';
import { randomBytes } from 'node:crypto';
import { relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import {
	APP_PATH,
	logIn,
	lowContrast,
	openScreen,
	overflow,
	record,
	ROOT,
} from './lib/admin.mjs';
import { frame, pack, png } from './lib/packs.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** The plugin's folder, where WP-CLI runs (tests/e2e/lib/site.mjs). */
const PLUGIN = fileURLToPath( new URL( '../../', import.meta.url ) );

/** The section's address. */
const PACKS = '&tab=gamification&section=packs';

/** The option that lists the imported packs (src/Extensions/Gamification/Packs/PackImportJob.php). */
const PACKS_OPTION = 'quelora_gamification_packs';

/** The host's upload limit the suite sets (tests/e2e/site/mu-plugin.php). */
const LIMIT_OPTION = 'quelora_e2e_upload_limit';

/** The reference pack, when the run has it. */
const LARGE_PACK = process.env.QUELORA_E2E_LARGE_PACK || '';

/** Chunk requests of the upload, under either form of the REST address. */
const CHUNK = /shop(\/|%2F)import(\/|%2F)uploads(\/|%2F)chunk/;

/**
 * A request to the admin API as the logged-in administrator of the page, with the REST nonce.
 *
 * @param {import('@playwright/test').Page} page   The administrator's page, on the plugin's screen.
 * @param {string}                          method HTTP method.
 * @param {string}                          path   Path under the admin API.
 * @param {Object}                          [body] JSON body.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
function asAdmin( page, method, path, body ) {
	return page.evaluate(
		async ( { verb, route, json } ) => {
			const { restRoot, nonce } = window.QueloraCommentsAdmin;
			const response = await window.fetch( restRoot + route, {
				method: verb,
				headers: {
					'X-WP-Nonce': nonce,
					'Content-Type': 'application/json',
				},
				body: json ? JSON.stringify( json ) : undefined,
			} );
			return { status: response.status, body: await response.json() };
		},
		{ verb: method, route: path, json: body }
	);
}

/**
 * Sets the WordPress language of the right-to-left administrator (tests/e2e/site/setup.php).
 *
 * @param {string} locale A WordPress locale, or an empty string for the site's.
 */
function setLocale( locale ) {
	wp( [
		'user',
		'meta',
		'update',
		site().users[ 'admin-rtl' ].login,
		'locale',
		locale,
	] );
}

/**
 * Sets the host's upload limit, or removes it.
 *
 * @param {number} bytes The limit, 0 for none.
 */
function setUploadLimit( bytes ) {
	if ( bytes > 0 ) {
		wp( [ 'option', 'update', LIMIT_OPTION, String( bytes ) ] );
	} else {
		wp( [ 'option', 'delete', LIMIT_OPTION ] );
	}
}

/**
 * Runs the job queue until the import has ended or waits for a confirmation, and waits for the screen to show it.
 *
 * @param {import('@playwright/test').Page} page    The administrator's page.
 * @param {number}                          [limit] How long to wait, in milliseconds.
 */
async function runImport( page, limit = 60 * 1000 ) {
	const ended = page.locator(
		[ 'done', 'failed', 'review' ]
			.map(
				( status ) =>
					`[data-testid="qlc-gamification-packs"][data-status="${ status }"]`
			)
			.join( ', ' )
	);
	await expect
		.poll(
			async () => {
				if ( ( await ended.count() ) > 0 ) {
					return true;
				}
				runJobs();
				return ( await ended.count() ) > 0;
			},
			{ timeout: limit, intervals: [ 1000, 2000, 3000 ] }
		)
		.toBe( true );
}

/**
 * Chooses a file with the keyboard: the button opens the file dialog, which gets the file.
 *
 * @param {import('@playwright/test').Page} page  The administrator's page.
 * @param {Object|string}                   files What the dialog chooses: a path, or `{name, mimeType, buffer}`.
 */
async function chooseWithKeyboard( page, files ) {
	const choose = page.getByTestId( 'qlc-gamification-packs-choose' );
	await choose.focus();
	const [ dialog ] = await Promise.all( [
		page.waitForEvent( 'filechooser' ),
		page.keyboard.press( 'Enter' ),
	] );
	await dialog.setFiles( files );
	await expect(
		page.getByTestId( 'qlc-gamification-packs-chosen' )
	).toBeVisible();
}

test.describe( 'gamification packs in the admin', GLOBAL_STATE, () => {
	test.describe.configure( { mode: 'serial', timeout: 180 * 1000 } );

	/** @type {import('@playwright/test').Page} */
	let admin;
	/** @type {Set<string>} The items that were there before. */
	let before = new Set();
	/** @type {boolean} Whether gamification was on. */
	let wasOn = false;
	/** @type {?string} The list of imported packs as it was, JSON. */
	let storedPacks = null;
	const stamp = Date.now();
	const names = [
		`E2E pack frame A ${ stamp }`,
		`E2E pack frame B ${ stamp }`,
		`E2E pack color ${ stamp }`,
	];
	const shade = stamp % 200;
	const manifest = {
		version: '1.0',
		pack: {
			id: `e2e-${ stamp }`,
			name: `E2E pack ${ stamp }`,
			version: '1.0.0',
			author: 'Quelora e2e',
			license: 'CC0-1.0',
		},
		items: [
			frame( names[ 0 ], 'a.png', 15 ),
			frame( names[ 1 ], 'b.png', 25 ),
			{
				name: names[ 2 ],
				effectType: 'NICKNAME_COLOR',
				type: 'PERMANENT',
				category: 'COSMETIC',
				priceCoins: 5,
				// Every item names its two images (§7.1), even one that shows none.
				assetFile: 'b.png',
				thumbFile: 'thumbs/b.png',
				metadata: { value: '#1E88E5' },
			},
			// No price: skipped, with its reason.
			{
				...frame( `E2E pack broken ${ stamp }`, 'a.png' ),
				priceCoins: null,
			},
			// An image the pack does not hold: skipped too.
			frame( `E2E pack missing ${ stamp }`, 'none.png' ),
		],
	};
	// Random bytes do not compress: the pack is larger than the host's limit of 1 MB.
	const good = pack(
		manifest,
		{
			'a.png': png( shade ),
			'b.png': png( shade + 20 ),
			'thumbs/a.png': png( shade + 40, 8 ),
			'thumbs/b.png': png( shade + 50, 8 ),
			'notes.bin': randomBytes( 2_400_000 ),
		},
		[]
	);
	const evil = pack( { version: '1.0', items: [] }, {}, [
		{ name: 'assets/a.png', type: '2', link: '/etc/passwd' },
	] );

	test.beforeAll( async ( { browser } ) => {
		admin = await ( await browser.newContext() ).newPage();
		await logIn( admin, 'admin' );
		await admin.goto( APP_PATH );
		const config = await asAdmin( admin, 'GET', 'gamification/config' );
		wasOn = Boolean( config.body?.enabled );
		await asAdmin( admin, 'PUT', 'gamification/config', {
			enabled: true,
		} );
		const items = await asAdmin( admin, 'GET', 'gamification/shop/items' );
		before = new Set( ( items.body ?? [] ).map( ( item ) => item._id ) );
		try {
			storedPacks = wp( [
				'option',
				'get',
				PACKS_OPTION,
				'--format=json',
			] );
		} catch {
			storedPacks = null;
		}
		// A finished import of an earlier run would show its report.
		await asAdmin( admin, 'DELETE', 'gamification/shop/import' );
		setUploadLimit( 1024 * 1024 );
	} );

	test.afterAll( async () => {
		setUploadLimit( 0 );
		setLocale( '' );
		if ( admin ) {
			await admin.goto( APP_PATH );
			await asAdmin( admin, 'DELETE', 'gamification/shop/import' );
			const items = await asAdmin(
				admin,
				'GET',
				'gamification/shop/items'
			);
			const images = [];
			for ( const item of items.body ?? [] ) {
				if ( ! before.has( item._id ) ) {
					images.push(
						item.metadata?.assetUrl,
						item.metadata?.thumbnailUrl
					);
					await asAdmin(
						admin,
						'DELETE',
						`gamification/shop/items/${ item._id }`
					);
				}
			}
			// The images of the removed items, which an import would collect only a day later.
			const paths = images.filter(
				( path ) =>
					typeof path === 'string' &&
					/^\/gamification\/[A-Za-z0-9._-]+$/.test( path )
			);
			if ( paths.length > 0 ) {
				wp( [
					'eval',
					`$base = wp_upload_dir(null, false)['basedir'] . '/quelora-comments';
					foreach (json_decode(base64_decode('${ Buffer.from(
						JSON.stringify( paths )
					).toString( 'base64' ) }'), true) as $path) {
						if (is_file($base . $path)) { unlink($base . $path); }
					}`,
				] );
			}
			if ( null === storedPacks ) {
				wp( [ 'option', 'delete', PACKS_OPTION ] );
			} else {
				wp( [
					'option',
					'update',
					PACKS_OPTION,
					storedPacks,
					'--format=json',
				] );
			}
			if ( ! wasOn ) {
				await asAdmin( admin, 'PUT', 'gamification/config', {
					enabled: false,
				} );
			}
			await admin.context().close();
		}
	} );

	test( 'uploads a pack larger than the host allows in slices, goes on after a reload and reports the import', async ( {}, testInfo ) => {
		const recorded = record( admin );
		await openScreen( admin, PACKS, 'qlc-gamification-packs' );
		await expect(
			admin.getByTestId( 'qlc-gamification-heading' )
		).toHaveText( 'Packs' );
		const file = {
			name: `e2e-${ stamp }.gpack`,
			mimeType: 'application/gzip',
			buffer: good,
		};

		// The network fails on the second slice: the upload stops there.
		const slices = [];
		let cut = false;
		await admin.route( CHUNK, async ( route ) => {
			const size = route.request().postDataBuffer()?.length ?? 0;
			if ( slices.length === 1 && ! cut ) {
				cut = true;
				await route.abort( 'failed' );
				return;
			}
			slices.push( size );
			await route.continue();
		} );
		await chooseWithKeyboard( admin, file );
		await admin.getByTestId( 'qlc-gamification-packs-upload' ).focus();
		await admin.keyboard.press( 'Enter' );
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-interrupted' )
		).toBeVisible();

		// After a reload, the screen still knows how far it got, and the same file goes on from there.
		await admin.reload();
		const interrupted = admin.getByTestId(
			'qlc-gamification-packs-interrupted'
		);
		await expect( interrupted ).toContainText( file.name );
		await expect( interrupted ).toContainText( 'stopped at' );
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-choose' )
		).toHaveText( 'Choose the same file' );
		await chooseWithKeyboard( admin, file );
		const upload = admin.getByTestId( 'qlc-gamification-packs-upload' );
		await expect( upload ).toHaveText( 'Continue the upload' );
		await upload.click();
		await expect(
			admin.getByTestId( 'qlc-gamification-packs' )
		).toHaveAttribute( 'data-status', /queued|running|done/ );
		await admin.unroute( CHUNK );

		// No slice was larger than the host's limit, and they add up to the pack.
		expect( slices.length ).toBeGreaterThanOrEqual( 3 );
		expect( Math.max( ...slices ) ).toBeLessThan( 1024 * 1024 );
		expect( slices.reduce( ( sum, size ) => sum + size, 0 ) ).toBe(
			good.length
		);

		await runImport( admin );
		const report = admin.getByTestId( 'qlc-gamification-packs-report' );
		await expect( report ).toContainText( `${ file.name } is imported.` );
		for ( const [ key, value ] of [
			[ 'inserted', '3' ],
			[ 'updated', '0' ],
			[ 'failed', '2' ],
			[ 'stored', '4' ],
			[ 'reused', '0' ],
		] ) {
			await expect(
				admin.getByTestId( `qlc-gamification-packs-count-${ key }` )
			).toContainText( value );
		}
		const errors = admin.getByTestId( 'qlc-gamification-packs-errors' );
		await expect( errors ).toContainText( `E2E pack broken ${ stamp }` );
		await expect( errors ).toContainText( 'price' );
		await expect( errors ).toContainText( `E2E pack missing ${ stamp }` );
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-list' )
		).toContainText( `E2E pack ${ stamp }` );
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-packs-report.png' ),
			fullPage: true,
		} );

		// The items are in the shop, the frames with their images.
		const items = await asAdmin( admin, 'GET', 'gamification/shop/items' );
		const added = ( items.body ?? [] ).filter( ( item ) =>
			names.includes( item.name )
		);
		expect( added.map( ( item ) => item.name ).sort() ).toEqual(
			[ ...names ].sort()
		);
		const frameA = added.find( ( item ) => item.name === names[ 0 ] );
		expect( frameA.priceCoins ).toBe( 15 );
		expect( frameA.metadata.assetUrl ).toMatch( /^\/gamification\// );
		await admin.getByRole( 'link', { name: 'Open the shop' } ).click();
		await expect( admin ).toHaveURL( /[?&]section=shop\b/ );
		await expect(
			admin.getByTestId( 'qlc-gamification-shop' )
		).toContainText( names[ 0 ] );
		expect(
			recorded.errors.filter(
				( error ) => ! /net::ERR_FAILED/.test( error )
			)
		).toEqual( [] );
	} );

	test( 'lists what the same pack would overwrite, imports it once accepted and changes nothing', async ( {}, testInfo ) => {
		const recorded = record( admin );
		await openScreen( admin, PACKS, 'qlc-gamification-packs' );
		// The report of the first import goes, so the next one is told apart.
		await admin.getByTestId( 'qlc-gamification-packs-forget' ).click();
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-report' )
		).toHaveCount( 0 );
		await chooseWithKeyboard( admin, {
			name: `again-${ stamp }.gpack`,
			mimeType: 'application/gzip',
			buffer: good,
		} );
		await admin.getByTestId( 'qlc-gamification-packs-upload' ).click();
		await runImport( admin );

		// The pack stops before writing anything: the three items it overwrites are listed, with what changes.
		await expect(
			admin.getByTestId( 'qlc-gamification-packs' )
		).toHaveAttribute( 'data-status', 'review' );
		const review = admin.getByTestId( 'qlc-gamification-packs-review' );
		await expect( review ).toContainText( 'Items overwritten: 3.' );
		const overwrites = admin.getByTestId(
			'qlc-gamification-packs-overwrites'
		);
		for ( const name of names ) {
			await expect(
				overwrites.locator( 'tr', { hasText: name } )
			).toHaveCount( 1 );
		}
		const frameRow = overwrites.locator( 'tr', { hasText: names[ 0 ] } );
		await expect( frameRow.locator( 'td' ).nth( 1 ) ).toHaveText( '15' );
		await expect( frameRow.locator( 'td' ).nth( 2 ) ).toHaveText( '15' );
		await expect( frameRow.locator( 'td' ).nth( 5 ) ).toHaveText(
			"The pack's"
		);
		await expect(
			overwrites
				.locator( 'tr', { hasText: names[ 2 ] } )
				.locator( 'td' )
				.nth( 5 )
		).toHaveText( 'Unchanged' );
		expect( await lowContrast( admin ) ).toEqual( [] );
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-packs-review.png' ),
			fullPage: true,
		} );
		const state = await asAdmin( admin, 'GET', 'gamification/shop/import' );
		expect( state.body.import.status ).toBe( 'review' );
		expect( state.body.import.overwriteCount ).toBe( 3 );

		// Accepted with the keyboard, the import goes on.
		await admin.getByTestId( 'qlc-gamification-packs-apply' ).focus();
		await admin.keyboard.press( 'Enter' );
		await expect(
			admin.getByTestId( 'qlc-gamification-packs' )
		).toHaveAttribute( 'data-status', /queued|running|done/ );
		await runImport( admin );
		for ( const [ key, value ] of [
			[ 'inserted', '0' ],
			[ 'updated', '3' ],
			[ 'stored', '0' ],
			[ 'reused', '4' ],
		] ) {
			await expect(
				admin.getByTestId( `qlc-gamification-packs-count-${ key }` )
			).toContainText( value );
		}
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'keeps the section readable in dark mode', async ( {}, testInfo ) => {
		const recorded = record( admin );
		await openScreen( admin, PACKS, 'qlc-gamification-packs' );
		await admin.getByTestId( 'qlc-theme-switch' ).check();
		try {
			await openScreen( admin, PACKS, 'qlc-gamification-packs-report' );
			expect( await lowContrast( admin ) ).toEqual( [] );
			await admin.screenshot( {
				path: testInfo.outputPath( 'admin-packs-dark.png' ),
				fullPage: true,
			} );
		} finally {
			await admin.getByTestId( 'qlc-theme-switch' ).uncheck();
		}
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'mirrors the section right to left without breaking it', async ( {
		page,
	}, testInfo ) => {
		setLocale( 'he_IL' );
		const recorded = record( page );
		await logIn( page, 'admin-rtl' );
		await openScreen( page, PACKS, 'qlc-gamification-packs-report' );
		await expect( page.locator( ROOT ) ).toHaveAttribute( 'dir', 'rtl' );
		expect( await overflow( page ) ).toEqual( {
			scrolls: false,
			outside: [],
		} );
		// The administrator's language: none of the English texts.
		await expect(
			page.getByTestId( 'qlc-gamification-packs-choose' )
		).not.toHaveText( 'Choose a pack' );
		await page.screenshot( {
			path: testInfo.outputPath( 'admin-packs-rtl.png' ),
			fullPage: true,
		} );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'refuses a malicious pack and an address that is not public https, with the reason', async ( {}, testInfo ) => {
		const recorded = record( admin );
		await openScreen( admin, PACKS, 'qlc-gamification-packs' );
		await admin.getByTestId( 'qlc-gamification-packs-forget' ).click();
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-report' )
		).toHaveCount( 0 );
		await chooseWithKeyboard( admin, {
			name: 'evil.gpack',
			mimeType: 'application/gzip',
			buffer: evil,
		} );
		await admin.getByTestId( 'qlc-gamification-packs-upload' ).click();
		await runImport( admin );
		const failed = admin.getByTestId( 'qlc-gamification-packs-failed' );
		await expect( failed ).toHaveAttribute( 'data-code', 'link_entry' );
		await expect( failed ).toContainText( 'evil.gpack was not imported.' );
		await expect( failed ).toContainText(
			'The pack holds a link to another file.'
		);
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-packs-refused.png' ),
			fullPage: true,
		} );
		await failed.getByRole( 'button', { name: 'Dismiss' } ).click();
		await expect( failed ).toHaveCount( 0 );

		for ( const address of [
			'http://example.com/pack.gpack',
			'https://127.0.0.1/pack.gpack',
		] ) {
			await admin
				.getByTestId( 'qlc-gamification-packs-url' )
				.fill( address );
			await admin
				.getByTestId( 'qlc-gamification-packs-url' )
				.press( 'Enter' );
			await expect(
				admin.getByTestId( 'qlc-gamification-packs-error' )
			).toHaveText( 'Enter a public address that starts with https://.' );
		}
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-packs-light.png' ),
			fullPage: true,
		} );
		// Nothing of the refused pack reached the shop.
		const items = await asAdmin( admin, 'GET', 'gamification/shop/items' );
		expect(
			( items.body ?? [] ).filter( ( item ) => ! before.has( item._id ) )
				.length
		).toBe( 3 );
		expect(
			recorded.errors.filter( ( e ) => ! /40[09]/.test( e ) )
		).toEqual( [] );
	} );

	test( 'imports a pack from WP-CLI and explains a refusal', async ( {}, testInfo ) => {
		const folder = testInfo.outputPath( 'packs' );
		mkdirSync( folder, { recursive: true } );
		const path = `${ folder }/cli.gpack`;
		writeFileSync(
			path,
			pack(
				{
					version: '1.0',
					items: [ frame( names[ 0 ], 'a.png', 30 ) ],
				},
				{ 'a.png': png( shade ), 'thumbs/a.png': png( shade + 40, 8 ) }
			)
		);
		// The item is in the shop already: WP-CLI lists it and overwrites it only with --yes.
		let listed = '';
		try {
			wp( [
				'quelora-comments',
				'gamification',
				'import',
				relative( PLUGIN, path ),
			] );
		} catch ( failure ) {
			listed = `${ failure.stdout ?? '' }${
				failure.stderr ?? failure.message
			}`;
		}
		expect( listed ).toContain( `Overwrites: ${ names[ 0 ] }` );
		expect( listed ).toContain(
			'Error: The pack overwrites 1 shop items of the same name. Run the command again with --yes to overwrite them.'
		);
		const output = wp( [
			'quelora-comments',
			'gamification',
			'import',
			relative( PLUGIN, path ),
			'--yes',
		] );
		expect( output ).toContain( 'Importing cli.gpack' );
		// Images nothing uses for a day are collected too: their number depends on the site.
		expect( output ).toMatch(
			/Success: Pack imported: 1 items, 0 added, 1 updated, 0 failed; 0 images stored, 2 reused, \d+ removed\./
		);
		const items = await asAdmin( admin, 'GET', 'gamification/shop/items' );
		expect(
			( items.body ?? [] ).find( ( item ) => item.name === names[ 0 ] )
				.priceCoins
		).toBe( 30 );

		const evilPath = `${ folder }/evil.gpack`;
		writeFileSync( evilPath, evil );
		let refusal = '';
		try {
			wp( [
				'quelora-comments',
				'gamification',
				'import',
				relative( PLUGIN, evilPath ),
			] );
		} catch ( failure ) {
			refusal = String( failure.stderr ?? failure.message );
		}
		expect( refusal ).toContain(
			'Error: The pack holds a symbolic or hard link; packs hold files and folders only.'
		);
	} );

	test( 'imports the reference pack through the screen on a host with a 64 MB upload limit', async ( {}, testInfo ) => {
		test.skip( ! LARGE_PACK, 'QUELORA_E2E_LARGE_PACK names no pack' );
		test.setTimeout( 30 * 60 * 1000 );
		const limit = 64 * 1024 * 1024;
		setUploadLimit( limit );
		await admin.goto( APP_PATH );
		await asAdmin( admin, 'DELETE', 'gamification/shop/import' );
		const recorded = record( admin );
		await openScreen( admin, PACKS, 'qlc-gamification-packs' );

		// The whole file in one request is refused by the host.
		const direct = await admin.evaluate( async ( size ) => {
			const { restRoot, nonce } = window.QueloraCommentsAdmin;
			const body = new window.FormData();
			body.append(
				'pack',
				new window.Blob( [ new Uint8Array( size ) ] ),
				'big.gpack'
			);
			const response = await window.fetch(
				restRoot + 'gamification/shop/import',
				{ method: 'POST', headers: { 'X-WP-Nonce': nonce }, body }
			);
			return response.status;
		}, limit + 1 );
		expect( direct ).toBe( 413 );

		const slices = [];
		await admin.route( CHUNK, async ( route ) => {
			slices.push( route.request().postDataBuffer()?.length ?? 0 );
			await route.continue();
		} );
		const size = statSync( LARGE_PACK ).size;
		await chooseWithKeyboard( admin, LARGE_PACK );
		await admin.getByTestId( 'qlc-gamification-packs-upload' ).click();
		await expect(
			admin.getByTestId( 'qlc-gamification-packs' )
		).toHaveAttribute( 'data-status', /queued|running|done/, {
			timeout: 20 * 60 * 1000,
		} );
		await admin.unroute( CHUNK );
		expect( slices.reduce( ( sum, bytes ) => sum + bytes, 0 ) ).toBe(
			size
		);
		await runImport( admin, 20 * 60 * 1000 );
		// Items of an earlier run of this test are overwritten once accepted.
		if (
			( await admin
				.getByTestId( 'qlc-gamification-packs-review' )
				.count() ) > 0
		) {
			await admin.getByTestId( 'qlc-gamification-packs-apply' ).click();
			await runImport( admin, 20 * 60 * 1000 );
		}
		await expect(
			admin.getByTestId( 'qlc-gamification-packs-report' )
		).toBeVisible();
		const state = await asAdmin( admin, 'GET', 'gamification/shop/import' );
		const run = state.body.import;
		const outcome = JSON.stringify( {
			size,
			slices: slices.length,
			largestSlice: Math.max( ...slices ),
			summary: run.summary,
			images: run.images,
			errors: run.errors.length,
		} );
		testInfo.annotations.push( {
			type: 'large pack',
			description: outcome,
		} );
		// eslint-disable-next-line no-console
		console.log( `large pack: ${ outcome }` );
		expect( size ).toBeGreaterThan( limit );
		expect( Math.max( ...slices ) ).toBeLessThanOrEqual( 8 * 1024 * 1024 );
		expect( run.status ).toBe( 'done' );
		expect( run.summary.failed ).toBe( 0 );
		expect( run.summary.inserted + run.summary.updated ).toBe(
			run.summary.total
		);
		await admin.screenshot( {
			path: testInfo.outputPath( 'admin-packs-large-report.png' ),
			fullPage: true,
		} );

		// WP-CLI reads the same file: every item is there already, with the same images.
		const folder = testInfo.outputPath( 'packs' );
		mkdirSync( folder, { recursive: true } );
		const copy = `${ folder }/reference.gpack`;
		copyFileSync( LARGE_PACK, copy );
		const output = wp( [
			'quelora-comments',
			'gamification',
			'import',
			relative( PLUGIN, copy ),
			'--yes',
		] );
		// eslint-disable-next-line no-console
		console.log( output );
		expect( output ).toContain(
			`Success: Pack imported: ${ run.summary.total } items, 0 added, ${ run.summary.total } updated, 0 failed; 0 images stored, ${ run.images.stored } reused`
		);
		unlinkSync( copy );
		setUploadLimit( 1024 * 1024 );
		// The refused request of the whole file is the only failed one.
		expect(
			recorded.errors.filter(
				( error ) => ! /status of 413/.test( error )
			)
		).toEqual( [] );
	} );
} );
