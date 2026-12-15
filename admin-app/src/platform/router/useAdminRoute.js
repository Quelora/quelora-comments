/**
 * The current route, as the admin page's query parameters (`{ page, tab, view, post… }`), re-rendering on every
 * route change.
 *
 * SPDX-License-Identifier: MIT
 */
import { useMemo, useSyncExternalStore } from 'react';
import { subscribe } from './navigate';

const currentSearch = () => window.location.search;

/**
 * @return {Object<string, string>} The route's parameters.
 */
export function useAdminRoute() {
	const search = useSyncExternalStore( subscribe, currentSearch );
	return useMemo(
		() => Object.fromEntries( new URLSearchParams( search ) ),
		[ search ]
	);
}
