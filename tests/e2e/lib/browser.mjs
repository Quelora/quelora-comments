/**
 * Browser helpers of the end-to-end suite: a visitor of the site (anonymous or one of the test users) with every
 * request of their browser recorded, and the widget's elements as the scenario uses them.
 *
 * Selectors are the widget's own classes and attributes (Quelora/quelora-comments-widget, js/), never its texts: the widget
 * picks its language from the member's settings.
 */
import { expect } from '@playwright/test';
import { oneLoginAtATime, site } from './site.mjs';

/**
 * Methods that change something. The widget must never repeat one on its own (widget change W10).
 */
const WRITE_METHODS = [ 'POST', 'PUT', 'PATCH', 'DELETE' ];

/**
 * The public API's path.
 */
export const API_PATH = '/wp-json/quelora/v1/';

/**
 * The mint endpoint's path.
 */
export const MINT_PATH = '/wp-admin/admin-ajax.php';

/**
 * Core's own action that gives a logged-in user the nonce of the token request. Its address is in every page.
 */
export const NONCE_URL = MINT_PATH + '?action=rest-nonce';

/**
 * What the plugin adds to a page, without the one mention of a nonce it may hold: the fixed address the loader asks
 * for one. The address must be there exactly, so any other text about a nonce stays for the caller to find.
 *
 * @param {string} parts The plugin's parts of the page.
 * @return {string} The parts without the address.
 */
export function withoutNonceUrl( parts ) {
	const entry =
		'"nonceUrl":' + JSON.stringify( NONCE_URL ).replaceAll( '/', '\\/' );
	expect( parts ).toContain( entry );
	return parts.replace( entry, '' );
}

/**
 * One visitor: a browser context of their own, its requests and the page they look at.
 */
export class Visitor {
	/**
	 * @param {import('@playwright/test').BrowserContext} context The visitor's browser context.
	 * @param {import('@playwright/test').Page}           page    Their page.
	 * @param {?Object}                                   user    The test user, or null for an anonymous visitor.
	 */
	constructor( context, page, user ) {
		this.context = context;
		this.page = page;
		this.user = user;
		this.requests = [];
		/** The uncaught errors of the page, unhandled promise rejections included. */
		this.errors = [];
		page.on( 'pageerror', ( error ) => this.errors.push( error.message ) );
		/** The post the visitor reads (`{ id, url }`): the run's post unless the test gives another. */
		this.post = site().post;
		this.origin = new URL( this.post.url ).origin;
		// Context-wide, so the requests of the widget's worker are seen too.
		context.on( 'request', ( request ) =>
			this.requests.push( {
				method: request.method(),
				url: request.url(),
			} )
		);
	}

	/**
	 * A new visitor.
	 *
	 * @param {import('@playwright/test').Browser} browser The browser.
	 * @param {?string}                            key     'a' or 'b' for a test user, nothing for an anonymous one.
	 * @param {Object}                             options Browser context options.
	 * @return {Promise<Visitor>} The visitor.
	 */
	static async create( browser, key = null, options = {} ) {
		const context = await browser.newContext( options );
		const page = await context.newPage();
		return new Visitor( context, page, key ? site().users[ key ] : null );
	}

	/**
	 * Requests to any host other than the site's own (blob: and data: URLs stay in the browser).
	 *
	 * @return {string[]} Their URLs.
	 */
	foreignRequests() {
		return this.requests
			.map( ( request ) => request.url )
			.filter( ( url ) => ! /^(blob|data):/.test( url ) )
			.filter( ( url ) => new URL( url ).origin !== this.origin );
	}

	/**
	 * The requests to a path of the site, optionally of one method.
	 *
	 * @param {string|RegExp} path   A path prefix, or a pattern for the whole URL.
	 * @param {?string}       method The method.
	 * @return {Object[]} `{ method, url }` of each.
	 */
	requestsTo( path, method = null ) {
		return this.requests.filter(
			( request ) =>
				( typeof path === 'string'
					? request.url.startsWith( this.origin + path )
					: path.test( request.url ) ) &&
				( ! method || request.method === method )
		);
	}

	/**
	 * The token requests: MINT_PATH alone, without the loader's request for their nonce (`?action=rest-nonce`).
	 *
	 * @return {Object[]} `{ method, url }` of each.
	 */
	mints() {
		return this.requests.filter(
			( request ) => request.url === this.origin + MINT_PATH
		);
	}

	/**
	 * The writes sent to the public API.
	 *
	 * @return {Object[]} `{ method, url }` of each.
	 */
	apiWrites() {
		return this.requestsTo( API_PATH ).filter( ( request ) =>
			WRITE_METHODS.includes( request.method )
		);
	}

	/**
	 * Logs in through WordPress's login form and comes back to the post.
	 */
	async logIn() {
		const { password } = site();
		const { post } = this;
		await this.page.goto(
			'/wp-login.php?redirect_to=' + encodeURIComponent( post.url )
		);
		// The login page focuses and selects the user name field a moment after it loads; filling the fields
		// before that can type the password over the selected user name.
		await expect( this.page.locator( '#user_login' ) ).toBeFocused();
		await this.page.fill( '#user_login', this.user.login );
		await this.page.fill( '#user_pass', password );
		await oneLoginAtATime( this.user.login, () =>
			Promise.all( [
				this.page.waitForURL( post.url ),
				this.page.click( '#wp-submit' ),
			] )
		);
	}

