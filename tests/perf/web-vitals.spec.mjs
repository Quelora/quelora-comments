/**
 * Core Web Vitals of a post page with and without the plugin (stage 6.1, docs/performance.md).
 *
 * The page is a post of this run's own: a synthetic article long enough that its comments sit below the first screen,
 * with a few comments, so the plugin prints its anchor, its server-rendered list of the latest comments, its inline
 * config and its loader. "Without the plugin" is the same page requested with the `quelora_e2e_off` cookie, for which
 * the end-to-end site's must-use plugin leaves the plugin out of the active plugins (WordPress then shows its own
 * comments), so nothing on the site changes between the two.
 *
 * Every load is a new browser context (empty cache, no cookies but the switch), anonymous, in two profiles: a desktop
 * (1280 × 900, no throttling) and a mid-range phone as Lighthouse emulates one (412 × 823, CPU slowed four times,
 * 150 ms round trip and 1.6 Mbit/s down for the page's own requests). The variants alternate, so a slower moment of
 * the machine weighs on both. Each load is measured in two phases:
 *
 * 1. First screen: the page loads and the network stays quiet for a second, without scrolling. First Contentful
 *    Paint, Largest Contentful Paint, Cumulative Layout Shift (every shift without recent input, summed) and Total
 *    Blocking Time (long tasks after FCP, the part of each above 50 ms) from the browser's PerformanceObserver; the
 *    requests made and the bytes transferred (headers and encoded bodies, the worker's requests included).
 * 2. Comments: the page scrolls to the comments (the anchor with the plugin, WordPress's comments without it) and
 *    waits until the bar shows the post's counts and the network has been quiet for three seconds, so the files the
 *    widget preloads after it starts are counted too. The same counters, totals of both phases, and how long the bar
 *    took to be ready after the scroll.
 *
 * The database queries of a page view come from the must-use plugin's `quelora_e2e_queries` switch, on requests made
 * outside the browser. The report (medians of every metric) is printed and written to tests/perf/.results/.
 *
 * Run: `npm run test:perf`.
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import {
	comment,
	newMember,
	newPost,
	removeMember,
} from '../e2e/lib/moderation.mjs';
import { wp } from '../e2e/lib/site.mjs';

const RUNS = Math.max( 1, Number( process.env.QUELORA_PERF_RUNS || 7 ) );

/** Paragraphs of the article (about 70 words each). */
const PARAGRAPHS = 12;

/** Comments on the article, as the server-rendered list shows them. */
const COMMENTS = 6;

const PROFILES = {
	desktop: {
		context: { viewport: { width: 1280, height: 900 } },
		cpu: 1,
		network: null,
	},
	mobile: {
		context: {
			viewport: { width: 412, height: 823 },
			deviceScaleFactor: 1.75,
			isMobile: true,
			hasTouch: true,
		},
		cpu: 4,
		network: {
			offline: false,
			latency: 150,
			downloadThroughput: ( 1.6 * 1024 * 1024 ) / 8,
			uploadThroughput: ( 750 * 1024 ) / 8,
		},
	},
};

const VARIANTS = [ 'plugin', 'none' ];

/**
 * Whether a URL is the widget's: the plugin's files, its API or the mint endpoint.
 *
 * @param {string} url The URL.
 * @return {boolean} True for the widget's requests.
 */
function isWidget( url ) {
	return (
		url.includes( '/wp-content/plugins/quelora-comments/' ) ||
		url.includes( '/wp-json/quelora/' ) ||
		url.includes( '/wp-admin/admin-ajax.php' )
	);
}

/**
 * The median of numbers.
 *
 * @param {number[]} values The numbers.
 * @return {number} Their median.
 */
function median( values ) {
	const sorted = [ ...values ].sort( ( a, b ) => a - b );
	const middle = Math.floor( sorted.length / 2 );
	return sorted.length % 2
		? sorted[ middle ]
		: ( sorted[ middle - 1 ] + sorted[ middle ] ) / 2;
}

/**
 * Records the page's paint, shift and long-task entries from its first script on.
 */
function observe() {
	const perf = {
		fcp: 0,
		lcp: 0,
		lcpElement: '',
		shifts: [],
		longTasks: [],
	};
	window.__qlPerf = perf;
	const watch = ( type, callback ) =>
		new window.PerformanceObserver( ( list ) =>
			list.getEntries().forEach( callback )
		).observe( { type, buffered: true } );
	watch( 'paint', ( entry ) => {
		if ( entry.name === 'first-contentful-paint' ) {
			perf.fcp = entry.startTime;
		}
	} );
	watch( 'largest-contentful-paint', ( entry ) => {
		perf.lcp = entry.startTime;
		perf.lcpElement = entry.element
			? `${ entry.element.tagName.toLowerCase() }${
					entry.element.className
						? '.' +
							String( entry.element.className ).split( ' ' )[ 0 ]
						: ''
				}`
			: '';
	} );
	watch( 'layout-shift', ( entry ) => {
		if ( ! entry.hadRecentInput ) {
			perf.shifts.push( [ entry.startTime, entry.value ] );
		}
	} );
	watch( 'longtask', ( entry ) =>
		perf.longTasks.push( [ entry.startTime, entry.duration ] )
	);
}

