/**
 * Confirmations, prompts and toasts for the ported screens (specs/admin-ui-porting.md §2.8), in place of the
 * dashboard's sweetalert2 popups and the settings page's own Snackbar.
 *
 * - useConfirm() → `confirm({ title, text, confirmText, cancelText, tone })` resolves true on OK, false on Cancel,
 *   Escape or a click outside.
 * - usePrompt() → `prompt({ title, text, label, placeholder, defaultValue, multiline, required, maxLength })`
 *   resolves with the text, or null on Cancel, Escape or a click outside.
 * - useNotify() → `notify( message, severity )` shows a toast that hides itself.
 *
 * The provider holds the store (./notifyStore.js); the dialogs and the toast (./NotifyLayer.jsx) are a chunk loaded
 * with the first dialog or toast and kept from then on, so the app's first download carries neither MUI's dialog
 * nor its text field.
 *
 * SPDX-License-Identifier: MIT
 */
import { lazy, Suspense, useMemo, useState, useSyncExternalStore } from 'react';
import { NotifyContext } from './NotifyContext';
import { createNotifyStore } from './notifyStore';

const NotifyLayer = lazy(
	() => import( /* webpackChunkName: "notify" */ './NotifyLayer' )
);

/**
 * @param {Object}          props
 * @param {React.ReactNode} props.children The app.
 * @return {Element} The provider, and its dialogs and toast once one was asked for.
 */
export default function NotifyProvider( { children } ) {
	const store = useMemo( () => createNotifyStore(), [] );
	const { dialog, toast } = useSyncExternalStore(
		store.subscribe,
		store.getSnapshot
	);
	const [ used, setUsed ] = useState( false );
	if ( ! used && ( dialog || toast ) ) {
		setUsed( true );
	}

	return (
		<NotifyContext.Provider value={ store }>
			{ children }
			{ used && (
				<Suspense fallback={ null }>
					<NotifyLayer store={ store } />
				</Suspense>
			) }
		</NotifyContext.Provider>
	);
}
