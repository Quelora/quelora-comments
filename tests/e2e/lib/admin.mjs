/**
 * Helpers of the admin app's end-to-end tests.
 */
import { expect } from '@playwright/test';
import { oneLoginAtATime, site } from './site.mjs';

/** The admin app's page. */
export const APP_PATH = '/wp-admin/admin.php?page=quelora-comments';

/** Its Components section (sites with WP_DEBUG, as the tests site). */
export const KITCHEN_SINK = `${ APP_PATH }&tab=components`;

/** The app's root element. */
export const ROOT = '#quelora-comments-root';

/**
 * Logs a test user in through WordPress's login form.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          key  The user's key in the prepared site (`admin`, `moderator`).
 */
export async function logIn( page, key ) {
	const { users, password } = site();
	await page.goto( '/wp-login.php' );
	// The login page focuses and selects the user name field a moment after it loads; filling the fields before that
	// can type the password over the selected user name.
	await expect( page.locator( '#user_login' ) ).toBeFocused();
	await page.fill( '#user_login', users[ key ].login );
	await page.fill( '#user_pass', password );
	await oneLoginAtATime( users[ key ].login, () =>
		Promise.all( [
			page.waitForURL( /\/wp-admin\// ),
			page.click( '#wp-submit' ),
		] )
	);
}

/**
 * Whether a request goes to the REST API, with pretty permalinks or without.
 *
 * @param {import('@playwright/test').Request} request The request.
 * @return {boolean} Whether it does.
 */
function isRestRequest( request ) {
	const url = request.url();
	return url.includes( '/wp-json/' ) || url.includes( 'rest_route=' );
}

/**
 * Opens a screen of the admin app and waits until it has loaded: the tab bar and, when given, something the screen
 * shows once loaded are visible, no indeterminate progress indicator or busy table is left in the app (its dialogs and
 * popovers included, which it renders inside its root), and every REST request the page made has been answered.
 *
 * Not `waitForLoadState( 'networkidle' )`: Playwright reports it once the network has been quiet for 500 ms, which on
 * WordPress 7.2 happens while the browser still runs the core scripts of wp-admin, before the app loads its chunks
 * and data; the `load` event that follows withdraws it, and it is not reported again once the network is quiet, so
 * a wait that starts after `load` never ends.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          [query]  The screen's query (`&tab=…`); the dashboard by default.
 * @param {?string}                         [testId] Something the screen shows once loaded.
 */
export async function openScreen( page, query = '', testId = null ) {
	const pending = new Set();
	const started = ( request ) => {
		if ( isRestRequest( request ) ) {
			pending.add( request );
		}
	};
	const ended = ( request ) => pending.delete( request );
	page.on( 'request', started );
	page.on( 'requestfinished', ended );
	page.on( 'requestfailed', ended );
	try {
		await page.goto( APP_PATH + query );
		await expect(
			page.locator( `${ ROOT } [role="tab"]` ).first()
		).toBeVisible();
		if ( testId ) {
			await expect( page.getByTestId( testId ).first() ).toBeVisible();
		}
		const unanswered = () =>
			[ ...pending ].map( ( request ) => request.url() );
		await expect.poll( unanswered ).toEqual( [] );
		// An answer can start another request, shown by its own indicator.
		await expect(
			page.locator(
				`${ ROOT } [role="progressbar"]:not([aria-valuenow]), ${ ROOT } [aria-busy="true"]`
			)
		).toHaveCount( 0 );
		await expect.poll( unanswered ).toEqual( [] );
	} finally {
		page.off( 'request', started );
		page.off( 'requestfinished', ended );
		page.off( 'requestfailed', ended );
	}
}

/**
 * Console errors of WordPress itself, and the e-mail preview's sandbox: on 6.6 with SCRIPT_DEBUG, `wp.element.createRoot` calls React's development
 * build in a way it warns about (later releases fixed it); the app mounts through `wp.element`, as it must. The
 * classic editor listens to `unload`, which Chromium's permissions policy refuses on these pages.
 */
const CORE_WARNINGS = [
	/^Warning: You are importing createRoot from "react-dom"/,
	/^Permissions policy violation: unload is not allowed in this document\.$/,
	// The e-mail preview (Settings → E-mail notifications, D155) is an `<iframe sandbox srcdoc>` without
	// `allow-scripts` on purpose; Chromium reports each script attempt it blocks there, even for a document without
	// one (admin-email.spec.mjs checks that the e-mail has no script).
	/^Blocked script execution in 'about:srcdoc' because the document's frame is sandboxed and the 'allow-scripts' permission is not set\.$/,
];

/**
 * Records the page's console errors (but CORE_WARNINGS; a failed load with its URL), uncaught exceptions and request
 * URLs.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {{errors: string[], requests: string[]}} What was recorded, filled as the page runs.
 */
export function record( page ) {
	const recorded = { errors: [], requests: [] };
	page.on( 'console', ( message ) => {
		if (
			message.type() === 'error' &&
			! CORE_WARNINGS.some( ( warning ) =>
				warning.test( message.text() )
			)
		) {
			// A failed load names no resource in its text: add the URL, so a failure says what was missing.
			const url = message.location()?.url;
			recorded.errors.push(
				/^Failed to load resource/.test( message.text() ) && url
					? `${ message.text() } (${ url })`
					: message.text()
			);
		}
	} );
	page.on( 'pageerror', ( error ) => recorded.errors.push( error.message ) );
	page.on( 'request', ( request ) =>
		recorded.requests.push( request.url() )
	);
	return recorded;
}

/**
 * Visible text inside the app whose contrast with the background behind it is under 3:1 (WCAG's minimum for large
 * text and controls). Disabled controls and the letter avatars, MUI's decorative default, are left out.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} `text (ratio)` of each.
 */
export function lowContrast( page ) {
	return page.evaluate( ( root ) => {
		const parse = ( value ) => {
			const match = value.match( /rgba?\(([^)]+)\)/ );
			if ( ! match ) {
				return null;
			}
			const [ r, g, b, a = 1 ] = match[ 1 ]
				.split( /[\s,/]+/ )
				.filter( Boolean )
				.map( Number );
			return { r, g, b, a };
		};
		const luminance = ( { r, g, b } ) => {
			const channel = ( v ) => {
				const c = v / 255;
				return c <= 0.03928
					? c / 12.92
					: ( ( c + 0.055 ) / 1.055 ) ** 2.4;
			};
			return (
				0.2126 * channel( r ) +
				0.7152 * channel( g ) +
				0.0722 * channel( b )
			);
		};
		const background = ( element ) => {
			for ( let e = element; e; e = e.parentElement ) {
				const color = parse(
					window.getComputedStyle( e ).backgroundColor
				);
				if ( color && color.a > 0.5 ) {
					return color;
				}
			}
			return { r: 255, g: 255, b: 255 };
		};
		const found = [];
		const seen = new Set();
		const walker = document.createTreeWalker(
			document.querySelector( root ),
			window.NodeFilter.SHOW_TEXT
		);
		while ( walker.nextNode() ) {
			const element = walker.currentNode.parentElement;
			if (
				! walker.currentNode.textContent.trim() ||
				seen.has( element )
			) {
				continue;
			}
			seen.add( element );
			const box = element.getBoundingClientRect();
			const style = window.getComputedStyle( element );
			if (
				box.width === 0 ||
				box.height === 0 ||
				style.visibility === 'hidden' ||
				element.closest(
					'[aria-hidden="true"], .Mui-disabled, [disabled], .MuiAvatar-root'
				)
			) {
				continue;
			}
			const color = parse(
				element.closest( 'svg' ) ? style.fill : style.color
			);
			if ( ! color ) {
				continue;
			}
			const [ light, dark ] = [
				luminance( color ),
				luminance( background( element ) ),
			].sort( ( x, y ) => y - x );
			const ratio = ( light + 0.05 ) / ( dark + 0.05 );
			if ( ratio < 3 ) {
				found.push(
					`${ walker.currentNode.textContent
						.trim()
						.slice( 0, 40 ) } (${ ratio.toFixed( 2 ) })`
				);
			}
		}
		return found;
	}, ROOT );
}