	/**
	 * Opens the post and waits for the interaction bar to show the post's counts.
	 */
	async openPost() {
		if ( this.page.url() !== this.post.url ) {
			await this.page.goto( this.post.url );
		}
		await this.page
			.locator( '[data-entity-anchor]' )
			.scrollIntoViewIfNeeded();
		await this.waitForBar();
	}

	/**
	 * The interaction bar.
	 *
	 * @return {import('@playwright/test').Locator} The bar.
	 */
	bar() {
		return this.page.locator( '[data-entity-anchor] .ql-interaction' );
	}

	/**
	 * Waits until the bar holds the post's counts (not the skeleton), with its icons drawn, and listens to clicks.
	 */
	async waitForBar() {
		await expect(
			this.page.locator(
				'[data-entity-anchor] .ql-deterministic[data-entity-ready="true"]'
			)
		).toHaveCount( 1 );
		await expect(
			this.bar().locator( '.ql-interaction--skeleton' )
		).toHaveCount( 0 );
		// The widget swaps its icon names for SVGs one animation frame after it draws the bar.
		await expect(
			this.bar().locator( '.ql-icons-outlined:not(:has(svg))' )
		).toHaveCount( 0 );
	}

	/**
	 * Opens the comments drawer from the bar and waits for the thread.
	 */
	async openThread() {
		await this.bar().locator( '[data-interaction-type="comment"]' ).click();
		await expect( this.page.locator( '#ql-input' ) ).toBeVisible();
		await expect(
			this.page
				.locator(
					'.ql-community-threads > .ql-thread, .ql-community-threads > .ql-empty-container'
				)
				.first()
		).toBeVisible();
	}

	/**
	 * Opens the comments drawer unless it is open.
	 */
	async ensureThread() {
		if ( ! ( await this.page.locator( '#ql-input' ).isVisible() ) ) {
			await this.openThread();
		}
	}

	/**
	 * Types into the comment input and sends it, and returns the comment the API created.
	 *
	 * @param {string} text The comment.
	 * @return {Promise<Object>} The `comment` of the 201 response.
	 */
	async send( text ) {
		await this.page.locator( '#ql-input' ).click();
		await this.page.keyboard.type( text );
		const [ response ] = await Promise.all( [
			this.page.waitForResponse(
				( candidate ) =>
					candidate.request().method() === 'POST' &&
					/\/comments\/[^/]+\/comment(\/[^/]+\/reply)?$/.test(
						candidate.url()
					)
			),
			this.page.locator( '#ql-send' ).click(),
		] );
		expect( response.status() ).toBe( 201 );
		const { comment } = await response.json();
		await expect( this.comment( comment._id ) ).toBeVisible();
		return comment;
	}

	/**
	 * A comment of the open thread.
	 *
	 * @param {string} id The comment id.
	 * @return {import('@playwright/test').Locator} Its element.
	 */
	comment( id ) {
		return this.page.locator(
			`.ql-community-threads .ql-thread[data-comment-id="${ id }"]`
		);
	}

	/**
	 * The text of a comment, without its replies.
	 *
	 * @param {string} id The comment id.
	 * @return {import('@playwright/test').Locator} Its body.
	 */
	commentBody( id ) {
		return this.comment( id ).locator( ':scope > .ql-thread__body' );
	}

	/**
	 * Opens the edit, report and delete dialog of a comment.
	 *
	 * @param {string} id The comment id.
	 */
	async openCommentMenu( id ) {
		await this.ensureThread();
		await this.comment( id )
			.locator( ':scope > .ql-thread__actions .setting-comment' )
			.click();
	}

	/**
	 * Waits for one API answer to a request the callback triggers.
	 *
	 * @param {string}                    method  HTTP method.
	 * @param {RegExp}                    pattern Pattern of the URL.
	 * @param {function(): Promise<void>} action  What sends the request.
	 * @return {Promise<import('@playwright/test').Response>} The response.
	 */
	async answerTo( method, pattern, action ) {
		const [ response ] = await Promise.all( [
			this.page.waitForResponse(
				( candidate ) =>
					candidate.request().method() === method &&
					pattern.test( candidate.url() )
			),
			action(),
		] );
		return response;
	}

	/**
	 * Mints a token as the loader does, in this visitor's page: same origin, the visitor's cookies and the nonce
	 * WordPress gives them.
	 *
	 * @return {Promise<Object>} The mint endpoint's JSON body.
	 */
	mint() {
		return this.page.evaluate( async ( path ) => {
			const post = ( url, body ) =>
				window.fetch( url, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/x-www-form-urlencoded',
					},
					body,
				} );
			const nonce = await (
				await post( path + '?action=rest-nonce', '' )
			).text();
			const response = await post(
				path,
				'action=quelora_refresh_token&nonce=' + nonce
			);
			return response.json();
		}, MINT_PATH );
	}

	async close() {
		await this.context.close();
	}
}
