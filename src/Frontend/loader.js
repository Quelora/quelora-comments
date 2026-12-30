/**
 * Quelora Comments loader, enqueued in the footer by WidgetLoader after its inline configuration
 * (specs/widget-integration.md §5.3, §7.2, decision D143).
 *
 * Loads the widget only when the visitor approaches an anchor, opens a Quelora link or interacts with the page, starts
 * it once its stylesheet has loaded, and hands it the session.
 *
 * The session: when the `quelora_li` hint cookie says a user is logged in, a token is minted by a same-origin POST to
 * admin-ajax (never printed in the cacheable page, decision D3) and handed to the widget with `Quelora.setSession()`
 * before it starts (`autoInit: false`). The mint asks for a WordPress nonce, which the page does not carry for the same
 * reason: the loader asks core's `rest-nonce` action for one right before each mint. The loader keeps its own copy of the session in `localStorage`, with the
 * hint's value, an opaque discriminator of the WordPress login (D143). A later page view, in this tab or another,
 * reuses that session while the hint still carries the same value and the token has more than five minutes left; it
 * mints only otherwise. So the widget keeps one token across page views (its encrypted profile cache stays readable)
 * and a page view costs no mint request, while a logout or another login, of the same or another user, always mints.
 * When the token's user (`sub`) is not the one whose state the widget may hold, that state is cleared first.
 *
 * Renewal: five minutes before the token expires, again when the tab becomes visible, is restored from the
 * back-forward cache or the browser comes back online with a token near its end, and whenever the widget reports a
 * token rejected (`quelora:token-invalid`). A failed mint is retried with a growing delay (30 s doubling to 10 min)
 * for as long as the hint is there. Tokens rejected right after their mint (a server that strips the `Authorization`
 * header) are retried with the same growing delay instead of in a loop, and the console says why. The expiry is
 * computed from this browser's clock and the mint's `expiresIn`, so a clock that differs from the server's does not
 * matter. One tab mints for the whole browser (a Web Lock, where the browser has them); the others take the session
 * from the copy, and a tab learns from the copy or the missing hint that the session changed or ended.
 *
 * The widget does not wait more than four seconds for a mint: it starts as a guest and receives the session when it
 * arrives. Anonymous visitors make no token request, and any token or state a previous user left is cleared.
 * Without a logged-in user (no hint, or a session that ended), and when another user takes over, the browser's Web
 * Push subscription is dropped too (decision D141), so a shared browser stops receiving the previous member's
 * notifications: the push service then reports the endpoint gone and the site deletes it at its next send.
 *
 * SPDX-License-Identifier: MIT
 *
 * @param {Window} window The browser window.
 */
