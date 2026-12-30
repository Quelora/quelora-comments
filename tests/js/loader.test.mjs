/**
 * Tests of the front-end loader (src/Frontend/loader.js), run with `node --test`.
 *
 * The loader is a classic inline script, so each test evaluates its source in a fresh VM context with a fake
 * `window`: cookies, fetch, timers, IntersectionObserver and a stand-in for the widget's host API (W4, W15).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SOURCE = readFileSync(
	new URL( '../../src/Frontend/loader.js', import.meta.url ),
	'utf8'
);

const BOOT = {
	base: 'https://example.test/wp-content/plugins/quelora-comments/widget/',
	ver: '1.2.3',
	ajaxUrl: '/wp-admin/admin-ajax.php',
	action: 'quelora_refresh_token',
	nonceUrl: '/wp-admin/admin-ajax.php?action=rest-nonce',
	hint: 'quelora_li',
	cookiePath: '/',
	cookieDomain: '',
	selectors: '.ql-deterministic,[data-entity-anchor]',
};

const MINUTE_MS = 60 * 1000;
const START = Date.UTC( 2026, 11, 10, 12 );
const HINT = 'quelora_li=0123456789abcdef0123456789abcdef';
const COPY_KEY = 'quelora_loader_session:/';

/**
 * Lets pending promise callbacks run.
 */
async function settle() {
	for ( let i = 0; i < 20; i++ ) {
		await new Promise( ( resolve ) => setImmediate( resolve ) );
	}
}

/**
 * A mint endpoint answer.
 *
 * @param {number} status HTTP status.
 * @param {Object} [data] The `data` of a successful answer.
 */
function answer( status, data ) {
	return {
		status,
		ok: status >= 200 && status < 300,
		json: async () =>
			data ? { success: true, data } : { success: false },
	};
}

/**
 * WordPress's answer to the request for a nonce: text, not JSON.
 *
 * @param {string} text     The body: the nonce, or `0` when nobody is logged in.
 * @param {number} [status] HTTP status.
 */
function nonceAnswer( text, status = 200 ) {
	return {
		status,
		ok: status >= 200 && status < 300,
		text: async () => text,
	};
}

/**
 * A session as the mint endpoint returns it.
 *
 * @param {string} [token] The token.
 * @param {Object} [extra] Fields to change.
 */
function session( token = 'header.payload.signature', extra = {} ) {
	return {
		token,
		expiresAt: START + 15 * MINUTE_MS,
		expiresIn: 900,
		sub: 'a'.repeat( 64 ),
		logoutUrl: 'https://example.test/wp-login.php?action=logout',
		hint: '0123456789abcdef0123456789abcdef',
		...extra,
	};
}

/**
 * The detail the loader hands to `Quelora.setSession()` for a mint answered at `at`.
 *
 * @param {Object} minted The mint answer's data.
 * @param {number} [at]   When the request left.
 */
function detail( minted, at = START ) {
	return {
		token: minted.token,
		expiresAt: at + minted.expiresIn * 1000,
		sub: minted.sub,
		logoutUrl: minted.logoutUrl,
	};
}

/**
 * A fake browser's localStorage, shared between page views of one browser.
 */
function browserStorage() {
	const items = new Map();
	return {
		items,
		getItem: ( key ) => ( items.has( key ) ? items.get( key ) : null ),
		setItem: ( key, value ) => items.set( key, String( value ) ),
		removeItem: ( key ) => items.delete( key ),
	};
}

/**
 * Runs the loader in a fake browser.
 *
 * @param {Object}   options
 * @param {string}   [options.cookie]     The document's cookies.
 * @param {string}   [options.hash]       The location hash.
 * @param {number}   [options.anchors]    How many anchors the page holds.
 * @param {Object[]} [options.answers]    Mint answers, in order; a function answers when the test calls it.
 * @param {Object[]} [options.nonces]     Answers to the requests for a nonce, in order; then `nonce1`, `nonce2`...
 * @param {string}   [options.stylesheet] What the stylesheet does: 'load', 'error' or 'wait' (the test fires it).
 * @param {Object}   [options.storage]    The browser's localStorage (shared between page views).
 * @param {Object}   [options.clock]      `{ now }`, shared between page views.
 * @param {Object}   [options.locks]      A Web Locks stand-in.
 * @param {boolean}  [options.pushed]     Whether the browser holds a push subscription of the widget's worker.
 */
