/**
 * Counters in listings (decision D37): an archive shows each listed post's interaction bar with its counters, from one
 * stats request for the whole page, and stays the same for every visitor (decision D3). Sharing a listed post shares
 * the post's permalink, not the listing (decision D75).
 *
 * The listing is the archive of the default category, where every run's post is filed: the default themes' blog home
 * may be a landing page without posts (Twenty Twenty-Four), while their archives always list posts. Other tests add
 * posts to that archive and comments to the run's post, so these run with the tests of the whole site's state, alone
 * (GLOBAL_STATE).
 */
import { createHash } from 'node:crypto';
import { test, expect } from '@playwright/test';
import {
	API_PATH,
	MINT_PATH,
	Visitor,
	withoutNonceUrl,
} from './lib/browser.mjs';
import { GLOBAL_STATE, site } from './lib/site.mjs';

/**
 * The archive of the default category ("Uncategorized").
 */
const LISTING = '/?cat=1';

/**
 * The archive of a category with more posts than one stats request accepts, 50 per page (tests/e2e/site/).
 */
const LONG_LISTING = '/?category_name=quelora-e2e-many';

/**
 * Most entities one stats request accepts, and so most anchors on a listing page (decision D75).
 */
const MAX_LISTED = 40;

/**
 * The entity id the widget derives from a post's node id (specs/identifiers.md).
 *
 * @param {number} postId The post id.
 * @return {string} The 24 hex characters.
 */
function entityOf( postId ) {
	return createHash( 'sha256' )
		.update( `post-${ postId }` )
		.digest( 'hex' )
		.slice( 0, 24 );
}

/**
 * What the plugin adds to a listing: its anchors, the inline config and the loader.
 *
 * @param {string} html The page.
 * @return {string[]} The parts, in page order.
 */
function pluginParts( html ) {
	return [
		...html.matchAll(
			/<div data-entity-anchor=[^>]*>[\s\S]*?<\/span><\/div>|<script[^>]* id=["']quelora-comments-loader-js(?:-before)?["'][^>]*>[\s\S]*?<\/script>/g
		),
	].map( ( match ) => match[ 0 ] );
}

test(
	'an archive shows the counters of the listed posts from one stats request',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { post } = site();
		const visitor = await Visitor.create( browser );
		const stats = visitor.page.waitForResponse(
			( response ) =>
				response.request().method() === 'GET' &&
				response.url().includes( API_PATH + 'posts/stats?' )
		);

		await visitor.page.goto( LISTING );
		const anchor = visitor.page.locator(
			`[data-entity-anchor="post-${ post.id }"]`
		);
		await expect(
			anchor.locator( '.ql-deterministic[data-entity-ready="true"]' )
		).toHaveCount( 1 );
		const bar = anchor.locator( '.ql-interaction' );
		await expect( bar.locator( '.ql-interaction--skeleton' ) ).toHaveCount(
			0
		);
		const body = await ( await stats ).json();
		const item = body.posts.find(
			( candidate ) => candidate.entity === entityOf( post.id )
		);
		expect( item, 'The post in the stats response' ).toBeTruthy();
		await expect(
			bar.locator(
				'[data-interaction-type="comment"] .ql-interaction__count'
			)
		).toHaveAttribute( 'data-count', String( item.commentsCount ) );
		await expect(
			bar.locator(
				'[data-interaction-type="like"] .ql-interaction__count'
			)
		).toHaveAttribute( 'data-count', String( item.likesCount ) );

		// Every listed post's bar is drawn from that one response.
		const anchors = await visitor.page
			.locator( '[data-entity-anchor]' )
			.count();
		expect( anchors ).toBeGreaterThan( 1 );
		await expect(
			visitor.page.locator(
				'.ql-deterministic[data-entity-ready="true"]'
			)
		).toHaveCount( anchors );
		await visitor.page.waitForTimeout( 1500 );
		expect(
			visitor.requestsTo( API_PATH + 'posts/stats', 'GET' )
		).toHaveLength( 1 );
		expect( visitor.requestsTo( MINT_PATH ) ).toEqual( [] );
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	}
);

