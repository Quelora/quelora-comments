/**
 * The app's router (specs/admin-ui-porting.md §4.4), in place of react-router: the route is the query string of the
 * admin page, `admin.php?page=quelora-comments&tab=<slug>` plus the section's own parameters (`view`, `post`…), so
 * every screen has a real URL that survives a reload and works in a new browser tab.
 *
 * SPDX-License-Identifier: MIT
 */

/** The admin page's own parameter, kept by every navigation. */
const PAGE_PARAM = 'page';

const listeners = new Set();

/** The guard of unsaved changes (guardNavigation), or null. */
let guard = null;

/** The URL the guard keeps the page on when the browser's Back or Forward is refused. */
let guardedHref = null;

/**
 * The URL of a route of the admin page.
 *
 * @param {Object<string, string|number|null|undefined>} params The route's parameters (`tab`, `view`…); empty
 *                                                              values are left out.
 * @param {string}                                       [from] The URL to start from: the current one.
 * @return {URL} The URL.
 */
export function routeUrl( params, from = window.location.href ) {
	const url = new URL( from );
	for ( const key of [ ...url.searchParams.keys() ] ) {
		if ( key !== PAGE_PARAM ) {
			url.searchParams.delete( key );
		}
	}
	Object.entries( params ).forEach( ( [ key, value ] ) => {
		if ( value !== null && value !== undefined && value !== '' ) {
			url.searchParams.set( key, String( value ) );
		}
	} );
	return url;
}

/**
 * The parameters of a URL of the admin page, without the page's own.
 *
 * @param {string} href The URL.
 * @return {Object<string, string>} The route's parameters.
 */
function paramsOf( href ) {
	const params = Object.fromEntries( new URL( href ).searchParams );
	delete params[ PAGE_PARAM ];
	return params;
}

/**
 * Goes to a route without reloading the page, unless the guard (guardNavigation) refuses.
 *
 * @param {Object<string, string|number|null|undefined>} params            The route's parameters.
 * @param {Object}                                       [options]
 * @param {boolean}                                      [options.replace] Replace the history entry.
 * @param {boolean}                                      [options.force]   Skip the guard (it has asked already).
 */
export function navigate( params, { replace = false, force = false } = {} ) {
	if ( guard && ! force && guard( params, { replace } ) === false ) {
		return;
	}
	const url = routeUrl( params );
	window.history[ replace ? 'replaceState' : 'pushState' ]( null, '', url );
	if ( guard ) {
		guardedHref = url.href;
	}
	listeners.forEach( ( listener ) => listener() );
}

/**
 * The browser's Back and Forward: the guard, when one is set, is asked first, and a refused move puts the page's
 * URL back before any listener renders the route it left.
 */
function onPopState() {
	if ( guard ) {
		if (
			guard( paramsOf( window.location.href ), { replace: false } ) ===
			false
		) {
			window.history.pushState( null, '', guardedHref );
			return;
		}
		guardedHref = window.location.href;
	}
	listeners.forEach( ( listener ) => listener() );
}

/**
 * Sets the one guard of unsaved changes: it is asked before every move to another route, the app's own (navigate)
 * and the browser's Back and Forward, and returns false to stay. A guard that refuses asks the user itself, then
 * calls `navigate( params, { force: true } )` to leave. Reloads and links out of the app are the browser's
 * `beforeunload`.
 *
 * @param {(params: Object<string, string>, options: {replace: boolean}) => boolean} check The guard.
 * @return {() => void} Removes it.
 */
export function guardNavigation( check ) {
	guard = check;
	guardedHref = window.location.href;
	return () => {
		if ( guard === check ) {
			guard = null;
			guardedHref = null;
		}
	};
}

/**
 * Calls a listener on every route change, ours and the browser's back and forward (through one `popstate` handler
 * of the router's, so the guard is asked before any listener).
 *
 * @param {() => void} listener The listener.
 * @return {() => void} Unsubscribes.
 */
export function subscribe( listener ) {
	if ( listeners.size === 0 ) {
		window.addEventListener( 'popstate', onPopState );
	}
	listeners.add( listener );
	return () => {
		listeners.delete( listener );
		if ( listeners.size === 0 ) {
			window.removeEventListener( 'popstate', onPopState );
		}
	};
}

/**
 * Whether a click is a plain left click, which the router handles; other clicks (middle, with a modifier key) are
 * left to the browser, which opens the link's URL in a new tab or window.
 *
 * @param {MouseEvent} event The click.
 * @return {boolean} Whether it is plain.
 */
export function isPlainClick( event ) {
	return (
		! event.defaultPrevented &&
		event.button === 0 &&
		! event.metaKey &&
		! event.altKey &&
		! event.ctrlKey &&
		! event.shiftKey
	);
}