function run( {
	cookie = '',
	hash = '',
	anchors = 1,
	answers = [],
	nonces = [],
	stylesheet = 'load',
	storage = browserStorage(),
	clock = { now: START },
	locks = null,
	pushed = false,
} = {} ) {
	const cookies = new Map(
		cookie
			.split( ';' )
			.map( ( part ) => part.trim() )
			.filter( Boolean )
			.map( ( part ) => part.split( '=' ) )
	);
	const page = {
		requests: [],
		nonceRequests: [],
		widget: [],
		appended: [],
		cookieWrites: [],
		timers: [],
		listeners: {},
		documentListeners: {},
		observers: [],
		warnings: [],
		push: [],
		storage,
		clock,
		cookies,
	};
	const widget = {
		setSession: ( value ) => {
			// A copy in this realm: objects of the loader's context have another prototype.
			page.widget.push( [
				'setSession',
				JSON.parse( JSON.stringify( value ) ),
			] );
			return true;
		},
		clearSession: async () => {
			page.widget.push( [ 'clearSession' ] );
		},
		init: async () => {
			page.widget.push( [ 'init' ] );
		},
	};
	const document = {
		visibilityState: 'visible',
		get cookie() {
			return Array.from(
				cookies,
				( [ name, value ] ) => name + '=' + value
			).join( '; ' );
		},
		set cookie( value ) {
			page.cookieWrites.push( value );
			const [ pair ] = value.split( ';' );
			const [ name, content ] = pair.split( '=' );
			if ( /max-age=0/i.test( value ) ) {
				cookies.delete( name );
			} else {
				cookies.set( name, content );
			}
		},
		head: {
			appendChild: ( element ) => {
				page.appended.push( element );
				if ( stylesheet !== 'wait' ) {
					setImmediate( () => element[ 'on' + stylesheet ]() );
				}
			},
		},
		body: {
			appendChild: ( element ) => {
				page.appended.push( element );
				// The module defines the host API when it is evaluated, before its load event.
				setImmediate( () => {
					window.Quelora = widget;
					element.onload();
				} );
			},
		},
		createElement: ( tag ) => ( { tag } ),
		querySelectorAll: () =>
			Array.from( { length: anchors }, ( _, i ) => ( { anchor: i } ) ),
		addEventListener: ( type, listener ) => {
			( page.documentListeners[ type ] =
				page.documentListeners[ type ] || [] ).push( listener );
		},
	};
	const window = {
		QUELORA_BOOT: BOOT,
		QUELORA_CONFIG: { apiUrl: 'https://example.test/wp-json/quelora/v1' },
		document,
		location: { hash },
		localStorage: storage,
		navigator: {
			...( locks ? { locks } : {} ),
			serviceWorker: {
				getRegistration: async ( scope ) => {
					page.push.push( [ 'getRegistration', scope ] );
					return {
						pushManager: {
							getSubscription: async () =>
								pushed
									? {
											unsubscribe: async () => {
												page.push.push( [
													'unsubscribe',
												] );
												return true;
											},
										}
									: null,
						},
					};
				},
			},
		},
		console: { warn: ( message ) => page.warnings.push( message ) },
		fetch: ( url, init ) => {
			if ( url === BOOT.nonceUrl ) {
				page.nonceRequests.push( { url, init } );
				return Promise.resolve(
					nonces.shift() ||
						nonceAnswer( 'nonce' + page.nonceRequests.length )
				);
			}
			page.requests.push( { url, init } );
			const next = answers.shift();
			if ( typeof next === 'function' ) {
				return new Promise( ( resolve ) => next( resolve ) );
			}
			return Promise.resolve( next || answer( 500 ) );
		},
		setTimeout: ( callback, delay ) => {
			const timer = { callback, delay, cleared: false };
			page.timers.push( timer );
			return timer;
		},
		clearTimeout: ( timer ) => {
			if ( timer ) {
				timer.cleared = true;
			}
		},
		requestIdleCallback: ( callback ) => callback(),
		IntersectionObserver: class {
			constructor( callback, options ) {
				this.callback = callback;
				this.options = options;
				this.observed = [];
				page.observers.push( this );
			}
			observe( target ) {
				this.observed.push( target );
			}
			disconnect() {
				this.disconnected = true;
			}
		},
		addEventListener: ( type, listener ) => {
			( page.listeners[ type ] = page.listeners[ type ] || [] ).push(
				listener
			);
		},
	};
	class FakeDate extends Date {
		static now() {
			return clock.now;
		}
	}
	page.window = window;
	page.document = document;
	page.dispatch = ( type, event ) =>
		( page.listeners[ type ] || [] ).forEach( ( listener ) =>
			listener( event )
		);
	page.show = () =>
		( page.documentListeners.visibilitychange || [] ).forEach(
			( listener ) => listener()
		);
	page.approach = () =>
		page.observers.forEach( ( observer ) =>
			observer.callback( [ { isIntersecting: true } ] )
		);
	// The pending timers of a delay, or of any delay but the boot wait.
	page.pending = ( delay ) =>
		page.timers.filter(
			( timer ) =>
				! timer.cleared &&
				! timer.fired &&
				( delay === undefined
					? timer.delay !== 4000
					: timer.delay === delay )
		);
	page.fire = ( timer ) => {
		timer.fired = true;
		timer.callback();
	};
	page.copy = () => JSON.parse( storage.getItem( COPY_KEY ) || 'null' );

	vm.runInNewContext( SOURCE, { window, Date: FakeDate } );

	return page;
}

