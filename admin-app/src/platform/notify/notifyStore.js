/**
 * The state behind the app's confirmations, prompts and toasts (specs/admin-ui-porting.md §2.8): one dialog at a
 * time, later ones waiting their turn, and the latest toast. NotifyProvider renders it; useConfirm, usePrompt and
 * useNotify write to it.
 *
 * Everything a caller passes is kept as text. There is no HTML option, and values that are not strings are
 * converted with String(), so neither markup nor a React element can reach the dialogs: the dashboard's
 * sweetalert2 `html:` popups rendered comment text as HTML in wp-admin (finding C2).
 *
 * This module has no imports, so it runs under `node --test` as is.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * A value as text: `''` for null and undefined, String() for anything else.
 *
 * @param {unknown} value The value.
 * @return {string} The text.
 */
export function toText( value ) {
	return value === null || value === undefined ? '' : String( value );
}

/**
 * The options of a confirmation, as text.
 *
 * @param {Object} options
 * @param {string} [options.title]       Title.
 * @param {string} [options.text]        Message.
 * @param {string} [options.confirmText] Label of the confirming button.
 * @param {string} [options.cancelText]  Label of the cancelling button.
 * @param {string} [options.tone]        `danger` for destructive actions, otherwise `default`.
 * @return {Object} The options.
 */
function confirmOptions( options = {} ) {
	return {
		title: toText( options.title ),
		text: toText( options.text ),
		confirmText: toText( options.confirmText ),
		cancelText: toText( options.cancelText ),
		tone: options.tone === 'danger' ? 'danger' : 'default',
	};
}

/**
 * The options of a prompt, as text.
 *
 * @param {Object}  options
 * @param {string}  [options.title]        Title.
 * @param {string}  [options.text]         Message above the field.
 * @param {string}  [options.label]        Label of the field.
 * @param {string}  [options.placeholder]  Placeholder of the field.
 * @param {string}  [options.defaultValue] Initial value.
 * @param {boolean} [options.multiline]    A text area instead of a line.
 * @param {boolean} [options.required]     Whether an empty answer is refused.
 * @param {number}  [options.maxLength]    Maximum length of the answer.
 * @param {string}  [options.confirmText]  Label of the confirming button.
 * @param {string}  [options.cancelText]   Label of the cancelling button.
 * @return {Object} The options.
 */
function promptOptions( options = {} ) {
	return {
		title: toText( options.title ),
		text: toText( options.text ),
		label: toText( options.label ),
		placeholder: toText( options.placeholder ),
		defaultValue: toText( options.defaultValue ),
		multiline: Boolean( options.multiline ),
		required: Boolean( options.required ),
		maxLength:
			Number.isInteger( options.maxLength ) && options.maxLength > 0
				? options.maxLength
				: undefined,
		confirmText: toText( options.confirmText ),
		cancelText: toText( options.cancelText ),
	};
}

/**
 * The value a dialog resolves with when it is dismissed (Cancel, Escape, a click on the backdrop).
 *
 * @param {string} kind `confirm` or `prompt`.
 * @return {boolean|null} `false` for a confirmation, `null` for a prompt.
 */
export function dismissedValue( kind ) {
	return kind === 'confirm' ? false : null;
}

/**
 * Creates the store.
 *
 * @return {Object} `{ confirm, prompt, settle, dismiss, notify, closeToast, getSnapshot, subscribe }`.
 */
export function createNotifyStore() {
	let nextId = 1;
	const waiting = [];
	const listeners = new Set();
	let state = { dialog: null, toast: null };

	const emit = ( next ) => {
		state = next;
		listeners.forEach( ( listener ) => listener() );
	};

	const showNext = () => {
		const next = waiting.shift() || null;
		emit( { ...state, dialog: next } );
	};

	const open = ( kind, options ) =>
		new Promise( ( resolve ) => {
			const dialog = { id: nextId++, kind, options, resolve };
			if ( state.dialog ) {
				waiting.push( dialog );
			} else {
				emit( { ...state, dialog } );
			}
		} );

	/**
	 * Resolves the dialog on screen and shows the next one. A stale id (a dialog already settled) is ignored, so
	 * a double click resolves once.
	 *
	 * @param {number}              id    The dialog.
	 * @param {boolean|string|null} value What its promise resolves with.
	 */
	const settle = ( id, value ) => {
		const dialog = state.dialog;
		if ( ! dialog || dialog.id !== id ) {
			return;
		}
		dialog.resolve( value );
		showNext();
	};

	return {
		/**
		 * Asks for a confirmation.
		 *
		 * @param {Object} options See confirmOptions().
		 * @return {Promise<boolean>} Whether the user confirmed.
		 */
		confirm: ( options ) => open( 'confirm', confirmOptions( options ) ),

		/**
		 * Asks for a text.
		 *
		 * @param {Object} options See promptOptions().
		 * @return {Promise<string|null>} The text, or null when the user cancelled.
		 */
		prompt: ( options ) => open( 'prompt', promptOptions( options ) ),

		settle,

		/**
		 * Dismisses the dialog on screen: false for a confirmation, null for a prompt.
		 *
		 * @param {number} id The dialog.
		 */
		dismiss: ( id ) => {
			if ( state.dialog && state.dialog.id === id ) {
				settle( id, dismissedValue( state.dialog.kind ) );
			}
		},

		/**
		 * Shows a toast, replacing the one on screen.
		 *
		 * @param {string} message  The message.
		 * @param {string} severity `success`, `info`, `warning` or `error`.
		 */
		notify: ( message, severity = 'success' ) => {
			emit( {
				...state,
				toast: {
					id: nextId++,
					open: true,
					message: toText( message ),
					severity: [
						'success',
						'info',
						'warning',
						'error',
					].includes( severity )
						? severity
						: 'info',
				},
			} );
		},

		/**
		 * Hides a toast; a stale id is ignored. The toast stays in the state, closed, so it can animate out.
		 *
		 * @param {number} id The toast.
		 */
		closeToast: ( id ) => {
			if ( state.toast && state.toast.id === id && state.toast.open ) {
				emit( { ...state, toast: { ...state.toast, open: false } } );
			}
		},

		getSnapshot: () => state,

		subscribe: ( listener ) => {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
	};
}
