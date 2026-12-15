/**
 * A post's comment settings in the post editors (specs/admin-ui-porting.md §4.7, T20; decisions D55, D58): the block
 * editor's panel and the classic editor's meta box. The dialog's code (MUI, the form) is not downloaded before the
 * button is clicked; the dialog covers the editor's header and the admin bar; it saves at once, without the editor's
 * Update button, on a new draft as on a published post; and the draft's settings stay when it is published.
 */
import { createHash } from 'node:crypto';
import { expect, test } from '@playwright/test';
import { logIn, record, ROOT } from './lib/admin.mjs';
import { newPost, sql } from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** The plugin's build folder, as the browser requests it. */
const BUILD = '/plugins/quelora-comments/build/';

/**
 * The entity the plugin derives from a WordPress post (specs/identifiers.md).
 *
 * @param {number} id The post's id.
 * @return {string} The entity.
 */
function entityOf( id ) {
	return createHash( 'sha256' )
		.update( `post-${ id }` )
		.digest( 'hex' )
		.slice( 0, 24 );
}

/**
 * The Quelora post of an entity: `[ _id, wp_post_id, config ]`, or null.
 *
 * @param {string} entity The entity.
 * @return {string[]|null} Its columns.
 */
function stored( entity ) {
	const table = wp( [ 'db', 'prefix' ] ) + 'quelora_posts';
	const row = sql(
		`SELECT _id, IFNULL(wp_post_id, ''), config FROM ${ table } WHERE entity = '${ entity }'`
	);
	return row === '' ? null : row.split( '\t' );
}

/**
 * The files of the plugin's build the page requested.
 *
 * @param {{requests: string[]}} recorded What record() saw.
 * @return {string[]} Their names, each once.
 */
function buildFiles( recorded ) {
	return [
		...new Set(
			recorded.requests
				.filter( ( url ) => url.includes( BUILD ) )
				.map( ( url ) => new URL( url ).pathname.split( BUILD )[ 1 ] )
		),
	];
}

/**
 * Opens the block editor and waits for it, with its welcome guide off.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          path The editor's address.
 */
async function openBlockEditor( page, path ) {
	await page.goto( path );
	await page.waitForFunction( () =>
		window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
	);
	await page.evaluate( () => {
		window.wp.data
			.dispatch( 'core/preferences' )
			.set( 'core/edit-post', 'welcomeGuide', false );
	} );
	const open = page.getByTestId( 'qlc-editor-open' );
	if ( ! ( await open.isVisible() ) ) {
		// The panel's title is "Comments", never the plugin's name (task 3.15).
		await page
			.locator( '.quelora-comments-panel' )
			.getByRole( 'button', { name: 'Comments', exact: true } )
			.click();
	}
	await expect( open ).toBeVisible();
	await expect(
		page.locator( '.quelora-comments-panel .components-panel__body-toggle' )
	).toHaveText( 'Comments' );
}

/**
 * Whether the editor has changes to save.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<boolean>} Whether it is dirty.
 */
function isDirty( page ) {
	return page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).isEditedPostDirty()
	);
}

/**
 * Sets the comment limit in the open dialog and saves.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {number}                          limit The limit.
 */
async function saveLimit( page, limit ) {
	const dialog = page.getByTestId( 'qlc-post-modal' );
	await dialog.getByTestId( 'qlc-post-tab-comments' ).click();
	await dialog.getByLabel( 'Comment text limit' ).fill( String( limit ) );
	await dialog.getByTestId( 'qlc-post-save' ).click();
	await expect( page.getByTestId( 'qlc-toast' ) ).toBeVisible();
	await expect( dialog ).toHaveCount( 0 );
}