test( 'an anonymous visitor makes no token request and starts without a session', async () => {
	const page = run();

	page.approach();
	await settle();

	assert.equal( page.requests.length, 0 );
	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.equal(
		page.appended[ 0 ].href,
		BOOT.base + 'css/quelora.min.css?ver=1.2.3'
	);
	assert.equal( page.appended[ 1 ].type, 'module' );
	assert.equal( page.appended[ 1 ].src, BOOT.base + 'quelora.js?ver=1.2.3' );
} );

test( 'the widget starts only once its stylesheet has loaded', async () => {
	const page = run( { stylesheet: 'wait' } );

	page.approach();
	await settle();

	assert.deepEqual( page.widget, [] );
	assert.equal( page.appended[ 1 ].type, 'module', 'Both load in parallel.' );

	page.appended[ 0 ].onload();
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
} );

test( 'a stylesheet that fails to load does not keep the widget from starting', async () => {
	const page = run( { stylesheet: 'error' } );

	page.approach();
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
} );

test( 'a token-invalid event from an anonymous visitor makes no request', async () => {
	const page = run();
	page.approach();
	await settle();

	page.dispatch( 'quelora:token-invalid' );
	await settle();

	assert.equal( page.requests.length, 0 );
} );

test( 'nothing loads before the visitor approaches the anchor', async () => {
	const page = run( {
		cookie: HINT,
		answers: [ answer( 200, session() ) ],
	} );
	await settle();

	assert.equal( page.requests.length, 0 );
	assert.equal( page.appended.length, 0 );
	assert.equal( page.observers.length, 1 );
	assert.equal( page.observers[ 0 ].options.rootMargin, '800px 0px' );
} );

test( 'a page without anchors loads nothing', async () => {
	const page = run( { cookie: HINT, anchors: 0 } );
	await settle();

	assert.equal( page.observers.length, 0 );
	assert.equal( page.listeners.pointerdown, undefined );
	assert.equal( page.appended.length, 0 );
	assert.equal( page.requests.length, 0 );
} );

test( 'a Quelora link starts the widget at once', async () => {
	const page = run( { hash: '#QUELORA-Q-abc' } );
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.equal( page.observers.length, 0 );
} );

test( 'the first interaction starts the widget', async () => {
	const page = run();

	page.dispatch( 'pointerdown' );
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
} );

