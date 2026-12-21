/**
 * A post's comments screen (specs/admin-ui-porting.md T13; specs/admin-api.md P6, M3, M5), as a moderator (the
 * editor `quelora-e2e-moderator`): the Posts screen's "View" opens it, it lists the post's comments with their
 * replies, searches, deletes (hides) a comment and bans its author through the API, and a user name or a comment
 * with markup shows as text everywhere, the confirmations included (defect C2).
 *
 * The tests run on a post and a member of their own, created and deleted here: banning the member and hiding their
 * comments touch nothing the other files use. The member writes through the public API, as the widget does; the
 * markup is then stored directly, since the API strips it from what members send (lib/moderation.mjs).
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import {
	markupName,
	TEXT_HTML,
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** This spec's markup user name: its own, so the specs that set one can run side by side. */
const NAME_HTML = markupName();

/** This file's post `{ id, title, entity }`, its member's `author` id and the member's comments by name. */
let post;
let author;
const comments = {};

test.describe( 'admin post comments', () => {
	/** The member's browser, logged in. */
	let visitor;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e comments screen ${ stamp }` );
		visitor = await newMember( browser, `quelora-e2e-pc-${ stamp }` );

		for ( const name of [ 'first', 'second' ] ) {
			comments[ name ] = (
				await comment(
					visitor,
					post.entity,
					`The ${ name } e2e comment`
				)
			)._id;
		}
		const reply = await comment(
			visitor,
			post.entity,
			'An e2e reply',
			comments.first
		);
		comments.reply = reply._id;
		author = reply.author;

		sql(
			`UPDATE wp_quelora_profiles SET name = '${ NAME_HTML }' WHERE author = '${ author }'`
		);
		sql(
			`UPDATE wp_quelora_comments SET text = '${ TEXT_HTML }' WHERE _id = '${ comments.second }'`
		);
		// Newest first breaks a tie on the time by the id, whose tail is random: the two comments can share the
		// time, so the first one is made a minute older.
		sql(
			`UPDATE wp_quelora_comments SET created_at = created_at - INTERVAL 1 MINUTE WHERE _id = '${ comments.first }'`
		);
	} );

	test.afterAll( async () => {
		await removeMember( visitor );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'moderator' );
	} );

	test( 'the screen lists, searches, hides and bans, showing markup as text', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			dialog.dismiss();
		} );

		// "View" on the Posts screen opens the post's comments.
		await page.goto( `${ APP_PATH }&tab=posts` );
		await page.getByLabel( 'Search...' ).fill( post.title );
		const row = page.locator(
			`[data-testid="qlc-post-row"][data-entity="${ post.entity }"]`
		);
		await row.getByRole( 'button', { name: 'View' } ).click();
		const screen = page.getByTestId( 'qlc-post-comments' );
		await expect( screen ).toBeVisible();
		const item = ( name ) =>
			page.locator(
				`[data-testid="qlc-comment"][data-id="${ comments[ name ] }"]`
			);

		// Newest first, each with its replies behind a toggle; markup shows as written.
		await expect(
			page.getByTestId( 'qlc-post-comments-total' )
		).toHaveText( 'Total comments: 2' );
		await expect( item( 'second' ) ).toBeVisible();
		await expect(
			page.locator( '[data-testid="qlc-comment"]' ).first()
		).toHaveAttribute( 'data-id', comments.second );
		await expect(
			item( 'second' ).getByTestId( 'qlc-comment-text' )
		).toHaveText( TEXT_HTML );
		await expect(
			item( 'second' ).getByTestId( 'qlc-comment-name' )
		).toHaveText( NAME_HTML );
		await expect( screen.locator( 'b, img[src="x"]' ) ).toHaveCount( 0 );
		await expect( item( 'reply' ) ).toBeHidden();
		await item( 'first' )
			.getByTestId( 'qlc-comment-replies-toggle' )
			.click();
		await expect( item( 'reply' ) ).toBeVisible();

		// The search narrows the list and marks the term.
		await page.getByLabel( 'Search', { exact: true } ).fill( 'first' );
		await expect(
			page.getByTestId( 'qlc-post-comments-total' )
		).toHaveText( 'Total comments: 1' );
		await expect( item( 'first' ).locator( 'mark' ) ).toHaveText( 'first' );
		await page.getByLabel( 'Search', { exact: true } ).fill( '' );
		await expect(
			page.getByTestId( 'qlc-post-comments-total' )
		).toHaveText( 'Total comments: 2' );

		// Deleting hides the comment: it leaves the list and the site.
		await item( 'second' ).getByTestId( 'qlc-comment-delete' ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Delete comment?'
		);
		// A moderator's hide is not final (decision D77).
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			'hidden from the site but not permanently deleted'
		);
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toContainText(
			'The comment has been deleted'
		);
		await expect( item( 'second' ) ).toHaveCount( 0 );
		await expect(
			page.getByTestId( 'qlc-post-comments-total' )
		).toHaveText( 'Total comments: 1' );
		expect(
			sql(
				`SELECT visible FROM wp_quelora_comments WHERE _id = '${ comments.second }'`
			)
		).toBe( '0' );
		expect(
			sql(
				`SELECT hidden_by FROM wp_quelora_comments WHERE _id = '${ comments.second }'`
			)
		).toBe( 'moderator' );

		// Banning: the confirmation and the notice name the member as written.
		// The first ban button is the comment's own; its reply has one too.
		await item( 'first' ).getByTestId( 'qlc-comment-ban' ).first().click();
		const confirmation = page.getByTestId( 'qlc-confirm' );
		await expect( confirmation ).toContainText(
			`You are about to ban ${ NAME_HTML } from commenting`
		);
		await expect( confirmation.locator( 'b, strong' ) ).toHaveCount( 0 );
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			`User ${ NAME_HTML } has been banned`
		);
		expect(
			sql(
				`SELECT isBanned FROM wp_quelora_profiles WHERE author = '${ author }'`
			)
		).toBe( '1' );

		// The banned member can no longer write; their comments stay.
		const refused = await asMember(
			visitor,
			'POST',
			`comments/${ post.entity }/comment`,
			{ text: 'After the ban' }
		);
		expect( refused.status ).toBe( 403 );
		expect( refused.body.message ).toBe(
			'Your account has been suspended.'
		);
		await expect( item( 'first' ) ).toBeVisible();

		// The back button returns to the posts.
		await page.getByTestId( 'qlc-post-comments-back' ).click();
		await expect(
			page.getByTestId( 'qlc-post-row' ).first()
		).toBeVisible();
		expect( new URL( page.url() ).searchParams.get( 'view' ) ).toBeNull();

		expect( dialogs ).toEqual( [] );
		expect( await page.evaluate( () => window.__qlcXss ) ).toBeUndefined();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'an unknown post shows the API’s message', async ( { page } ) => {
		const recorded = record( page );
		await page.goto(
			`${ APP_PATH }&tab=posts&view=comments&post=f00df00df00df00df00df00d`
		);

		await expect(
			page.getByTestId( 'qlc-post-comments-error' )
		).toHaveText( 'Post not found' );
		// The failed request is the only console error.
		expect(
			recorded.errors.filter( ( error ) => ! /404/.test( error ) )
		).toEqual( [] );
	} );
} );