test.describe( 'post editor integration', () => {
	test.beforeEach( async ( { page } ) => logIn( page, 'admin' ) );

	test( 'the block editor panel loads the dialog on demand and saves a new draft', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await openBlockEditor( page, '/wp-admin/post-new.php' );

		// Only the panel's own script before the click, and the blocks' editor script (task 11.2), which WordPress
		// loads in every block editor: no MUI, no form, no translations.
		expect( buildFiles( recorded ).sort() ).toEqual( [
			'blocks.js',
			'editor-panel.js',
		] );
		await expect( page.locator( ROOT ) ).toHaveCount( 0 );
		await expect( page.locator( '.quelora-comments-panel' ) ).toContainText(
			'Up to 200 characters per comment'
		);

		await page.getByTestId( 'qlc-editor-open' ).click();
		const dialog = page.getByTestId( 'qlc-post-modal' );
		await expect( dialog ).toBeVisible();
		expect( buildFiles( recorded ) ).toContain( 'editor-dialog.js' );

		// The dialog's layer covers the admin bar and the editor's header.
		const covered = await page.evaluate( ( root ) => {
			const header = document
				.querySelector( '.editor-header, .edit-post-header' )
				.getBoundingClientRect();
			const bar = document
				.getElementById( 'wpadminbar' )
				.getBoundingClientRect();
			return [
				[ header.left + 5, header.top + header.height / 2 ],
				[ bar.left + 5, bar.top + bar.height / 2 ],
			].map( ( [ x, y ] ) =>
				Boolean( document.elementFromPoint( x, y )?.closest( root ) )
			);
		}, ROOT );
		expect( covered ).toEqual( [ true, true ] );

		// The editor variant: no post fields, WordPress owns them.
		await expect( dialog.getByLabel( 'Title' ) ).toHaveCount( 0 );
		await saveLimit( page, 500 );

		await expect( page.locator( '.quelora-comments-panel' ) ).toContainText(
			'Up to 500 characters per comment'
		);
		expect( await isDirty( page ) ).toBe( false );
		const id = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getCurrentPostId()
		);
		const entity = entityOf( id );
		const draft = stored( entity );
		expect( draft ).not.toBeNull();
		expect( draft[ 1 ] ).toBe( String( id ) );
		expect( JSON.parse( draft[ 2 ] ).limits.comment_text ).toBe( 500 );

		// Publishing the draft keeps its Quelora post and its settings (decision D73).
		wp( [
			'post',
			'update',
			String( id ),
			'--post_status=publish',
			'--post_title=Published from the editor test',
		] );
		const published = stored( entity );
		expect( published[ 0 ] ).toBe( draft[ 0 ] );
		expect( JSON.parse( published[ 2 ] ).limits.comment_text ).toBe( 500 );

		expect(
			recorded.errors.filter( ( error ) => /hook/i.test( error ) )
		).toEqual( [] );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the block editor panel edits a published post and follows its "Allow comments"', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const post = newPost( 'A published post for the editor panel' );
		await openBlockEditor(
			page,
			`/wp-admin/post.php?post=${ post.id }&action=edit`
		);

		await page.getByTestId( 'qlc-editor-open' ).click();
		const dialog = page.getByTestId( 'qlc-post-modal' );
		await expect(
			dialog.getByTestId( 'qlc-post-tab-general' )
		).toBeVisible();
		await saveLimit( page, 600 );
		expect( await isDirty( page ) ).toBe( false );
		expect(
			JSON.parse( stored( post.entity )[ 2 ] ).limits.comment_text
		).toBe( 600 );

		// Opened again, the dialog shows the saved value.
		await page.getByTestId( 'qlc-editor-open' ).click();
		await dialog.getByTestId( 'qlc-post-tab-comments' ).click();
		await expect( dialog.getByLabel( 'Comment text limit' ) ).toHaveValue(
			'600'
		);
		await dialog.getByTestId( 'qlc-post-cancel' ).click();
		await expect( dialog ).toHaveCount( 0 );

		// The switch is WordPress's "Allow comments", saved with the post.
		const toggle = page
			.locator( '.quelora-comments-panel' )
			.getByLabel( 'Show comments', { exact: true } );
		await expect( toggle ).toBeChecked();
		await toggle.click();
		expect(
			await page.evaluate( () =>
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'comment_status' )
			)
		).toBe( 'closed' );
		expect( await isDirty( page ) ).toBe( true );
		await toggle.click();

		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the classic editor has the meta box, which opens the same dialog', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const post = newPost( 'A post in the classic editor' );
		await page.goto(
			`/wp-admin/post.php?post=${ post.id }&action=edit&quelora-e2e-classic=1`
		);

		const box = page.locator( '#quelora-comments' );
		await expect( box ).toBeVisible();
		// The box's title is "Comments", never the plugin's name (task 3.15).
		await expect( box.locator( '.hndle' ) ).toHaveText( 'Comments' );
		await expect( box ).toContainText( 'Up to 200 characters per comment' );
		expect( buildFiles( recorded ) ).toEqual( [ 'editor-metabox.js' ] );

		// The switch mirrors WordPress's "Allow comments" checkbox of the Discussion box.
		const toggle = box.getByLabel( 'Show comments', { exact: true } );
		await expect( toggle ).toBeChecked();
		await toggle.uncheck();
		expect(
			await page.evaluate(
				() => document.getElementById( 'comment_status' ).checked
			)
		).toBe( false );
		await toggle.check();

		await box.getByRole( 'button', { name: 'Comment settings…' } ).click();
		await expect( page.getByTestId( 'qlc-post-modal' ) ).toBeVisible();
		expect( buildFiles( recorded ) ).toContain( 'editor-dialog.js' );
		await saveLimit( page, 700 );
		await expect( box ).toContainText( 'Up to 700 characters per comment' );
		expect(
			JSON.parse( stored( post.entity )[ 2 ] ).limits.comment_text
		).toBe( 700 );

		expect( recorded.errors ).toEqual( [] );
	} );
} );
