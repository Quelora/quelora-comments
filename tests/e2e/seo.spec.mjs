/**
 * The server-rendered list of a post's latest comments (stage 4.7): a crawler that runs no JavaScript reads them as
 * text in the page, the same ones the public API shows a guest; a browser without JavaScript shows them; with
 * JavaScript the list stays hidden and the widget works as before.
 *
 * The tests run on a post and a member of their own. The member comments through the public API, as the widget does;
 * one text is then stored with markup directly, since the API strips tags from what members send.
 */
import { expect, test } from '@playwright/test';
import { API_PATH, Visitor } from './lib/browser.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** A comment text a browser would run if the page printed it as markup. */
const MARKUP = '<script>window.__qlSeo=1</script><b>bold</b> & more';

/** The list's selector. */
const LIST = '[data-entity-anchor] .quelora-recent-comments';

/** This file's post `{ id, title, entity, url }` and the member's comments, oldest first. */
let post;
const texts = [];

test.describe( 'server-rendered comments', () => {
	/** The member's browser, logged in. */
	let member;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e server-rendered comments ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		member = await newMember( browser, `quelora-e2e-seo-${ stamp }` );
		for ( const name of [ 'first', 'second' ] ) {
			texts.push( `The ${ name } server-rendered comment` );
		}
		const created = [];
		for ( const text of texts ) {
			created.push( await comment( member, post.entity, text ) );
		}
		sql(
			`UPDATE wp_quelora_comments SET text = '${ MARKUP }' WHERE _id = '${ created[ 1 ]._id }'`
		);
		texts[ 1 ] = MARKUP;
	} );

	test.afterAll( async () => {
		await removeMember( member );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'a crawler reads the latest comments as text, the ones the API shows a guest', async ( {
		request,
	} ) => {
		const html = await ( await request.get( post.url ) ).text();

		const list = html.match(
			/<section class="quelora-recent-comments">[\s\S]*?<\/section>/
		);
		expect( list, 'The list in the page' ).not.toBeNull();
		expect( html ).not.toContain( '<script>window.__qlSeo' );
		expect( list[ 0 ] ).not.toContain( '<b>' );
		expect( list[ 0 ] ).toContain(
			'&lt;script&gt;window.__qlSeo=1&lt;/script&gt;&lt;b&gt;bold&lt;/b&gt; &amp; more'
		);
		expect( list[ 0 ] ).toContain( `#QUELORA-E-${ post.entity }` );
		expect( list[ 0 ] ).toContain( '<noscript>' );

		// The guest thread, as the widget asks for it.
		const answer = await request.get(
			`${ API_PATH }posts/${ post.entity }/thread?sort=newest`,
			{
				headers: {
					'X-Client-Id': wp( [
						'option',
						'get',
						'quelora_client_id',
					] ),
				},
			}
		);
		expect( answer.status() ).toBe( 200 );
		const thread = await answer.json();
		const shown = [
			...list[ 0 ].matchAll(
				/<div class="quelora-recent-comments__text"><p>([\s\S]*?)<\/p><\/div>/g
			),
		].map( ( match ) => match[ 1 ] );
		expect( shown ).toHaveLength(
			thread.comments.list.filter( ( item ) => item.visible ).length
		);
		expect( shown[ 1 ] ).toBe( texts[ 0 ] );
		expect( thread.comments.list.map( ( item ) => item.text ) ).toEqual( [
			texts[ 1 ],
			texts[ 0 ],
		] );
	} );

	test( 'a browser without JavaScript shows the list and why it cannot open the widget', async ( {
		browser,
	} ) => {
		const context = await browser.newContext( {
			javaScriptEnabled: false,
		} );
		const page = await context.newPage();

		await page.goto( post.url );

		const list = page.locator( LIST );
		await expect( list ).toBeVisible();
		await expect(
			list.locator( '.quelora-recent-comments__text' )
		).toHaveText( [ texts[ 1 ], texts[ 0 ] ] );
		await expect( list.locator( 'script, b' ) ).toHaveCount( 0 );
		await expect(
			list.locator( '.quelora-recent-comments__notice' )
		).toBeVisible();
		await expect(
			list.locator( '.quelora-recent-comments__more' )
		).toBeHidden();
		await context.close();
	} );

	test( 'with JavaScript the list stays hidden and the widget shows the comments', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser );
		const { page } = visitor;

		await page.goto( post.url );
		// Hidden from the first paint, before the widget loads.
		await expect( page.locator( LIST ) ).toHaveCount( 1 );
		await expect( page.locator( LIST ) ).toBeHidden();
		await page.locator( '[data-entity-anchor]' ).scrollIntoViewIfNeeded();
		await visitor.waitForBar();
		await expect( page.locator( LIST ) ).toBeHidden();
		await visitor.openThread();
		await expect(
			page.locator( '.ql-community-threads' ).getByText( texts[ 0 ] )
		).toBeVisible();
		expect( await page.evaluate( () => window.__qlSeo ) ).toBeUndefined();
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	} );
} );
