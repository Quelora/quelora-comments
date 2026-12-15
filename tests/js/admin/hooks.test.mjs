/**
 * useDebounce and usePolling (admin-app/src/hooks/, specs/admin-ui-porting.md T7, decision D59).
 */
import { afterEach, beforeEach, mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { renderHook } from './support/react-hooks.mjs';
import useDebounce from '../../../admin-app/src/hooks/useDebounce.js';
import usePolling, {
	MIN_POLL_INTERVAL,
} from '../../../admin-app/src/hooks/usePolling.js';

/**
 * A stand-in for the browser's document: visibility and its change event.
 */
function fakeDocument() {
	const listeners = new Set();
	return {
		hidden: false,
		addEventListener: ( type, listener ) => listeners.add( listener ),
		removeEventListener: ( type, listener ) => listeners.delete( listener ),
		setHidden( hidden ) {
			this.hidden = hidden;
			listeners.forEach( ( listener ) => listener() );
		},
		listeners,
	};
}

beforeEach( () => {
	mock.timers.enable( { apis: [ 'setTimeout', 'setInterval' ] } );
	globalThis.document = fakeDocument();
} );
afterEach( () => {
	mock.timers.reset();
	delete globalThis.document;
} );

test( 'useDebounce follows the value once it stops changing', async () => {
	const hook = renderHook( ( value ) => useDebounce( value, 500 ), 'a' );
	assert.equal( hook.result.current, 'a' );

	hook.rerender( 'ab' );
	mock.timers.tick( 400 );
	hook.rerender( 'abc' );
	mock.timers.tick( 400 );
	assert.equal( hook.result.current, 'a' );

	mock.timers.tick( 100 );
	await new Promise( ( resolve ) => setImmediate( resolve ) );
	assert.equal( hook.result.current, 'abc' );
} );

test( 'usePolling calls at the interval, never more often than every 30 seconds', () => {
	let calls = 0;
	const hook = renderHook( () =>
		usePolling( () => calls++, { enabled: true, intervalMs: 5000 } )
	);
	assert.equal( calls, 0, 'No call on start: the page has just loaded.' );

	mock.timers.tick( 5000 );
	assert.equal( calls, 0, 'A 5 s interval is raised to the minimum.' );
	mock.timers.tick( MIN_POLL_INTERVAL - 5000 );
	assert.equal( calls, 1 );
	mock.timers.tick( MIN_POLL_INTERVAL );
	assert.equal( calls, 2 );

	hook.unmount();
	mock.timers.tick( MIN_POLL_INTERVAL * 3 );
	assert.equal( calls, 2, 'Nothing after unmount.' );
	assert.equal( document.listeners.size, 0 );
} );

test( 'usePolling pauses while the tab is hidden and catches up when it is shown', () => {
	let calls = 0;
	renderHook( () =>
		usePolling( () => calls++, { enabled: true, intervalMs: 60000 } )
	);
	mock.timers.tick( 60000 );
	assert.equal( calls, 1 );

	document.setHidden( true );
	mock.timers.tick( 60000 * 5 );
	assert.equal( calls, 1, 'Paused while hidden.' );

	document.setHidden( false );
	assert.equal( calls, 2, 'Called at once when shown again.' );
	mock.timers.tick( 60000 );
	assert.equal( calls, 3 );
} );

test( 'usePolling does nothing while disabled and stops when disabled', () => {
	let calls = 0;
	const hook = renderHook(
		( enabled ) => usePolling( () => calls++, { enabled } ),
		false
	);
	mock.timers.tick( MIN_POLL_INTERVAL * 2 );
	assert.equal( calls, 0 );

	hook.rerender( true );
	mock.timers.tick( MIN_POLL_INTERVAL );
	assert.equal( calls, 1 );

	hook.rerender( false );
	mock.timers.tick( MIN_POLL_INTERVAL * 2 );
	assert.equal( calls, 1 );
} );

test( 'usePolling starts hidden tabs paused', () => {
	document.hidden = true;
	let calls = 0;
	renderHook( () => usePolling( () => calls++, { enabled: true } ) );
	mock.timers.tick( MIN_POLL_INTERVAL * 2 );
	assert.equal( calls, 0 );
} );
