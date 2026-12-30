/**
 * The page itself: what an anonymous visitor gets, that the page is the same for everyone (decision D3), that the
 * anchor reserves the bar's height so the widget causes no layout shift, that the widget's files and translations
 * carry the asset version (plugin version and widget build), and that the widget loads only when the visitor nears
 * the comments (specs/widget-integration.md §5.3, decision D42).
 *
 * Every test reads the run's post, which the scenario comments on, or the page's configuration, which the settings
 * tests change: they run with the tests of the whole site's state, alone (GLOBAL_STATE).
 */
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import {
	API_PATH,
	MINT_PATH,
	Visitor,
	withoutNonceUrl,
} from './lib/browser.mjs';
import { newPost } from './lib/moderation.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/**
 * What the plugin adds to a post's page: the reserving style, the anchor, the inline config and the loader.
 *
 * @param {string} html The page.
 * @return {string[]} The four parts, in that order; a missing part fails the test.
 */
function pluginParts( html ) {
	return [
		// WordPress 6.6 quotes this id with single quotes, later versions with double ones.
		/<style id=["']quelora-comments-anchor-inline-css["'][^>]*>[\s\S]*?<\/style>/,
		// The anchor, with the post's latest comments once it has some (seo.spec.mjs).
		/<div data-entity-anchor=[^>]*><span class="ql-deterministic"[^>]*><\/span>(?:<section class="quelora-recent-comments">[\s\S]*?<\/section>)?<\/div>/,
		// The configuration, the enqueued loader's inline script, then the loader file.
		/<script[^>]* id=["']quelora-comments-loader-js-before["'][^>]*>[\s\S]*?<\/script>/,
		/<script(?=[^>]* id=["']quelora-comments-loader-js["'])[^>]* src=["'][^"']*\/src\/Frontend\/loader\.js\?ver=[^"']*["'][^>]*><\/script>/,
	].map( ( pattern ) => {
		const match = html.match( pattern );
		expect( match, `${ pattern } in the page` ).not.toBeNull();
		return match[ 0 ];
	} );
}

test(
	'an anonymous visitor sees the bar and makes no token request',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const visitor = await Visitor.create( browser );

		await visitor.openPost();

		await expect(
			visitor.bar().locator( '[data-interaction-type="comment"]' )
		).toBeVisible();
		expect( visitor.requestsTo( MINT_PATH ) ).toEqual( [] );
		expect( visitor.apiWrites() ).toEqual( [] );
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	}
);

test(
	'the page is the same for anonymous and logged-in visitors and holds no token or nonce',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { post, users } = site();
		const anonymous = await Visitor.create( browser );
		const member = await Visitor.create( browser, 'a' );
		await member.logIn();

		const forAnonymous = pluginParts(
			await ( await anonymous.context.request.get( post.url ) ).text()
		);
		const forMember = pluginParts(
			await ( await member.context.request.get( post.url ) ).text()
		);

		expect( forMember ).toEqual( forAnonymous );
		const parts = forMember.join( '\n' );
		expect( parts ).not.toMatch( /eyJ[\w-]+\.[\w-]+\.[\w-]+/ );
		expect( withoutNonceUrl( parts ) ).not.toMatch( /nonce/i );
		expect( parts ).not.toContain( users.a.login );
		expect( parts ).not.toContain(
			createHash( 'sha256' )
				.update( String( users.a.id ) )
				.digest( 'hex' )
		);
		await anonymous.close();
		await member.close();
	}
);

/**
 * The plugin version and the asset version of the checkout: the plugin header's version and the first seven
 * characters of the widget build commit in `widget/BUILD-INFO.txt` (WidgetAssets). The release acceptance test runs
 * this suite against the zip of the same commit, so there it also checks that the zip ships `BUILD-INFO.txt`.
 *
 * @return {{plugin: string, assets: string}} Both versions.
 */
function versions() {
	const read = ( file ) =>
		readFileSync( new URL( `../../${ file }`, import.meta.url ), 'utf8' );
	const plugin = read( 'quelora-comments.php' ).match(
		/^ \* Version: *(\S+)$/m
	)[ 1 ];
	const commit = read( 'widget/BUILD-INFO.txt' ).match(
		/^commit: ([0-9a-f]{40})$/m
	)[ 1 ];
	return { plugin, assets: `${ plugin }-${ commit.slice( 0, 7 ) }` };
}

test(
	'the widget files and translations carry the vendored build, so translations cached before are not read',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { plugin, assets } = versions();
		const visitor = await Visitor.create( browser );
		// What a build vendored without a plugin version bump left in the browser: translations cached under the plugin
		// version alone. The current build must not read them.
		await visitor.context.addInitScript( ( stale ) => {
			try {
				for ( const lang of [ 'en', 'es' ] ) {
					for ( const namespace of [ 'common', 'profile' ] ) {
						window.localStorage.setItem(
							`ql_i18n_${ stale }_${ lang }_${ namespace }`,
							JSON.stringify( { value: '{}', expiry: null } )
						);
					}
				}
			} catch {
				// A document without storage (about:blank).
			}
		}, plugin );

		await visitor.openPost();

		const urls = () => visitor.requests.map( ( request ) => request.url );
		const query = `?ver=${ assets }`;
		const [ base, buildVersion, ver, workerPath ] =
			await visitor.page.evaluate( () => [
				window.QUELORA_BOOT.base,
				window.QUELORA_CONFIG.buildVersion,
				window.QUELORA_BOOT.ver,
				window.QUELORA_CONFIG.workerPath,
			] );
		expect( [ buildVersion, ver ] ).toEqual( [ assets, assets ] );
		expect( workerPath ).toBe(
			`${ base }worker/queloraWorker.js${ query }`
		);
		for ( const file of [ 'quelora.js', 'css/quelora.min.css' ] ) {
			expect( urls(), file ).toContain( `${ base }${ file }${ query }` );
		}
		// The widget fetches its `common` and `profile` translations as it starts, versioned by `buildVersion`.
		const locales = () =>
			urls().filter( ( url ) =>
				/\/widget\/locales\/[a-z]{2}\/(common|profile)\.json/.test(
					url
				)
			);
		await expect.poll( () => locales().length ).toBeGreaterThanOrEqual( 2 );
		for ( const url of locales() ) {
			expect( new URL( url ).search ).toBe(
				`?v=${ encodeURIComponent( assets ) }`
			);
		}
		await expect
			.poll( () =>
				visitor.page.evaluate(
					( prefix ) =>
						Object.keys( window.localStorage ).some(
							( key ) =>
								key.startsWith( prefix ) &&
								key.endsWith( '_common' )
						),
					`ql_i18n_${ assets }_`
				)
			)
			.toBe( true );
		await visitor.close();
	}
);

