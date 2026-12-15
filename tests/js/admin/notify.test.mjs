/**
 * The store behind confirmations, prompts and toasts (admin-app/src/platform/notify/notifyStore.js,
 * specs/admin-ui-porting.md T6): what each answer resolves with, one dialog at a time, and text only.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	createNotifyStore,
	toText,
} from '../../../admin-app/src/platform/notify/notifyStore.js';

const XSS = '<img src=x onerror=alert(1)>';

test( 'a confirmation resolves true on OK and false when dismissed', async () => {
	const store = createNotifyStore();

	const ok = store.confirm( { title: 'Delete?' } );
	store.settle( store.getSnapshot().dialog.id, true );
	assert.equal( await ok, true );
	assert.equal( store.getSnapshot().dialog, null );

	// Cancel, Escape and a click on the backdrop all dismiss.
	const dismissed = store.confirm( { title: 'Delete?' } );
	store.dismiss( store.getSnapshot().dialog.id );
	assert.equal( await dismissed, false );
} );

test( 'a prompt resolves with the text, or null when dismissed', async () => {
	const store = createNotifyStore();

	const answered = store.prompt( { title: 'Reason', multiline: true } );
	assert.equal( store.getSnapshot().dialog.kind, 'prompt' );
	assert.equal( store.getSnapshot().dialog.options.multiline, true );
	store.settle( store.getSnapshot().dialog.id, 'Spam' );
	assert.equal( await answered, 'Spam' );

	const dismissed = store.prompt( { title: 'Reason' } );
	store.dismiss( store.getSnapshot().dialog.id );
	assert.equal( await dismissed, null );

	const empty = store.prompt( { title: 'Reason' } );
	store.settle( store.getSnapshot().dialog.id, '' );
	assert.equal( await empty, '', 'An empty answer is not a cancellation.' );
} );

test( 'dialogs wait their turn, and a stale or repeated answer is ignored', async () => {
	const store = createNotifyStore();
	const seen = [];
	store.subscribe( () =>
		seen.push( store.getSnapshot().dialog?.id ?? null )
	);

	const first = store.confirm( { title: 'One' } );
	const second = store.prompt( { title: 'Two' } );
	const firstId = store.getSnapshot().dialog.id;
	assert.equal( store.getSnapshot().dialog.options.title, 'One' );

	store.settle( firstId, true );
	store.settle( firstId, false );
	assert.equal( await first, true );
	assert.equal( store.getSnapshot().dialog.options.title, 'Two' );

	store.dismiss( firstId );
	assert.equal( store.getSnapshot().dialog.options.title, 'Two' );
	store.settle( store.getSnapshot().dialog.id, 'two' );
	assert.equal( await second, 'two' );
	assert.equal( store.getSnapshot().dialog, null );
	assert.equal( seen.at( -1 ), null );
} );

test( 'every option is kept as text: markup stays literal and elements become strings', () => {
	const store = createNotifyStore();
	store.confirm( {
		title: XSS,
		text: `Hide the comment "${ XSS }"?`,
		confirmText: { $$typeof: Symbol.for( 'react.element' ) },
		tone: 'nonsense',
		html: '<b>ignored</b>',
	} );
	const { options } = store.getSnapshot().dialog;

	assert.equal( options.title, XSS );
	assert.equal( options.text, `Hide the comment "${ XSS }"?` );
	assert.equal( typeof options.confirmText, 'string' );
	assert.equal( options.tone, 'default' );
	assert.equal( 'html' in options, false, 'There is no HTML option.' );
	assert.equal( toText( null ), '' );
	assert.equal( toText( 42 ), '42' );
} );

test( 'prompt options are normalized', () => {
	const store = createNotifyStore();
	store.prompt( { label: XSS, required: 1, maxLength: -3, defaultValue: 7 } );
	const { options } = store.getSnapshot().dialog;

	assert.equal( options.label, XSS );
	assert.equal( options.required, true );
	assert.equal( options.maxLength, undefined );
	assert.equal( options.defaultValue, '7' );
	assert.equal( options.multiline, false );
} );

test( 'a toast replaces the previous one and closes once', () => {
	const store = createNotifyStore();
	store.notify( XSS, 'error' );
	const first = store.getSnapshot().toast;
	assert.deepEqual(
		[ first.message, first.severity, first.open ],
		[ XSS, 'error', true ]
	);

	store.notify( 'Saved' );
	const second = store.getSnapshot().toast;
	assert.equal( second.severity, 'success' );
	assert.notEqual( second.id, first.id );

	store.closeToast( first.id );
	assert.equal(
		store.getSnapshot().toast.open,
		true,
		'A stale close is ignored.'
	);
	store.closeToast( second.id );
	assert.equal( store.getSnapshot().toast.open, false );
	assert.equal( store.getSnapshot().toast.message, 'Saved' );

	store.notify( 'x', 'bogus' );
	assert.equal( store.getSnapshot().toast.severity, 'info' );
} );
