/**
 * The admin API client (specs/admin-ui-porting.md §2.4, §4.6). It replaces the dashboard's axios instance
 * (`api/axiosConfig.js` of quelora-dashboard) with `fetch` and keeps the surface the ported call sites use:
 * `http.get( url, { params } )`, `http.post( url, data )`… resolve to `{ data, status, headers }`, and a failed
 * request rejects with an error whose `response.data.error` holds the message.
 *
 * - URLs are relative to the REST root of the admin API, with pretty or plain permalinks (`?rest_route=`).
 * - Requests carry the `wp_rest` nonce and the WordPress cookies; no bearer token, no client header.
 * - Dictionary-compressed bodies (`{ dictionary, data }`) are expanded, as the dashboard did.
 * - WordPress errors (`{ code, message, data }`) get `error` = `message`, the field the screens read.
 * - An expired nonce (403 `rest_cookie_invalid_nonce`) is refreshed once through admin-ajax and the request retried.
 * - A 401, or a nonce that cannot be refreshed, reports an expired session; nothing redirects.
 *
 * This module has no imports, so it runs under `node --test` as is; platform/http/index.js builds the app's client.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * The window event the app listens to for an expired session.
 */
export const SESSION_EXPIRED_EVENT = 'qlc:session-expired';

/**
 * Expands a dictionary-compressed value: short keys become the dictionary's long keys, recursively.
 *
 * @param {unknown} value      The compressed value.
 * @param {Object}  dictionary Short key → long key.
 * @return {unknown} The expanded value.
 */
export function expandDictionary( value, dictionary ) {
	if ( typeof value !== 'object' || value === null ) {
		return value;
	}
	if ( Array.isArray( value ) ) {
		return value.map( ( item ) => expandDictionary( item, dictionary ) );
	}
	const expanded = {};
	for ( const [ key, item ] of Object.entries( value ) ) {
		const longKey = Object.prototype.hasOwnProperty.call( dictionary, key )
			? dictionary[ key ]
			: key;
		expanded[ longKey ] = expandDictionary( item, dictionary );
	}
	return expanded;
}

/**
 * A body with its dictionary compression undone, or the body as is.
 *
 * @param {unknown} body A parsed response body.
 * @return {unknown} The plain body.
 */
function plainBody( body ) {
	if (
		body &&
		typeof body === 'object' &&
		body.dictionary &&
		body.data !== undefined
	) {
		return expandDictionary( body.data, body.dictionary );
	}
	return body;
}

/**
 * Copies a WordPress error's `message` into `error`, the field the dashboard's screens read.
 *
 * @param {unknown} body A parsed error body.
 * @return {unknown} The body, with `error` when it had only `message`.
 */
export function normalizeError( body ) {
	if (
		body &&
		typeof body === 'object' &&
		! Array.isArray( body ) &&
		typeof body.message === 'string' &&
		body.error === undefined
	) {
		return { ...body, error: body.message };
	}
	return body;
}

/**
 * Appends one query parameter as axios serialized it: arrays as `key[]`, dates as ISO strings, objects as JSON;
 * `null` and `undefined` are left out.
 *
 * @param {URLSearchParams} search The query being built.
 * @param {string}          key    Parameter name.
 * @param {unknown}         value  Parameter value.
 */
function appendParam( search, key, value ) {
	if ( value === null || value === undefined ) {
		return;
	}
	if ( Array.isArray( value ) ) {
		value.forEach( ( item ) => appendParam( search, `${ key }[]`, item ) );
		return;
	}
	if ( value instanceof Date ) {
		search.append( key, value.toISOString() );
		return;
	}
	if ( typeof value === 'object' ) {
		search.append( key, JSON.stringify( value ) );
		return;
	}
	search.append( key, String( value ) );
}

/**
 * The full URL of an API path. The path may carry its own query string (`/client/users/x/ban?cid=local`); with
 * plain permalinks the REST root is `…/?rest_route=/quelora/v1/admin/` and the path extends `rest_route`.
 *
 * @param {string}                 restRoot REST root of the admin API, ending with `/`.
 * @param {string}                 path     Path under the root, as the dashboard wrote it (`/client/posts`).
 * @param {Object|URLSearchParams} [params] Query parameters.
 * @param {string}                 [base]   Base of a relative REST root (the page's URL).
 * @return {string} The URL.
 */
export function buildUrl( restRoot, path, params, base ) {
	const [ route, query = '' ] = String( path ).split( '?' );
	const relative = route.replace( /^\/+/, '' );
	const url = new URL( restRoot, base );
	const restRoute = url.searchParams.get( 'rest_route' );
	if ( restRoute !== null ) {
		url.searchParams.set(
			'rest_route',
			restRoute.replace( /\/?$/, '/' ) + relative
		);
	} else {
		url.pathname = url.pathname.replace( /\/?$/, '/' ) + relative;
	}
	new URLSearchParams( query ).forEach( ( value, key ) =>
		url.searchParams.append( key, value )
	);
	if ( params instanceof URLSearchParams ) {
		params.forEach( ( value, key ) =>
			url.searchParams.append( key, value )
		);
	} else if ( params && typeof params === 'object' ) {
		Object.entries( params ).forEach( ( [ key, value ] ) =>
			appendParam( url.searchParams, key, value )
		);
	}
	return url.toString();
}