/**
 * Loads the article once and measures both phases.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string}                             url     The article.
 * @param {Object}                             profile One of PROFILES.
 * @param {string}                             variant 'plugin' or 'none'.
 * @return {Promise<Object>} The metrics of this load.
 */
async function measure( browser, url, profile, variant ) {
	const context = await browser.newContext( {
		...profile.context,
		locale: 'en-US',
	} );
	if ( variant === 'none' ) {
		await context.addCookies( [
			{ name: 'quelora_e2e_off', value: '1', url },
		] );
	}
	const page = await context.newPage();
	const cdp = await context.newCDPSession( page );
	if ( profile.cpu > 1 ) {
		await cdp.send( 'Emulation.setCPUThrottlingRate', {
			rate: profile.cpu,
		} );
	}
	if ( profile.network ) {
		await cdp.send( 'Network.enable' );
		await cdp.send( 'Network.emulateNetworkConditions', profile.network );
	}
	await page.addInitScript( observe );

	let phase = 'first';
	let inFlight = 0;
	let lastActivity = Date.now();
	const requests = [];
	const sizes = [];
	context.on( 'request', ( request ) => {
		inFlight++;
		lastActivity = Date.now();
		requests.push( { url: request.url(), phase } );
	} );
	const settle = () => {
		inFlight = Math.max( 0, inFlight - 1 );
		lastActivity = Date.now();
	};
	context.on( 'requestfailed', settle );
	context.on( 'requestfinished', ( request ) => {
		settle();
		const entry = { url: request.url(), phase, bytes: 0 };
		sizes.push(
			request
				.sizes()
				.then( ( size ) => {
					entry.bytes =
						size.responseBodySize + size.responseHeadersSize;
					return entry;
				} )
				.catch( () => entry )
		);
	} );
	/**
	 * Waits until no request has been in flight for a while.
	 *
	 * @param {number} ms Milliseconds without a request.
	 */
	const quiet = async ( ms ) => {
		await expect
			.poll( () => inFlight === 0 && Date.now() - lastActivity >= ms, {
				intervals: [ 100 ],
				timeout: 60 * 1000,
			} )
			.toBe( true );
	};

	await page.goto( url, { waitUntil: 'load' } );
	await quiet( 1000 );
	const first = await page.evaluate( () => {
		const [ navigation ] =
			window.performance.getEntriesByType( 'navigation' );
		return {
			perf: window.__qlPerf,
			ttfb: navigation.responseStart,
			html: navigation.encodedBodySize,
			scrolledAt: window.performance.now(),
		};
	} );

	phase = 'comments';
	const scrolled = Date.now();
	const hasAnchor = await page.evaluate( () => {
		const anchor = window.document.querySelector( '[data-entity-anchor]' );
		const target =
			anchor ||
			window.document.querySelector(
				'.wp-block-comments, #comments, #respond'
			);
		if ( target ) {
			target.scrollIntoView( { block: 'center' } );
		} else {
			window.scrollTo( 0, window.document.body.scrollHeight );
		}
		return !! anchor;
	} );
	let barMs = null;
	if ( hasAnchor ) {
		await expect(
			page.locator(
				'[data-entity-anchor] .ql-deterministic[data-entity-ready="true"]'
			)
		).toHaveCount( 1 );
		await expect(
			page.locator( '[data-entity-anchor] .ql-interaction--skeleton' )
		).toHaveCount( 0 );
		barMs = Date.now() - scrolled;
	}
	await quiet( 3000 );
	const last = await page.evaluate( () => window.__qlPerf );
	const finished = await Promise.all( sizes );
	await context.close();

	const blocking = ( tasks ) =>
		tasks.reduce(
			( total, [ , duration ] ) => total + Math.max( 0, duration - 50 ),
			0
		);
	const shift = ( shifts ) =>
		shifts.reduce( ( total, [ , value ] ) => total + value, 0 );
	const bytes = ( entries ) =>
		entries.reduce( ( total, entry ) => total + entry.bytes, 0 );
	const firstPhase = ( entry ) => entry.phase === 'first';

	return {
		lcpElement: first.perf.lcpElement,
		metrics: {
			ttfbMs: first.ttfb,
			fcpMs: first.perf.fcp,
			lcpMs: first.perf.lcp,
			cls: shift( first.perf.shifts ),
			tbtMs: blocking(
				first.perf.longTasks.filter(
					( [ start ] ) => start >= first.perf.fcp
				)
			),
			htmlBytes: first.html,
			requests: requests.filter( firstPhase ).length,
			transferBytes: bytes( finished.filter( firstPhase ) ),
			widgetRequests: requests.filter(
				( entry ) => firstPhase( entry ) && isWidget( entry.url )
			).length,
			commentsRequests: requests.length,
			commentsTransferBytes: bytes( finished ),
			commentsWidgetRequests: requests.filter( ( entry ) =>
				isWidget( entry.url )
			).length,
			commentsWidgetBytes: bytes(
				finished.filter( ( entry ) => isWidget( entry.url ) )
			),
			commentsCls: shift( last.shifts ),
			commentsTbtMs: blocking(
				last.longTasks.filter(
					( [ start ] ) => start >= first.scrolledAt
				)
			),
			barMs,
		},
	};
}

