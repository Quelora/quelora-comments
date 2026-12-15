/**
 * The app's admin API client, built from the bootstrap object. An expired session is announced on `window`
 * (SESSION_EXPIRED_EVENT); the shell shows the notice.
 *
 * SPDX-License-Identifier: MIT
 */
import { getBootstrap } from '../bootstrap';
import { createHttpClient, SESSION_EXPIRED_EVENT } from './client';

const { restRoot, nonce, ajaxUrl } = getBootstrap();

const http = createHttpClient( {
	restRoot,
	nonce,
	ajaxUrl,
	onSessionExpired: () =>
		window.dispatchEvent( new window.CustomEvent( SESSION_EXPIRED_EVENT ) ),
} );

export { SESSION_EXPIRED_EVENT };
export default http;