test( 'a logged-in user gets a token by same-origin POST, stored before the widget starts', async () => {
	const minted = session();
	const page = run( {
		cookie: 'other=x; ' + HINT,
		answers: [ answer( 200, minted ) ],
	} );

	page.approach();
	await settle();

	assert.equal( page.requests.length, 1 );
	const [ { url, init } ] = page.requests;
	assert.equal( url, '/wp-admin/admin-ajax.php' );
	assert.equal( init.method, 'POST' );
	assert.equal( init.credentials, 'same-origin' );
	assert.equal( init.body, 'action=quelora_refresh_token&nonce=nonce1' );
	// The nonce is not in the page, which may be cached: WordPress gives it, by a POST no cache answers.
	assert.equal( page.nonceRequests.length, 1 );
	assert.equal( page.nonceRequests[ 0 ].init.method, 'POST' );
	assert.equal( page.nonceRequests[ 0 ].init.credentials, 'same-origin' );
	// No copy of an earlier session: whatever the widget stored may be another user's.
	assert.deepEqual( page.widget, [
		[ 'clearSession' ],
		[ 'setSession', detail( minted ) ],
		[ 'init' ],
	] );
	const copy = page.copy();
	assert.equal( copy.hint, minted.hint );
	assert.equal( copy.sub, minted.sub );
	assert.equal( copy.session.token, minted.token );
} );

test( 'the expiry follows the browser clock, not the server clock', async () => {
	// A server clock one hour ahead of the browser's.
	const minted = session( 'skewed', { expiresAt: START + 75 * MINUTE_MS } );
	const page = run( { cookie: HINT, answers: [ answer( 200, minted ) ] } );

	page.approach();
	await settle();

	assert.equal( page.widget[ 1 ][ 1 ].expiresAt, START + 15 * MINUTE_MS );
	const [ renewal ] = page.pending();
	assert.equal( renewal.delay, 10 * MINUTE_MS );
} );

test( 'an answer without expiresIn falls back to expiresAt', async () => {
	const minted = session( 'old-shape' );
	delete minted.expiresIn;
	const page = run( { cookie: HINT, answers: [ answer( 200, minted ) ] } );

	page.approach();
	await settle();

	assert.equal( page.widget[ 1 ][ 1 ].expiresAt, minted.expiresAt );
} );

test( 'the next page view of the same login reuses the session without a request', async () => {
	const storage = browserStorage();
	const clock = { now: START };
	const minted = session();
	const first = run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, minted ) ],
	} );
	first.approach();
	await settle();

	clock.now = START + 2 * MINUTE_MS;
	const second = run( { cookie: HINT, storage, clock } );
	second.approach();
	await settle();

	assert.equal( second.requests.length, 0 );
	assert.deepEqual( second.widget, [
		[ 'setSession', detail( minted ) ],
		[ 'init' ],
	] );
	const [ renewal ] = second.pending();
	assert.equal( renewal.delay, 8 * MINUTE_MS );
} );

test( 'a session within five minutes of its expiry is not reused', async () => {
	const storage = browserStorage();
	const clock = { now: START };
	run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, session( 'first' ) ) ],
	} ).approach();
	await settle();

	clock.now = START + 11 * MINUTE_MS;
	const next = session( 'second' );
	const page = run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, next ) ],
	} );
	page.approach();
	await settle();

	assert.equal( page.requests.length, 1 );
	assert.deepEqual( page.widget, [
		[ 'setSession', detail( next, clock.now ) ],
		[ 'init' ],
	] );
} );

test( 'another login of the same user mints a new session and keeps the state', async () => {
	const storage = browserStorage();
	run( {
		cookie: HINT,
		storage,
		answers: [ answer( 200, session( 'first' ) ) ],
	} ).approach();
	await settle();

	const again = session( 'second', { hint: 'f'.repeat( 32 ) } );
	const page = run( {
		cookie: 'quelora_li=' + 'f'.repeat( 32 ),
		storage,
		answers: [ answer( 200, again ) ],
	} );
	page.approach();
	await settle();

	assert.equal( page.requests.length, 1 );
	assert.deepEqual( page.widget, [
		[ 'setSession', detail( again ) ],
		[ 'init' ],
	] );
} );

