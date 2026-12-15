/**
 * The emotion cache of the app: class names `qlc-…` (no clash with other emotion users in wp-admin, such as the
 * block editor), every rule scoped to the root element, and mirrored for right-to-left languages.
 *
 * SPDX-License-Identifier: MIT
 */
import createCache from '@emotion/cache';
import { prefixer } from 'stylis';
import rtlPlugin from 'stylis-plugin-rtl';
import { scopePlugin } from './scopePlugin';

/**
 * The app's root element id; the PHP page prints `<div id="quelora-comments-root">`.
 */
export const ROOT_ID = 'quelora-comments-root';

/**
 * Builds the cache.
 *
 * @param {Object}  options     Options.
 * @param {boolean} options.rtl Whether the interface is right to left.
 * @return {Object} The emotion cache.
 */
export function createScopedCache( { rtl } ) {
	return createCache( {
		key: rtl ? 'qlc-rtl' : 'qlc',
		stylisPlugins: [
			scopePlugin( `#${ ROOT_ID }` ),
			...( rtl ? [ rtlPlugin ] : [] ),
			prefixer,
		],
	} );
}