/**
 * Reads a body: JSON when it parses, the text otherwise (as axios did).
 *
 * @param {Response} response A fetch response.
 * @return {Promise<unknown>} The body.
 */
async function readBody( response ) {
	const text = await response.text();
	if ( text === '' ) {
		return '';
	}
	try {
		return JSON.parse( text );
	} catch {
		return text;
	}
}

/**
 * Builds a client.
 *
 * @param {Object}       options
 * @param {string}       options.restRoot           REST root of the admin API.
 * @param {string}       options.nonce              The `wp_rest` nonce.
 * @param {string}       options.ajaxUrl            admin-ajax.php, which refreshes the nonce (`action=rest-nonce`).
 * @param {typeof fetch} [options.fetch]            The fetch implementation (tests).
 * @param {string}       [options.base]             Base of a relative REST root.
 * @param {() => void}   [options.onSessionExpired] Called when the session is over (401, or no fresh nonce).
 * @return {Object} The client: `request`, `get`, `delete`, `post`, `put`, `patch`.
 */
export function createHttpClient( {
	restRoot,
	nonce,
	ajaxUrl,
	fetch: fetchImpl = ( ...args ) => globalThis.fetch( ...args ),
	base = globalThis.location?.href,
	onSessionExpired = () => {},
} ) {
	let currentNonce = nonce;

	/**
	 * A fresh nonce from admin-ajax, or null when there is none (the user is logged out).
	 *
	 * @return {Promise<string|null>} The nonce.
	 */
	async function refreshNonce() {
		try {
			const url = new URL( ajaxUrl, base );
			url.searchParams.set( 'action', 'rest-nonce' );
			const response = await fetchImpl( url.toString(), {
				credentials: 'same-origin',
			} );
			const text = ( await response.text() ).trim();
			return response.ok && /^[a-f0-9]+$/i.test( text ) ? text : null;
		} catch {
			return null;
		}
	}

	/**
	 * Sends a request.
	 *
	 * @param {Object}                 config
	 * @param {string}                 config.url       Path under the REST root.
	 * @param {string}                 [config.method]  HTTP method (GET by default).
	 * @param {Object|URLSearchParams} [config.params]  Query parameters.
	 * @param {unknown}                [config.data]    Body: objects are sent as JSON; text, form data, a Blob
	 *                                                  (a file's slice) and bytes as they are.
	 * @param {Object}                 [config.headers] Extra headers.
	 * @param {AbortSignal}            [config.signal]  Cancels the request.
	 * @return {Promise<Object>} `{ data, status, statusText, headers, config }`.
	 */
	async function request( config ) {
		const method = ( config.method || 'GET' ).toUpperCase();
		const headers = {
			Accept: 'application/json',
			...config.headers,
			'X-WP-Nonce': currentNonce,
		};
		let body;
		if ( config.data !== undefined && method !== 'GET' ) {
			const raw =
				typeof config.data === 'string' ||
				( typeof FormData !== 'undefined' &&
					config.data instanceof FormData ) ||
				( typeof Blob !== 'undefined' &&
					config.data instanceof Blob ) ||
				config.data instanceof ArrayBuffer ||
				ArrayBuffer.isView( config.data ) ||
				config.data instanceof URLSearchParams;
			if ( raw ) {
				body = config.data;
			} else {
				body = JSON.stringify( config.data );
				headers[ 'Content-Type' ] = 'application/json';
			}
		}

		let response;
		try {
			response = await fetchImpl(
				buildUrl( restRoot, config.url, config.params, base ),
				{
					method,
					headers,
					body,
					credentials: 'same-origin',
					signal: config.signal,
				}
			);
		} catch ( cause ) {
			const error = new Error( 'Network Error', { cause } );
			error.code = 'ERR_NETWORK';
			error.config = config;
			throw error;
		}

		const result = {
			data: plainBody( await readBody( response ) ),
			status: response.status,
			statusText: response.statusText,
			headers: response.headers,
			config,
		};
		if ( response.ok ) {
			return result;
		}

		result.data = normalizeError( result.data );
		if (
			response.status === 403 &&
			result.data?.code === 'rest_cookie_invalid_nonce' &&
			! config.retried
		) {
			const fresh = await refreshNonce();
			if ( fresh ) {
				currentNonce = fresh;
				return request( { ...config, retried: true } );
			}
			onSessionExpired();
		} else if ( response.status === 401 ) {
			onSessionExpired();
		}

		const error = new Error(
			`Request failed with status code ${ response.status }`
		);
		error.response = result;
		error.config = config;
		throw error;
	}

	return {
		request,
		get: ( url, config = {} ) =>
			request( { ...config, url, method: 'GET' } ),
		delete: ( url, config = {} ) =>
			request( { ...config, url, method: 'DELETE' } ),
		post: ( url, data, config = {} ) =>
			request( { ...config, url, data, method: 'POST' } ),
		put: ( url, data, config = {} ) =>
			request( { ...config, url, data, method: 'PUT' } ),
		patch: ( url, data, config = {} ) =>
			request( { ...config, url, data, method: 'PATCH' } ),
	};
}
