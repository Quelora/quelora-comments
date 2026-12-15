/**
 * The posts and trash screens (specs/admin-ui-porting.md T12; specs/admin-api.md P1, P2, P4, P5), as a moderator
 * (the editor `quelora-e2e-moderator`): search, category filter, sort and pages reach the API with the expected
 * parameters, the row action opens the post form with the post's saved settings, "View" opens the post's comments
 * view, and a post goes to the trash and back. A post whose WordPress post is in the WordPress trash is not restored
 * from the screen (decision D9).
 *
 * The tests run on a post of their own, created and deleted here, so the scenario's post is never trashed.
 */
import { createHash } from 'node:crypto';
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { wp } from './lib/site.mjs';

const POSTS = `${ APP_PATH }&tab=posts`;
const TRASH = `${ APP_PATH }&tab=trash`;

/** The P1 list route. */
const LIST = /\/quelora\/v1\/admin\/client\/posts(\?|&|$)/;

/** This file's post: `{ id, title, entity }`. */
let post;

/**
 * The query of the last list request sent so far that matches, as an object.
 *
 * @param {string[]}                   requests Recorded request URLs.
 * @param {(query: Object) => boolean} [where]  A condition on the query.
 * @return {Object<string, string>|undefined} Its parameters.
 */
function lastList( requests, where = () => true ) {
	return requests
		.filter( ( url ) => LIST.test( url ) )
		.map( ( url ) => Object.fromEntries( new URL( url ).searchParams ) )
		.filter( where )
		.at( -1 );
}