test( 'another user on the same browser mints and clears the previous user state first', async () => {
	const storage = browserStorage();
	run( {
		cookie: HINT,
		storage,
		answers: [ answer( 200, session( 'alice' ) ) ],
	} ).approach();
	await settle();

	const bob = session( 'bob', {
		hint: 'b'.repeat( 32 ),
		sub: 'b'.repeat( 64 ),
	} );
	const page = run( {
		cookie: 'quelora_li=' + 'b'.repeat( 32 ),
		storage,
		answers: [ answer( 200, bob ) ],
	} );
	page.approach();
	await settle();

	assert.equal( page.requests.length, 1 );
	assert.deepEqual( page.widget, [
		[ 'clearSession' ],
		[ 'setSession', detail( bob ) ],
		[ 'init' ],
	] );
	assert.equal( page.copy().sub, bob.sub );
} );

test( 'a logged-out page view clears the session and its copy', async () => {
	const storage = browserStorage();
	run( {
		cookie: HINT,
		storage,
		answers: [ answer( 200, session() ) ],
	} ).approach();
	await settle();

	const page = run( { storage } );
	page.approach();
	await settle();

	assert.equal( page.requests.length, 0 );
	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.equal( page.copy(), null );
} );

test( 'the token is renewed five minutes before it expires', async () => {
	const clock = { now: START };
	const first = session( 'first' );
	const second = session( 'second' );
	const page = run( {
		cookie: HINT,
		clock,
		answers: [ answer( 200, first ), answer( 200, second ) ],
	} );
	page.approach();
	await settle();

	const [ renewal ] = page.pending();
	assert.equal( renewal.delay, 10 * MINUTE_MS );

	clock.now = START + 10 * MINUTE_MS;
	page.fire( renewal );
	await settle();

	assert.equal( page.requests.length, 2 );
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( second, clock.now ),
	] );
} );

test( 'a tab coming back after the token expired renews it', async () => {
	const clock = { now: START };
	const fresh = session( 'fresh' );
	const page = run( {
		cookie: HINT,
		clock,
		answers: [ answer( 200, session( 'stale' ) ), answer( 200, fresh ) ],
	} );
	page.approach();
	await settle();

	// The tab was hidden: its timer did not run.
	clock.now = START + 40 * MINUTE_MS;
	page.show();
	await settle();

	assert.equal( page.requests.length, 2 );
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( fresh, clock.now ),
	] );

	// Back again soon after: nothing to do.
	clock.now += MINUTE_MS;
	page.show();
	page.dispatch( 'pageshow' );
	page.dispatch( 'online' );
	await settle();
	assert.equal( page.requests.length, 2 );
} );

test( 'a tab takes the session another tab renewed', async () => {
	const storage = browserStorage();
	const clock = { now: START };
	const page = run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, session( 'first' ) ) ],
	} );
	page.approach();
	await settle();

	clock.now = START + 10 * MINUTE_MS;
	const other = run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, session( 'second' ) ) ],
	} );
	other.approach();
	await settle();
	assert.equal( other.requests.length, 1 );

	page.dispatch( 'storage', { key: COPY_KEY } );
	await settle();

	assert.equal( page.requests.length, 1, 'no mint of its own' );
	assert.equal( page.widget[ page.widget.length - 1 ][ 1 ].token, 'second' );
} );

test( 'a tab whose hint disappeared learns the session ended', async () => {
	const page = run( { cookie: HINT, answers: [ answer( 200, session() ) ] } );
	page.approach();
	await settle();

	page.cookies.delete( 'quelora_li' );
	page.show();
	await settle();

	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'clearSession',
	] );
	assert.equal( page.copy(), null );
	assert.equal( page.requests.length, 1 );
} );

test( 'tabs of one browser share one mint through a Web Lock', async () => {
	const storage = browserStorage();
	let queue = Promise.resolve();
	const locks = {
		request: ( name, task ) => {
			const result = queue.then( () => task() );
			queue = result.catch( () => {} );
			return result;
		},
	};
	let release;
	const first = run( {
		cookie: HINT,
		storage,
		locks,
		answers: [ ( resolve ) => ( release = resolve ) ],
	} );
	const second = run( { cookie: HINT, storage, locks } );
	first.approach();
	second.approach();
	await settle();

	release( answer( 200, session( 'shared' ) ) );
	await settle();

	assert.equal( first.requests.length + second.requests.length, 1 );
	assert.equal( second.widget[ second.widget.length - 1 ][ 0 ], 'init' );
	assert.equal(
		second.widget.find( ( call ) => call[ 0 ] === 'setSession' )[ 1 ].token,
		'shared'
	);
} );