/**
 * What sticks out: whether the page scrolls sideways, and the text of elements that leave the app's root element
 * by more than 12 px without a scrolling container to hold them (MUI pulls a switch's label 11 px out by design, so
 * the switch's ripple area lines up with the text around it).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<{scrolls: boolean, outside: string[]}>} The findings.
 */
export function overflow( page ) {
	return page.evaluate( ( root ) => {
		const app = document.querySelector( root );
		const edge = app.getBoundingClientRect();
		const outside = [ ...app.querySelectorAll( '*' ) ]
			.filter( ( element ) => {
				const box = element.getBoundingClientRect();
				// A dialog is centered on the window, not on the app, so its content is measured against the window.
				const bounds = element.closest( '.MuiModal-root' )
					? { left: 0, right: window.innerWidth }
					: edge;
				if (
					box.width === 0 ||
					( box.left >= bounds.left - 12 &&
						box.right <= bounds.right + 12 )
				) {
					return false;
				}
				for (
					let parent = element.parentElement;
					parent && parent !== app;
					parent = parent.parentElement
				) {
					if (
						window.getComputedStyle( parent ).overflowX !==
						'visible'
					) {
						return false;
					}
				}
				return true;
			} )
			.map( ( element ) =>
				( element.textContent || element.tagName ).trim().slice( 0, 40 )
			);
		return {
			scrolls:
				document.documentElement.scrollWidth >
				document.documentElement.clientWidth,
			outside,
		};
	}, ROOT );
}