test.describe( 'admin posts and trash', () => {
	test.beforeAll( () => {
		const title = `Quelora e2e posts screen ${ Date.now() }`;
		const id = Number(
			wp( [
				'post',
				'create',
				'--post_status=publish',
				`--post_title=${ title }`,
				'--porcelain',
			] )
		);
		// The entity the plugin derives from the post's node id (specs/identifiers.md).
		const entity = createHash( 'sha256' )
			.update( `post-${ id }` )
			.digest( 'hex' )
			.slice( 0, 24 );
		post = { id, title, entity };
	} );

	test.afterAll( () => {
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'moderator' );
	} );

	test( 'the posts screen sends its filters, sort and pages to the API', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto( POSTS );

		const rows = page.getByTestId( 'qlc-post-row' );
		await expect( rows.first() ).toBeVisible();
		expect( lastList( recorded.requests ) ).toEqual( {
			page: '1',
			limit: '10',
			search: '',
			sort: 'created_at',
			order: 'desc',
			deleted: 'false',
			cid: 'local',
		} );

		// The suite's listing posts make more than one page.
		await page.getByRole( 'button', { name: 'Go to next page' } ).click();
		await expect
			.poll( () => lastList( recorded.requests )?.page )
			.toBe( '2' );

		await page.getByLabel( 'Search...' ).fill( post.title );
		await expect
			.poll( () => lastList( recorded.requests )?.search )
			.toBe( post.title );
		expect( lastList( recorded.requests ).page ).toBe( '1' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toHaveAttribute(
			'data-entity',
			post.entity
		);
		await expect( rows.first() ).toContainText( post.title );
		await expect( rows.first() ).toContainText( 'General' );

		await page.getByLabel( 'Category' ).fill( 'Gen!eral' );
		await expect
			.poll( () => lastList( recorded.requests )?.category )
			.toBe( 'General' );
		await expect( rows ).toHaveCount( 1 );
		await page.getByLabel( 'Category' ).fill( 'Nothing-like-it' );
		await expect
			.poll( () => lastList( recorded.requests )?.category )
			.toBe( 'Nothing-like-it' );
		await expect( rows ).toHaveCount( 0 );
		await page.getByLabel( 'Category' ).fill( '' );
		await expect( rows ).toHaveCount( 1 );

		// A column header sorts by its field; a second click reverses the order.
		await page.getByRole( 'button', { name: 'Comments' } ).click();
		await expect
			.poll( () => lastList( recorded.requests )?.sort )
			.toBe( 'commentsCount' );
		await page.getByRole( 'button', { name: 'Comments' } ).click();
		await expect
			.poll( () => lastList( recorded.requests )?.order )
			.toBe( 'asc' );
		await expect( rows ).toHaveCount( 1 );

		expect( recorded.errors ).toEqual( [] );
		const origin = new URL( page.url() ).origin;
		expect(
			recorded.requests.filter(
				( url ) =>
					! /^(data|blob):/.test( url ) &&
					new URL( url ).origin !== origin
			)
		).toEqual( [] );
	} );

	test( 'a row opens the post form with the post’s settings and its comments view', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto( POSTS );
		await page.getByLabel( 'Search...' ).fill( post.title );
		const row = page.locator(
			`[data-testid="qlc-post-row"][data-entity="${ post.entity }"]`
		);
		await expect( row ).toBeVisible();

		const loaded = page.waitForResponse(
			( response ) =>
				response
					.url()
					.includes(
						`/quelora/v1/admin/client/post/local/${ post.entity }`
					) && response.request().method() === 'GET'
		);
		await row.getByRole( 'button', { name: 'Edit' } ).click();
		const detail = await ( await loaded ).json();
		expect( detail.data.entity ).toBe( post.entity );
		const dialog = page.getByTestId( 'qlc-post-modal' );
		await expect( dialog ).toBeVisible();
		await expect( dialog.getByRole( 'tab' ) ).toHaveCount( 4 );
		await expect( dialog.locator( 'input[name="title"]' ) ).toHaveValue(
			post.title
		);
		await dialog.getByRole( 'button', { name: 'close' } ).click();
		await expect( dialog ).toBeHidden();

		await row.getByRole( 'button', { name: 'View' } ).click();
		await expect( page.getByTestId( 'qlc-post-comments' ) ).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-post-comments-total' )
		).toContainText( 'Total comments: 0' );
		const params = new URL( page.url() ).searchParams;
		expect( params.get( 'view' ) ).toBe( 'comments' );
		expect( params.get( 'post' ) ).toBe( detail.data._id );
		await page.goBack();
		await expect(
			page.getByTestId( 'qlc-post-row' ).first()
		).toBeVisible();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a post goes to the trash and back', async ( { page } ) => {
		const recorded = record( page );
		await page.goto( POSTS );
		await page.getByLabel( 'Search...' ).fill( post.title );
		const row = page.locator(
			`[data-testid="qlc-post-row"][data-entity="${ post.entity }"]`
		);
		await expect( row ).toBeVisible();

		// Cancelling changes nothing.
		await row.getByRole( 'button', { name: 'Move to Trash' } ).click();
		await page.getByTestId( 'qlc-confirm-cancel' ).click();
		// Wait until the closing dialog is gone: a click during its exit transition does not reach the row.
		await expect( page.getByTestId( 'qlc-confirm' ) ).toHaveCount( 0 );
		await expect( row ).toBeVisible();

		await row.getByRole( 'button', { name: 'Move to Trash' } ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Move to Trash?'
		);
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toContainText(
			'The post has been moved to trash'
		);
		await expect( row ).toHaveCount( 0 );
		expect(
			wp( [ 'post', 'get', String( post.id ), '--field=post_status' ] )
		).toBe( 'publish' );

		await page.getByTestId( 'qlc-tab-trash' ).click();
		await expect
			.poll( () =>
				lastList(
					recorded.requests,
					( query ) => query.deleted === 'true'
				)
			)
			.toMatchObject( { sort: 'deleted_at', order: 'desc' } );
		await page.getByLabel( 'Search...' ).fill( post.title );
		const trashed = page.locator(
			`[data-testid="qlc-trash-row"][data-entity="${ post.entity }"]`
		);
		await expect( trashed ).toBeVisible();
		await trashed.getByRole( 'button', { name: 'Restore' } ).click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'The item was restored successfully.'
		);
		await expect( trashed ).toHaveCount( 0 );

		await page.goto( POSTS );
		await page.getByLabel( 'Search...' ).fill( post.title );
		await expect( row ).toBeVisible();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a post in the WordPress trash comes back from there only', async ( {
		page,
	} ) => {
		wp( [ 'post', 'delete', String( post.id ) ] );
		await page.goto( TRASH );
		await page.getByLabel( 'Search...' ).fill( post.title );
		const trashed = page.locator(
			`[data-testid="qlc-trash-row"][data-entity="${ post.entity }"]`
		);
		await expect( trashed ).toBeVisible();

		await trashed.getByRole( 'button', { name: 'Restore' } ).click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toContainText(
			'Restore the post from the WordPress trash'
		);
		await expect( trashed ).toBeVisible();

		// Restored in WordPress, the post leaves the plugin's trash too.
		wp( [ 'eval', `wp_untrash_post( ${ post.id } );` ] );
		await page.getByRole( 'button', { name: 'Retry' } ).click();
		await expect( trashed ).toHaveCount( 0 );
	} );
} );