( function ( window ) {
	'use strict';

	const boot = window.QUELORA_BOOT;
	const document = window.document;
	if ( ! boot || ! document || window.QueloraLoader ) {
		return;
	}

	const RENEW_BEFORE_MS = 5 * 60 * 1000;
	const MIN_DELAY_MS = 30 * 1000;
	const BOOT_WAIT_MS = 4000;
	const MINT_ABORT_MS = 20 * 1000;
	const RETRY_BASE_MS = 30 * 1000;
	const RETRY_MAX_MS = 10 * 60 * 1000;
	const FRESH_MS = 60 * 1000;
	const WARN_AFTER = 3;
	const COPY_KEY = 'quelora_loader_session:' + boot.cookiePath;
	const LOCK_NAME = 'quelora_loader_mint:' + boot.cookiePath;
	const API = ( window.QUELORA_CONFIG && window.QUELORA_CONFIG.apiUrl ) || '';

	let started = false;
	let widgetReady = false;
	let minting = null;
	let timer = null;
	let retrying = false;
	let failures = 0;
	let rejections = 0;
	let warned = false;
	// The session the widget holds ({session, hint, sub, api, mintedAt}), or null.
	let current = null;
	// Whose state the widget's storage may hold: a `sub`, '' when cleared, null when unknown.
	let widgetSub = null;

	/**
	 * The hint cookie's value.
	 *
	 * @return {?string} The value, or null without the cookie.
	 */
	function hint() {
		const prefix = boot.hint + '=';
		const part = String( document.cookie || '' )
			.split( ';' )
			.map( ( piece ) => piece.trim() )
			.find( ( piece ) => piece.indexOf( prefix ) === 0 );
		return part === undefined ? null : part.slice( prefix.length );
	}

	/**
	 * Drops a hint the server no longer backs (the session ended elsewhere).
	 */
	function dropHint() {
		document.cookie =
			boot.hint +
			'=; Max-Age=0; path=' +
			boot.cookiePath +
			( boot.cookieDomain ? '; domain=' + boot.cookieDomain : '' );
	}

	/**
	 * Drops the Web Push subscription of the widget's service worker, if the browser has one: nobody is logged in
	 * any more, or another user is (decision D141). Best effort; a browser without service workers or push has
	 * nothing to drop.
	 *
	 * @return {Promise} Settled once done.
	 */
	function releasePush() {
		const workers = window.navigator && window.navigator.serviceWorker;
		if ( ! workers || typeof workers.getRegistration !== 'function' ) {
			return Promise.resolve( false );
		}
		return Promise.resolve()
			.then( () => workers.getRegistration( boot.base ) )
			.then( ( registration ) =>
				registration && registration.pushManager
					? registration.pushManager.getSubscription()
					: null
			)
			.then( ( subscription ) =>
				subscription ? subscription.unsubscribe() : false
			)
			.catch( () => false );
	}

	/**
	 * Clears the widget's state of another user, and that user's push subscription, before a session of `sub`.
	 *
	 * @param {Object} widget The widget's host API.
	 * @param {string} sub    The new session's user.
	 * @return {Promise} Settled once cleared.
	 */
	function switchTo( widget, sub ) {
		if ( widgetSub === sub || widgetSub === '' ) {
			return Promise.resolve();
		}
		// A known other user had a session here: their push subscription goes too.
		const push = widgetSub === null ? null : releasePush();
		return Promise.all( [ widget.clearSession(), push ] );
	}

	/**
	 * The loader's copy of the session, when it is well formed.
	 *
	 * @return {?Object} The copy.
	 */
	function readCopy() {
		try {
			const copy = JSON.parse(
				window.localStorage.getItem( COPY_KEY ) || 'null'
			);
			return copy &&
				copy.session &&
				typeof copy.session.token === 'string' &&
				Number.isFinite( copy.session.expiresAt ) &&
				typeof copy.hint === 'string'
				? copy
				: null;
		} catch {
			return null;
		}
	}

	/**
	 * Stores or removes the copy. Without storage every page view mints, as before.
	 *
	 * @param {?Object} copy The copy, or null to remove it.
	 */
	function writeCopy( copy ) {
		try {
			if ( copy ) {
				window.localStorage.setItem( COPY_KEY, JSON.stringify( copy ) );
			} else {
				window.localStorage.removeItem( COPY_KEY );
			}
		} catch {
			// Storage unavailable or full.
		}
	}

	/**
	 * Whether a copy may be handed to the widget for the current login.
	 *
	 * @param {?Object} copy  The copy.
	 * @param {?string} value The hint's value.
	 * @return {boolean} True while it belongs to this login and API and has more than the renewal margin left.
	 */
	function usable( copy, value ) {
		return (
			!! copy &&
			value !== null &&
			copy.hint === value &&
			copy.api === API &&
			copy.session.expiresAt - Date.now() > RENEW_BEFORE_MS
		);
	}

	/**
	 * Runs a task while no other tab of the browser runs it (a Web Lock), or at once without Web Locks.
	 *
	 * @param {function(): (Object|Promise<Object>)} task The task.
	 * @return {Promise} The task's result.
	 */
	function exclusive( task ) {
		const locks = window.navigator && window.navigator.locks;
		if ( ! locks || typeof locks.request !== 'function' ) {
			return Promise.resolve().then( task );
		}
		return Promise.resolve()
			.then( () => locks.request( LOCK_NAME, task ) )
			.catch( task );
	}

	/**
	 * One mint: a nonce from WordPress, then the token.
	 *
	 * @param {?string} value The hint's value when the request left.
	 * @return {Promise<{copy: ?Object, ended: boolean}>} The new copy, or why there is none.
	 */
	function request( value ) {
		const controller = window.AbortController
			? new window.AbortController()
			: null;
		const abort = controller
			? window.setTimeout( () => controller.abort(), MINT_ABORT_MS )
			: 0;
		const signal = controller ? controller.signal : undefined;
		return post( boot.nonceUrl, '', signal )
			.then( ( response ) =>
				response.text().then( ( text ) => {
					const nonce = text.trim();
					// WordPress's answer to a visitor who is not logged in.
					if ( nonce === '0' ) {
						return { copy: null, ended: true };
					}
					return response.ok && nonce
						? mint( nonce, value, signal )
						: { copy: null, ended: false };
				} )
			)
			.catch( () => ( { copy: null, ended: false } ) )
			.then( ( result ) => {
				window.clearTimeout( abort );
				return result;
			} );
	}

	/**
	 * A same-origin form POST with the visitor's cookies. The nonce is asked for by POST too, so no cache answers it.
	 *
	 * @param {string}       url    The address.
	 * @param {string}       body   The form's encoded fields.
	 * @param {?AbortSignal} signal Ends the request.
	 * @return {Promise<Response>} The answer.
	 */
	function post( url, body, signal ) {
		return window.fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded',
			},
			body,
			signal,
		} );
	}

	/**
	 * The request to the mint endpoint.
	 *
	 * @param {string}       nonce  The nonce WordPress gave to this login.
	 * @param {?string}      value  The hint's value when the request left.
	 * @param {?AbortSignal} signal Ends the request.
	 * @return {Promise<{copy: ?Object, ended: boolean}>} The new copy, or why there is none.
	 */
	function mint( nonce, value, signal ) {
		const sentAt = Date.now();
		const body =
			'action=' +
			encodeURIComponent( boot.action ) +
			'&nonce=' +
			encodeURIComponent( nonce );
		return post( boot.ajaxUrl, body, signal ).then( ( response ) => {
			if ( response.status === 401 ) {
				return { copy: null, ended: true };
			}
			return response.ok
				? response.json().then( ( answer ) => ( {
						copy: toCopy(
							answer && answer.success ? answer.data : null,
							value,
							sentAt
						),
						ended: false,
					} ) )
				: { copy: null, ended: false };
		} );
	}

	/**
	 * The copy of a mint answer. The expiry follows this browser's clock: the token's lifetime (`expiresIn`) counted
	 * from when the request left; an answer without it falls back to the server's `expiresAt`.
	 *
	 * @param {?Object} data   The answer's `data`.
	 * @param {?string} value  The hint's value when the request left.
	 * @param {number}  sentAt When the request left.
	 * @return {?Object} The copy.
	 */
	function toCopy( data, value, sentAt ) {
		if ( ! data || typeof data.token !== 'string' || ! data.token ) {
			return null;
		}
		const lifetime = Number( data.expiresIn );
		const expiresAt =
			lifetime > 0 ? sentAt + lifetime * 1000 : Number( data.expiresAt );
		if ( ! Number.isFinite( expiresAt ) ) {
			return null;
		}
		return {
			session: {
				token: data.token,
				expiresAt,
				sub: String( data.sub || '' ),
				logoutUrl: String( data.logoutUrl || '' ),
			},
			hint: String( data.hint || value || '' ),
			sub: String( data.sub || '' ),
			api: API,
			mintedAt: Date.now(),
		};
	}

	/**
	 * A session for the current login: the stored copy while it is usable, else a new one. Calls in this tab share
	 * one request, and the lock makes other tabs wait and take the copy this one stores.
	 *
	 * @param {Object}  [options]
	 * @param {?string} [options.rejected] A token the API rejected: never reused.
	 * @return {Promise<{copy: ?Object, ended: boolean}>} The session, or why there is none.
	 */
	function obtain( options ) {
		const rejected = ( options && options.rejected ) || null;
		if ( minting ) {
			return rejected ? minting.then( () => obtain( options ) ) : minting;
		}
		minting = exclusive( () => {
			const value = hint();
			if ( value === null ) {
				return { copy: null, ended: true };
			}
			const copy = readCopy();
			if ( usable( copy, value ) && copy.session.token !== rejected ) {
				return { copy, ended: false };
			}
			return request( value ).then( ( result ) => {
				if ( result.copy ) {
					writeCopy( result.copy );
				} else if ( result.ended ) {
					writeCopy( null );
				}
				return result;
			} );
		} ).then(
			( result ) => {
				minting = null;
				return result;
			},
			() => {
				minting = null;
				return { copy: null, ended: false };
			}
		);
		return minting;
	}

	/**
	 * Schedules the next renewal.
	 *
	 * @param {number}  delay   Milliseconds.
	 * @param {Object=} options For obtain().
	 */
	function schedule( delay, options ) {
		window.clearTimeout( timer );
		timer = window.setTimeout( () => {
			timer = null;
			retrying = false;
			refresh( options );
		}, delay );
	}

	/**
	 * A growing delay: 30 s, doubling, at most 10 minutes.
	 *
	 * @param {number} attempt 1 for the first retry.
	 * @return {number} Milliseconds.
	 */
	function backoff( attempt ) {
		return Math.min(
			RETRY_BASE_MS * Math.pow( 2, Math.max( 0, attempt - 1 ) ),
			RETRY_MAX_MS
		);
	}

	/**
	 * Hands a session to the running widget, first clearing the state of another user.
	 *
	 * @param {Object} copy The session's copy.
	 * @return {Promise} Settled once the widget has it.
	 */
	function deliver( copy ) {
		const widget = window.Quelora;
		const same = current && current.session.token === copy.session.token;
		current = copy;
		schedule(
			Math.max(
				copy.session.expiresAt - Date.now() - RENEW_BEFORE_MS,
				MIN_DELAY_MS
			)
		);
		if ( ! widgetReady || ! widget || same ) {
			return Promise.resolve();
		}
		const clear = switchTo( widget, copy.sub );
		widgetSub = copy.sub;
		return clear.then( () => widget.setSession( copy.session ) );
	}

	/**
	 * The session ended (no hint, or the server refused): nothing of it stays in this browser.
	 */
	function end() {
		window.clearTimeout( timer );
		timer = null;
		retrying = false;
		writeCopy( null );
		releasePush();
		const widget = window.Quelora;
		if ( widgetReady && widget && widgetSub !== '' ) {
			widget.clearSession();
		}
		widgetSub = widgetReady ? '' : widgetSub;
		current = null;
	}

	/**
	 * Acts on the outcome of obtain().
	 *
	 * @param {{copy: ?Object, ended: boolean}} result
	 * @return {Promise|undefined} Settled once the widget has the session.
	 */
	function settle( result ) {
		if ( result.copy ) {
			failures = 0;
			return deliver( result.copy );
		}
		if ( result.ended ) {
			if ( hint() !== null ) {
				dropHint();
			}
			end();
			return;
		}
		// A network fault, a timeout or a server error: try again later, for as long as the hint is there.
		retrying = true;
		schedule( backoff( ++failures ) );
	}

	/**
	 * Gets a session (reused or minted) and hands it over.
	 *
	 * @param {Object=} options For obtain().
	 * @return {Promise} Settled once handled.
	 */
	function refresh( options ) {
		if ( hint() === null ) {
			end();
			return Promise.resolve();
		}
		return obtain( options ).then( settle );
	}

	/**
	 * Brings the widget's session in line with the hint and the copy: on return to the tab, on a restored page, back
	 * online, and when another tab changed the copy.
	 */
	function check() {
		if ( ! widgetReady ) {
			return;
		}
		const value = hint();
		if ( value === null ) {
			if ( current || widgetSub !== '' ) {
				end();
			}
			return;
		}
		const copy = readCopy();
		if (
			usable( copy, value ) &&
			( ! current || copy.session.token !== current.session.token )
		) {
			failures = 0;
			deliver( copy );
			return;
		}
		const stale =
			! current ||
			current.hint !== value ||
			current.session.expiresAt - Date.now() <= RENEW_BEFORE_MS;
		if ( stale && ! retrying ) {
			refresh();
		}
	}

	/**
	 * The widget reports a token rejected by the API. A token rejected within a minute of its mint, again and again,
	 * points at a server that drops the `Authorization` header: the next mints wait longer each time.
	 */
	function onTokenInvalid() {
		if ( ! started || hint() === null ) {
			return;
		}
		const rejected = current ? current.session.token : null;
		const fresh = current && Date.now() - current.mintedAt < FRESH_MS;
		rejections = fresh ? rejections + 1 : 1;
		if ( rejections >= WARN_AFTER && ! warned && window.console ) {
			warned = true;
			window.console.warn(
				'[Quelora] The site rejected new session tokens ' +
					rejections +
					' times in a row. The web server may be removing the Authorization header from requests to ' +
					'the REST API; on Apache, add `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` to .htaccess.'
			);
		}
		if ( rejections <= 1 ) {
			refresh( { rejected } );
		} else {
			retrying = true;
			schedule( backoff( rejections - 1 ), { rejected } );
		}
	}

	/**
	 * Loads the stylesheet and the widget, then starts it with the session in place.
	 */
	function start() {
		if ( started ) {
			return;
		}
		started = true;

		// The widget starts only once its stylesheet applies: a bar drawn unstyled first changes size when the
		// stylesheet arrives, and moves the content below it (layout shift). A stylesheet that fails to load must
		// not keep the widget from starting.
		const styled = new Promise( ( resolve ) => {
			const css = document.createElement( 'link' );
			css.rel = 'stylesheet';
			css.href = boot.base + 'css/quelora.min.css?ver=' + boot.ver;
			css.onload = resolve;
			css.onerror = resolve;
			document.head.appendChild( css );
		} );

		const value = hint();
		const previous = readCopy();
		const pending =
			value === null
				? Promise.resolve( { copy: null, ended: true } )
				: obtain();
		// A slow mint does not hold the widget back: it starts as a guest and gets the session when it arrives.
		const session = Promise.race( [
			pending,
			new Promise( ( resolve ) =>
				window.setTimeout(
					() => resolve( { copy: null, ended: false, late: true } ),
					BOOT_WAIT_MS
				)
			),
		] );
		const loaded = new Promise( ( resolve ) => {
			const script = document.createElement( 'script' );
			script.type = 'module';
			script.src = boot.base + 'quelora.js?ver=' + boot.ver;
			script.onload = resolve;
			document.body.appendChild( script );
		} );

		Promise.all( [ session, loaded, styled ] ).then( ( [ result ] ) => {
			const widget = window.Quelora;
			if ( ! widget ) {
				return;
			}
			// What the widget's storage may hold: the previous copy's user, unknown without a copy.
			widgetSub = previous ? previous.sub : null;
			let ready;
			if ( result.copy ) {
				ready = switchTo( widget, result.copy.sub ).then( () => {
					widgetSub = result.copy.sub;
					current = result.copy;
					return widget.setSession( result.copy.session );
				} );
			} else if (
				value !== null &&
				! result.ended &&
				previous &&
				previous.hint === value
			) {
				// Same login, no new token yet: what the widget stored is this user's own.
				ready = Promise.resolve();
			} else {
				// Without a session of this login, whatever an earlier session left must not reach the widget.
				ready = Promise.resolve( widget.clearSession() ).then( () => {
					widgetSub = '';
				} );
			}
			ready.then( () => {
				widgetReady = true;
				widget.init();
				if ( result.copy ) {
					deliver( result.copy );
				} else if ( result.late ) {
					pending.then( settle );
				} else {
					settle( result );
				}
			} );
		} );
	}

	window.QueloraLoader = { start };

	// Logged out: the copy and the push subscription go at once, whether or not this page loads the widget.
	if ( hint() === null ) {
		writeCopy( null );
		releasePush();
	}

	window.addEventListener( 'quelora:token-invalid', onTokenInvalid );
	window.addEventListener( 'pageshow', check );
	window.addEventListener( 'online', check );
	window.addEventListener( 'storage', ( event ) => {
		if ( ! event || event.key === COPY_KEY || event.key === null ) {
			check();
		}
	} );
	document.addEventListener( 'visibilitychange', () => {
		if ( document.visibilityState !== 'hidden' ) {
			check();
		}
	} );

	if ( String( window.location.hash ).indexOf( '#QUELORA-' ) === 0 ) {
		start();
		return;
	}

	const targets = document.querySelectorAll( boot.selectors );
	if ( ! targets.length ) {
		return;
	}

	// After the work the page needs for its first paint.
	const later = ( callback ) =>
		window.requestIdleCallback
			? window.requestIdleCallback( callback )
			: window.setTimeout( callback, 0 );
	if ( 'IntersectionObserver' in window ) {
		const observer = new window.IntersectionObserver(
			( entries ) => {
				if ( entries.some( ( entry ) => entry.isIntersecting ) ) {
					observer.disconnect();
					later( start );
				}
			},
			{ rootMargin: '800px 0px' }
		);
		Array.prototype.forEach.call( targets, ( target ) =>
			observer.observe( target )
		);
	} else {
		window.setTimeout( start, 3000 );
	}
	[ 'pointerdown', 'keydown' ].forEach( ( type ) =>
		window.addEventListener( type, start, { once: true, passive: true } )
	);
} )( window );
