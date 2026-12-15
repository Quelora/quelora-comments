/**
 * The posts list's "Comments" column (task 3.15, decision D139): on the list of an enabled post type, WordPress's own
 * column is replaced by one with Quelora's count, under WordPress's header ("Comments", never the plugin's name), in
 * WordPress's bubble, linked to the post's comments in the admin app; a post without comments shows "—"; the column
 * sorts by Quelora's count; and themes read the same count through `get_comments_number`.
 *
 * The test makes two posts of its own and sets their Quelora count in the database, as the comment routes keep it.
 */
import { expect, test } from '@playwright/test';
import { logIn } from './lib/admin.mjs';
import { newPost, sql } from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** This file's posts: `{ id, title, entity }`. */
let discussed;
let quiet;

/** A word only this run's posts have in their titles, for the list's search. */
const MARK = `qlccolumn${ Date.now() }`;

/**
 * The Quelora posts table.
 *
 * @return {string} Its name.
 */
function postsTable() {
	return wp( [ 'db', 'prefix' ] ) + 'quelora_posts';
}

test.describe( 'posts list comments column', () => {
	test.beforeAll( () => {
		discussed = newPost( `${ MARK } discussed` );
		quiet = newPost( `${ MARK } quiet` );
		sql(
			`UPDATE ${ postsTable() } SET commentCount = 3 WHERE entity = '${ discussed.entity }'`
		);
	} );

	test.afterAll( () => {
		for ( const post of [ discussed, quiet ] ) {
			if ( post ) {
				wp( [ 'post', 'delete', String( post.id ), '--force' ] );
			}
		}
	} );

	test.beforeEach( async ( { page } ) => logIn( page, 'moderator' ) );

	test( 'shows Quelora count under WordPress header and links it to the admin app', async ( {
		page,
	} ) => {
		await page.goto( `/wp-admin/edit.php?s=${ MARK }` );

		const header = page.locator( 'thead th.column-quelora-comments' );
		await expect( header ).toContainText( 'Comments' );
		await expect( header ).not.toContainText( 'Quelora' );
		await expect( page.locator( 'th.column-comments' ) ).toHaveCount( 0 );

		const cell = page.locator(
			`#post-${ discussed.id } td.column-quelora-comments`
		);
		const bubble = cell.locator( 'a.post-com-count-approved' );
		await expect( bubble.locator( '[aria-hidden="true"]' ) ).toHaveText(
			'3'
		);
		await expect( bubble.locator( '.screen-reader-text' ) ).toHaveText(
			'3 comments'
		);
		// WordPress's bubble and the width of WordPress's column.
		await expect( bubble.locator( '.comment-count-approved' ) ).toHaveCSS(
			'background-color',
			'rgb(100, 105, 112)'
		);
		expect( ( await header.boundingBox() ).width ).toBeLessThan( 120 );

		const none = page.locator(
			`#post-${ quiet.id } td.column-quelora-comments`
		);
		await expect( none ).toContainText( '—' );
		await expect( none.locator( 'a' ) ).toHaveCount( 0 );

		const id = sql(
			`SELECT _id FROM ${ postsTable() } WHERE entity = '${ discussed.entity }'`
		);
		expect( await bubble.getAttribute( 'href' ) ).toContain(
			`page=quelora-comments&tab=posts&view=comments&post=${ id }`
		);
		await bubble.click();
		await expect( page.getByTestId( 'qlc-post-comments' ) ).toBeVisible();
	} );

	test( 'sorts by Quelora count', async ( { page } ) => {
		await page.goto( `/wp-admin/edit.php?s=${ MARK }` );

		await page.locator( 'thead th.column-quelora-comments a' ).click();
		await expect( page ).toHaveURL( /orderby=quelora_comments/ );
		const rows = page.locator( '#the-list tr' );
		await expect( rows ).toHaveCount( 2 );
		const ascending = await rows.evaluateAll( ( found ) =>
			found.map( ( row ) => row.id )
		);
		expect( ascending ).toEqual( [
			`post-${ quiet.id }`,
			`post-${ discussed.id }`,
		] );

		await page.goto(
			`/wp-admin/edit.php?s=${ MARK }&orderby=quelora_comments&order=desc`
		);
		await expect( rows.first() ).toHaveId( `post-${ discussed.id }` );
	} );

	test( 'themes read the same count', () => {
		expect(
			wp( [ 'eval', `echo get_comments_number( ${ discussed.id } );` ] )
		).toBe( '3' );
	} );
} );
