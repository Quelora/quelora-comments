/**
 * The router's guard of unsaved changes (admin-app/src/platform/router/navigate.js, decision D117): while it is set,
 * a move to another route is asked first, the app's own and the browser's Back and Forward, and a refused Back
 * puts the page's URL back before the app renders the route it left.
 */
import { afterEach, beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';

const BASE = 'https://example.test/wp-admin/admin.php?page=quelora-comments';
const events = new EventTarget();
let href = `${ BASE }&tab=settings`;

globalThis.window = {
	get location() {
		return { href, search: new URL( href ).search };
	},
	history: {
		pushState: ( _state, _title, url ) => {
			href = String( url );
		},
		replaceState: ( _state, _title, url ) => {
			href = String( url );
		},
	},
	addEventListener: ( ...args ) => events.addEventListener( ...args ),
	removeEventListener: ( ...args ) => events.removeEventListener( ...args ),
};

const { guardNavigation, navigate, subscribe } =
	await import( '../../../admin-app/src/platform/router/navigate.js' );

/** The route's `tab` parameter. */
const tab = () => new URL( href ).searchParams.get( 'tab' );

let release = () => {};
beforeEach( () => {
	href = `${ BASE }&tab=settings`;
} );
afterEach( () => release() );

test( 'without a guard every move happens', () => {
	navigate( { tab: 'posts' } );
	assert.equal( tab(), 'posts' );
} );

test( 'the guard is asked before each move and may refuse it', () => {
	const asked = [];
	release = guardNavigation( ( params ) => {
		asked.push( params );
		return params.tab === 'settings';
	} );
	navigate( { tab: 'settings', section: 'captcha' } );
	assert.equal( new URL( href ).searchParams.get( 'section' ), 'captcha' );
	navigate( { tab: 'posts' } );
	assert.equal( tab(), 'settings', 'Refused: the page stays.' );
	navigate( { tab: 'posts' }, { force: true } );
	assert.equal( tab(), 'posts', 'Forced: the guard has asked already.' );
	assert.deepEqual( asked, [
		{ tab: 'settings', section: 'captcha' },
		{ tab: 'posts' },
	] );
} );

test( 'a refused Back puts the URL back and the app does not see it', () => {
	let renders = 0;
	release = guardNavigation( ( params ) => params.tab === 'settings' );
	const unsubscribe = subscribe( () => renders++ );
	navigate( { tab: 'settings', section: 'giphy' } );
	const settings = href;
	renders = 0;

	// The browser has gone back to another tab when popstate fires.
	href = `${ BASE }&tab=posts`;
	events.dispatchEvent( new Event( 'popstate' ) );
	assert.equal( href, settings );
	assert.equal( renders, 0 );

	// Back to another section of the tab is allowed.
	href = `${ BASE }&tab=settings&section=general`;
	events.dispatchEvent( new Event( 'popstate' ) );
	assert.equal( renders, 1 );
	unsubscribe();
} );

test( 'once removed, the guard no longer asks', () => {
	release = guardNavigation( () => false );
	release();
	navigate( { tab: 'users' } );
	assert.equal( tab(), 'users' );
	href = `${ BASE }&tab=reports`;
	events.dispatchEvent( new Event( 'popstate' ) );
	assert.equal( tab(), 'reports' );
} );