test( 'a slow mint does not hold the widget back', async () => {
	let release;
	const minted = session();
	const page = run( {
		cookie: HINT,
		answers: [ ( resolve ) => ( release = resolve ) ],
	} );
	page.approach();
	await settle();
	assert.deepEqual( page.widget, [] );

	const [ wait ] = page.pending( 4000 );
	page.fire( wait );
	await settle();
	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );

	release( answer( 200, minted ) );
	await settle();
	assert.deepEqual( page.widget, [
		[ 'clearSession' ],
		[ 'init' ],
		[ 'setSession', detail( minted ) ],
	] );
} );

test( 'a token rejected by the API is replaced by a new one', async () => {
	const clock = { now: START };
	const fresh = session( 'fresh' );
	const page = run( {
		cookie: HINT,
		clock,
		answers: [ answer( 200, session() ), answer( 200, fresh ) ],
	} );
	page.approach();
	await settle();

	clock.now = START + 2 * MINUTE_MS;
	page.dispatch( 'quelora:token-invalid' );
	await settle();

	assert.equal( page.requests.length, 2 );
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( fresh, clock.now ),
	] );
} );

test( 'tokens rejected right after their mint are retried with a growing delay and a console hint', async () => {
	const page = run( {
		cookie: HINT,
		answers: [
			answer( 200, session( 't1' ) ),
			answer( 200, session( 't2' ) ),
			answer( 200, session( 't3' ) ),
			answer( 200, session( 't4' ) ),
		],
	} );
	page.approach();
	await settle();

	page.dispatch( 'quelora:token-invalid' );
	await settle();
	assert.equal(
		page.requests.length,
		2,
		'the first rejection mints at once'
	);

	page.dispatch( 'quelora:token-invalid' );
	await settle();
	assert.equal( page.requests.length, 2, 'the second waits' );
	let [ retry ] = page.pending();
	assert.equal( retry.delay, 30 * 1000 );
	page.fire( retry );
	await settle();
	assert.equal( page.requests.length, 3 );
	assert.equal( page.warnings.length, 0 );

	page.dispatch( 'quelora:token-invalid' );
	await settle();
	[ retry ] = page.pending();
	assert.equal( retry.delay, 60 * 1000 );
	assert.equal( page.warnings.length, 1 );
	assert.match( page.warnings[ 0 ], /Authorization header/ );
} );

test( 'an ended session drops the hint and starts the widget without a session', async () => {
	const page = run( { cookie: HINT, answers: [ answer( 401 ) ] } );

	page.approach();
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.equal( page.cookieWrites.length, 1 );
	assert.match( page.cookieWrites[ 0 ], /^quelora_li=; Max-Age=0; path=\/$/ );
	assert.equal( page.copy(), null );

	page.dispatch( 'quelora:token-invalid' );
	await settle();
	assert.equal( page.requests.length, 1 );
} );

test( 'a login WordPress does not know ends the session without a token request', async () => {
	const page = run( { cookie: HINT, nonces: [ nonceAnswer( '0', 400 ) ] } );

	page.approach();
	await settle();

	assert.equal( page.requests.length, 0 );
	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.match( page.cookieWrites[ 0 ], /^quelora_li=; Max-Age=0; path=\/$/ );
	assert.equal( page.pending().length, 0, 'nothing is retried' );
} );

test( 'without a nonce no token is asked for, and the next try asks for both', async () => {
	const minted = session();
	const page = run( {
		cookie: HINT,
		nonces: [
			nonceAnswer( '<html>Bad gateway</html>', 502 ),
			nonceAnswer( '' ),
		],
		answers: [ answer( 200, minted ) ],
	} );
	page.approach();
	await settle();
	assert.equal( page.requests.length, 0 );
	assert.equal( page.cookieWrites.length, 0, 'the hint stays' );

	page.fire( page.pending()[ 0 ] );
	await settle();
	assert.equal( page.requests.length, 0 );

	page.fire( page.pending()[ 0 ] );
	await settle();
	assert.equal( page.requests.length, 1 );
	assert.match( page.requests[ 0 ].init.body, /&nonce=nonce3$/ );
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( minted ),
	] );
} );