/**
 * Opens the post in a new anonymous context of the given viewport and measures the anchor, every height it took, and
 * the layout shifts inside the bar from the moment the widget started loading.
 *
 * @param {import('@playwright/test').Browser} browser  The browser.
 * @param {Object}                             viewport The viewport.
 * @return {Promise<Object>} The measures, and the visitor (to close).
 */
async function measureLayout( browser, viewport ) {
	const visitor = await Visitor.create( browser, null, { viewport } );
	await visitor.page.addInitScript( () => {
		window.qlShifts = [];
		new window.PerformanceObserver( ( list ) =>
			list.getEntries().forEach( ( entry ) => {
				// Classified now: the widget replaces the bar's nodes, which then leave the document.
				const anchor = window.document.querySelector(
					'[data-entity-anchor]'
				);
				window.qlShifts.push( {
					value: entry.value,
					startTime: entry.startTime,
					hadRecentInput: entry.hadRecentInput,
					inBar: entry.sources.every(
						( source ) =>
							source.node &&
							anchor &&
							anchor.contains( source.node )
					),
				} );
			} )
		).observe( { type: 'layout-shift', buffered: true } );
		window.document.addEventListener( 'DOMContentLoaded', () => {
			// From before the widget loads (only the plugin's markup and its style) on, every height the anchor
			// takes. While it keeps one height, nothing the widget draws in it moves the rest of the page.
			window.qlAnchorHeights = [];
			new window.ResizeObserver( ( entries ) =>
				entries.forEach( ( entry ) =>
					window.qlAnchorHeights.push(
						entry.borderBoxSize[ 0 ].blockSize
					)
				)
			).observe(
				window.document.querySelector( '[data-entity-anchor]' )
			);
		} );
	} );

	await visitor.openPost();

	const measured = await visitor.page.evaluate( () => {
		const anchor = window.document.querySelector( '[data-entity-anchor]' );
		const stylesheet = window.performance
			.getEntriesByType( 'resource' )
			.find( ( entry ) =>
				entry.name.includes( '/widget/css/quelora.min.css' )
			);
		const shifts = window.qlShifts.filter(
			( entry ) =>
				! entry.hadRecentInput &&
				entry.startTime >= stylesheet.startTime
		);
		const sum = ( entries ) =>
			entries.reduce( ( total, entry ) => total + entry.value, 0 );
		return {
			heights: window.qlAnchorHeights,
			bar: anchor
				.querySelector( '.ql-interaction' )
				.getBoundingClientRect().height,
			minHeight: window.getComputedStyle( anchor ).minHeight,
			barShift: sum( shifts.filter( ( entry ) => entry.inBar ) ),
		};
	} );
	expect( visitor.foreignRequests() ).toEqual( [] );
	await visitor.close();
	return measured;
}

