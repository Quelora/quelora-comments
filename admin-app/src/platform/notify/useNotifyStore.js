/**
 * The store of the NotifyProvider above the caller.
 *
 * SPDX-License-Identifier: MIT
 */
import { useContext } from 'react';
import { NotifyContext } from './NotifyContext';

/**
 * @return {Object} The store (notifyStore.js).
 * @throws {Error} Outside a NotifyProvider: a programming error.
 */
export function useNotifyStore() {
	const store = useContext( NotifyContext );
	if ( ! store ) {
		throw new Error( 'The notify hooks need a NotifyProvider.' );
	}
	return store;
}