test(
	'an archive is the same for anonymous and logged-in visitors and holds no token or nonce',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { users } = site();
		const anonymous = await Visitor.create( browser );
		const member = await Visitor.create( browser, 'a' );
		await member.logIn();

		const forAnonymous = pluginParts(
			await ( await anonymous.context.request.get( LISTING ) ).text()
		);
		const forMember = pluginParts(
			await ( await member.context.request.get( LISTING ) ).text()
		);

		expect( forAnonymous.length ).toBeGreaterThan( 2 );
		expect( forMember ).toEqual( forAnonymous );
		const parts = forMember.join( '\n' );
		expect( parts ).not.toMatch( /eyJ[\w-]+\.[\w-]+\.[\w-]+/ );
		expect( withoutNonceUrl( parts ) ).not.toMatch( /nonce/i );
		// The whole login: `quelora-e2e-a` is also how the slug of another test's post (`quelora-e2e-analytics-…`) starts.
		expect( parts ).not.toMatch(
			new RegExp( `${ users.a.login }(?![\\w-])` )
		);
		await anonymous.close();
		await member.close();
	}
);

test(
	'a listing longer than one stats request shows the bars of its first 40 posts',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const visitor = await Visitor.create( browser );
		const stats = visitor.page.waitForResponse(
			( response ) =>
				response.request().method() === 'GET' &&
				response.url().includes( API_PATH + 'posts/stats?' )
		);

		await visitor.page.goto( LONG_LISTING );
		const listed = await visitor.page
			.locator( 'article, .wp-block-post' )
			.count();
		expect( listed, 'Posts on the page' ).toBeGreaterThan( MAX_LISTED );
		await expect(
			visitor.page.locator( '[data-entity-anchor]' )
		).toHaveCount( MAX_LISTED );
		const response = await stats;
		expect( response.status() ).toBe( 200 );
		expect( ( await response.json() ).posts ).toHaveLength( MAX_LISTED );
		await expect(
			visitor.page.locator(
				'.ql-deterministic[data-entity-ready="true"]'
			)
		).toHaveCount( MAX_LISTED );
		await expect( visitor.page.locator( '.ql-interaction' ) ).toHaveCount(
			MAX_LISTED
		);
		await expect(
			visitor.page.locator( '.ql-interaction--skeleton' )
		).toHaveCount( 0 );

		// The anchors are the first 40 in page order: the posts after the last anchor have none.
		const anchoredInOrder = await visitor.page.evaluate( () => {
			const posts = Array.from(
				document.querySelectorAll( 'article, .wp-block-post' )
			);
			return posts.map( ( post ) =>
				Boolean( post.querySelector( '[data-entity-anchor]' ) )
			);
		} );
		expect( anchoredInOrder.slice( 0, MAX_LISTED ) ).not.toContain( false );
		expect( anchoredInOrder.slice( MAX_LISTED ) ).not.toContain( true );
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	}
);

test(
	'sharing a post from a listing shares the post, not the listing',
	GLOBAL_STATE,
	async ( { browser } ) => {
		const { post } = site();
		const visitor = await Visitor.create( browser );
		// Chromium on Linux has no Web Share API, so the widget would show a copy toast instead. Both paths share the
		// same URL; a recording navigator.share makes it readable without the clipboard.
		await visitor.context.addInitScript( () => {
			window.__queloraShared = [];
			Object.defineProperty( navigator, 'share', {
				configurable: true,
				value: async ( data ) => {
					window.__queloraShared.push( data );
				},
			} );
		} );

		await visitor.page.goto( LISTING );
		const anchor = visitor.page.locator(
			`[data-entity-anchor="post-${ post.id }"]`
		);
		await expect(
			anchor.locator( '.ql-deterministic[data-entity-ready="true"]' )
		).toHaveCount( 1 );
		await expect(
			anchor.locator( '.ql-interaction--skeleton' )
		).toHaveCount( 0 );
		await anchor.locator( '[data-interaction-type="share"]' ).click();
		await expect
			.poll( () => visitor.page.evaluate( () => window.__queloraShared ) )
			.toHaveLength( 1 );

		const [ shared ] = await visitor.page.evaluate(
			() => window.__queloraShared
		);
		// The anchor's data-href (the permalink, decision D75) and the widget's link to the post's thread.
		expect( shared.url ).toBe(
			`${ post.url.split( '#' )[ 0 ] }#QUELORA-E-${ entityOf( post.id ) }`
		);
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	}
);