const VIEWPORTS = [
	{ width: 1280, height: 900 },
	{ width: 375, height: 700 },
];

for ( const viewport of VIEWPORTS ) {
	test(
		`the anchor reserves the bar's height and keeps it (${ viewport.width } px)`,
		GLOBAL_STATE,
		async ( { browser } ) => {
			const measured = await measureLayout( browser, viewport );

			expect( measured.bar ).toBeGreaterThan( 0 );
			expect( measured.minHeight ).toBe( `${ measured.bar }px` );
			expect( measured.heights.length ).toBeGreaterThan( 0 );
			expect( new Set( measured.heights ) ).toEqual(
				new Set( [ measured.bar ] )
			);
		}
	);

	test(
		`the bar does not shift inside as it renders (${ viewport.width } px)`,
		GLOBAL_STATE,
		async ( { browser } ) => {
			const measured = await measureLayout( browser, viewport );

			expect( measured.barShift ).toBe( 0 );
		}
	);
}

test.describe( 'lazy loading', GLOBAL_STATE, () => {
	/** A long post of this block's own: its anchor sits several screens down. */
	let post;

	test.beforeAll( () => {
		post = newPost( `Quelora e2e lazy loading ${ Date.now() }`, 40 );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
	} );

	test.afterAll( () => {
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	/**
	 * What the widget asked for: the plugin's files (its script, stylesheet, worker, WASM and vendored libraries), the
	 * public API and the mint endpoint. The loader's own file, which the page enqueues, is not the widget's.
	 *
	 * @param {Visitor} visitor The visitor.
	 * @return {string[]} The URLs.
	 */
	function widgetRequests( visitor ) {
		return visitor.requests
			.map( ( request ) => request.url )
			.filter(
				( url ) =>
					( url.includes( '/wp-content/plugins/quelora-comments/' ) &&
						! url.includes( '/src/Frontend/loader.js' ) ) ||
					url.includes( API_PATH ) ||
					url.includes( MINT_PATH )
			);
	}

	test( 'no widget file or API request before the visitor nears the comments, then the bar loads', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: { width: 1280, height: 900 },
		} );
		visitor.post = post;
		const { page } = visitor;

		await page.goto( post.url );
		await page.waitForLoadState( 'networkidle' );
		const below = await page.evaluate(
			() =>
				window.document
					.querySelector( '[data-entity-anchor]' )
					.getBoundingClientRect().top - window.innerHeight
		);
		// The loader starts the widget once an anchor comes within 800 px of the viewport.
		expect( below ).toBeGreaterThan( 1600 );
		expect( widgetRequests( visitor ) ).toEqual( [] );
		expect( await page.evaluate( () => typeof window.Quelora ) ).toBe(
			'undefined'
		);

		// Scrolled until the anchor is 400 px below the viewport: within the margin, still out of sight.
		await page.evaluate( () => {
			const anchor = window.document.querySelector(
				'[data-entity-anchor]'
			);
			window.scrollBy(
				0,
				anchor.getBoundingClientRect().top - window.innerHeight - 400
			);
		} );
		await expect
			.poll( () => widgetRequests( visitor ).length )
			.toBeGreaterThan( 0 );
		const requested = widgetRequests( visitor );
		expect(
			requested.some( ( url ) => /\/widget\/quelora\.js\?/.test( url ) )
		).toBe( true );
		expect(
			requested.some( ( url ) =>
				/\/widget\/css\/quelora\.min\.css\?/.test( url )
			)
		).toBe( true );
		await visitor.openPost();
		expect( visitor.requestsTo( MINT_PATH ) ).toEqual( [] );
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	} );
} );