/**
 * The database queries of a page view, from the must-use plugin's report after the HTML.
 *
 * @param {import('@playwright/test').APIRequestContext} request The request context.
 * @param {string}                                       url     The article.
 * @param {string}                                       variant 'plugin' or 'none'.
 * @return {Promise<{total: number, plugin: number}>} Medians of five views (after one that fills WordPress's caches).
 */
async function queries( request, url, variant ) {
	const cookie =
		'quelora_e2e_queries=1' +
		( variant === 'none' ? '; quelora_e2e_off=1' : '' );
	const counts = [];
	for ( let i = 0; i < 6; i++ ) {
		const html = await (
			await request.get( url, { headers: { Cookie: cookie } } )
		).text();
		const match = html.match(
			/<!-- quelora-e2e-queries total=(\d+) plugin=(\d+) -->/
		);
		expect( match, 'The query report after the HTML' ).not.toBeNull();
		if ( i > 0 ) {
			counts.push( [ Number( match[ 1 ] ), Number( match[ 2 ] ) ] );
		}
	}
	return {
		total: median( counts.map( ( [ total ] ) => total ) ),
		plugin: median( counts.map( ( [ , plugin ] ) => plugin ) ),
	};
}

test( 'Core Web Vitals of a post with and without the plugin', async ( {
	browser,
	request,
} ) => {
	const stamp = Date.now();
	const post = newPost(
		`Quelora performance article ${ stamp }`,
		PARAGRAPHS
	);
	const url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
	const member = await newMember( browser, `quelora-e2e-perf-${ stamp }` );
	try {
		for ( let i = 1; i <= COMMENTS; i++ ) {
			await comment(
				member,
				post.entity,
				`Synthetic comment number ${ i } on the performance article.`
			);
		}
	} finally {
		await removeMember( member );
	}

	const loads = {};
	for ( let run = 0; run < RUNS; run++ ) {
		for ( const [ name, profile ] of Object.entries( PROFILES ) ) {
			// Alternated, so neither variant always runs on a warmer server.
			const order = run % 2 ? [ ...VARIANTS ].reverse() : VARIANTS;
			for ( const variant of order ) {
				const key = `${ name }/${ variant }`;
				( loads[ key ] = loads[ key ] || [] ).push(
					await measure( browser, url, profile, variant )
				);
			}
		}
	}

	const report = {
		measuredAt: new Date().toISOString(),
		wordpress: wp( [ 'core', 'version' ] ),
		url,
		runs: RUNS,
		queries: {
			plugin: await queries( request, url, 'plugin' ),
			none: await queries( request, url, 'none' ),
		},
		medians: {},
		lcpElements: {},
		loads,
	};
	for ( const [ key, list ] of Object.entries( loads ) ) {
		report.medians[ key ] = {};
		for ( const metric of Object.keys( list[ 0 ].metrics ) ) {
			const values = list
				.map( ( load ) => load.metrics[ metric ] )
				.filter( ( value ) => value !== null );
			report.medians[ key ][ metric ] = values.length
				? Math.round( median( values ) * 10000 ) / 10000
				: null;
		}
		report.lcpElements[ key ] = [
			...new Set( list.map( ( load ) => load.lcpElement ) ),
		];
	}

	const folder = new URL( './.results/', import.meta.url );
	mkdirSync( folder, { recursive: true } );
	writeFileSync(
		new URL( `web-vitals-${ stamp }.json`, folder ),
		JSON.stringify( report, null, '\t' )
	);
	// eslint-disable-next-line no-console
	console.log(
		JSON.stringify(
			{
				queries: report.queries,
				medians: report.medians,
				lcpElements: report.lcpElements,
			},
			null,
			2
		)
	);

	// What the plugin promises on the first screen: none of the widget's requests (decision D42).
	for ( const name of Object.keys( PROFILES ) ) {
		expect( report.medians[ `${ name }/plugin` ].widgetRequests ).toBe( 0 );
	}
	wp( [ 'post', 'delete', String( post.id ), '--force' ] );
} );