test( 'a refused nonce is not sent again: each try asks for a new one', async () => {
	const minted = session();
	const page = run( {
		cookie: HINT,
		answers: [ answer( 403 ), answer( 200, minted ) ],
	} );
	page.approach();
	await settle();
	assert.equal( page.cookieWrites.length, 0, 'the hint stays' );

	page.fire( page.pending()[ 0 ] );
	await settle();
	assert.deepEqual(
		page.requests.map( ( { init } ) => init.body.split( '&nonce=' )[ 1 ] ),
		[ 'nonce1', 'nonce2' ]
	);
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( minted ),
	] );
} );

test( 'a failed mint keeps the hint and retries with a growing delay that never stops', async () => {
	const minted = session();
	const answers = Array.from( { length: 7 }, () => answer( 500 ) );
	answers.push( answer( 200, minted ) );
	const page = run( { cookie: HINT, answers } );
	page.approach();
	await settle();

	assert.deepEqual( page.widget, [ [ 'clearSession' ], [ 'init' ] ] );
	assert.equal( page.cookieWrites.length, 0 );
	const delays = [];
	for ( let i = 0; i < 7; i++ ) {
		const [ retry ] = page.pending();
		delays.push( retry.delay );
		page.fire( retry );
		await settle();
	}
	assert.deepEqual(
		delays,
		[ 30, 60, 120, 240, 480, 600, 600 ].map( ( s ) => s * 1000 )
	);
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [
		'setSession',
		detail( minted ),
	] );
} );

test( 'a failed mint on a known login keeps what the widget stored', async () => {
	const storage = browserStorage();
	const clock = { now: START };
	run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 200, session() ) ],
	} ).approach();
	await settle();

	clock.now = START + 12 * MINUTE_MS;
	const page = run( {
		cookie: HINT,
		storage,
		clock,
		answers: [ answer( 500 ) ],
	} );
	page.approach();
	await settle();

	assert.deepEqual( page.widget, [ [ 'init' ] ] );
} );

test( 'without a logged-in user the browser drops its push subscription', async () => {
	const page = run( { pushed: true, anchors: 0 } );
	await settle();

	assert.deepEqual( page.push, [
		[ 'getRegistration', BOOT.base ],
		[ 'unsubscribe' ],
	] );
} );

test( 'a logged-in user keeps their push subscription', async () => {
	const storage = browserStorage();
	const page = run( {
		pushed: true,
		cookie: HINT,
		storage,
		answers: [ answer( 200, session() ) ],
	} );
	page.approach();
	await settle();
	const next = run( { pushed: true, cookie: HINT, storage } );
	next.approach();
	await settle();

	assert.deepEqual( page.push, [] );
	assert.deepEqual( next.push, [] );
} );

test( 'a session that ended elsewhere drops the push subscription', async () => {
	const page = run( {
		pushed: true,
		cookie: HINT,
		answers: [ answer( 401 ) ],
	} );
	page.approach();
	await settle();

	assert.deepEqual( page.push, [
		[ 'getRegistration', BOOT.base ],
		[ 'unsubscribe' ],
	] );
} );

test( 'another user on the same browser drops the previous user push subscription', async () => {
	const storage = browserStorage();
	run( {
		cookie: HINT,
		storage,
		answers: [ answer( 200, session( 'alice' ) ) ],
	} ).approach();
	await settle();

	const bob = session( 'bob', {
		hint: 'b'.repeat( 32 ),
		sub: 'b'.repeat( 64 ),
	} );
	const page = run( {
		pushed: true,
		cookie: 'quelora_li=' + 'b'.repeat( 32 ),
		storage,
		answers: [ answer( 200, bob ) ],
	} );
	page.approach();
	await settle();

	assert.deepEqual( page.push, [
		[ 'getRegistration', BOOT.base ],
		[ 'unsubscribe' ],
	] );
	assert.deepEqual( page.widget[ page.widget.length - 1 ], [ 'init' ] );
} );
