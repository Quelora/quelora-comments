/**
 * The reports screen (specs/admin-ui-porting.md T14; specs/admin-api.md M1–M6), as a moderator (the editor
 * `quelora-e2e-moderator`): a member's comment and profile reported by another member show in the queue, and every
 * action updates its row after the refetch: hide and show the comment, ban and unban the author, open the comment in
 * its post's comments, resolve with and without a reason. A name and a comment with markup show as text in the rows
 * and the confirmations (defect C2). A reported comment its author deleted cannot be shown again (decision D77).
 *
 * The tests run on a post and two members of their own, created and deleted here.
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

/** This file's post, the reported member and the member who reports. */
let post;
let author;
let reporter;
/** The reported comment, the author's `author` id and profile `_id`, and the post's `_id`. */
let reported;
let authorId;
let profileId;
let postId;

test.describe( 'admin reports', () => {
	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e reports screen ${ stamp }` );
		author = await newMember( browser, `quelora-e2e-ra-${ stamp }` );
		reporter = await newMember( browser, `quelora-e2e-rr-${ stamp }` );

		reported = await comment(
			author,
			post.entity,
			'A reported e2e comment'
		);
		authorId = reported.author;
		const byComment = await asMember(
			reporter,
			'POST',
			`comments/${ post.entity }/comment/${ reported._id }/report`,
			{
				reason: 'spam',
				observation: 'Looks like spam',
				source: 'community',
			}
		);
		expect( byComment.status ).toBe( 200 );
		const byProfile = await asMember(
			reporter,
			'POST',
			`profile/${ authorId }/report`,
			{ reason: 'abuse', observation: '', source: 'chat' }
		);
		expect( byProfile.status ).toBe( 200 );

		sql(
			`UPDATE wp_quelora_profiles SET name = '${ NAME_HTML }' WHERE author = '${ authorId }'`
		);
		sql(
			`UPDATE wp_quelora_comments SET text = '${ TEXT_HTML }' WHERE _id = '${ reported._id }'`
		);
		profileId = sql(
			`SELECT _id FROM wp_quelora_profiles WHERE author = '${ authorId }'`
		);
		postId = sql(
			`SELECT _id FROM wp_quelora_posts WHERE entity = '${ post.entity }'`
		);
	} );

	test.afterAll( async () => {
		await removeMember( author );
		await removeMember( reporter );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'moderator' );
	} );

	test( 'every action updates its row, and markup shows as text', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			dialog.dismiss();
		} );
		const toast = page.getByTestId( 'qlc-toast' ).last();
		const confirmation = page.getByTestId( 'qlc-confirm' );

		await page.goto( `${ APP_PATH }&tab=reports` );
		// The newest reports first, so this file's are on the first page whatever the site holds.
		await page.getByRole( 'combobox', { name: 'Sort by' } ).click();
		await page.getByRole( 'option', { name: 'Most Recent' } ).click();
		const commentRow = page.locator(
			`[data-testid="qlc-report-row"][data-target="${ reported._id }"]`
		);
		const profileRow = page.locator(
			`[data-testid="qlc-report-row"][data-target="${ profileId }"]`
		);
		await expect( commentRow ).toBeVisible();
		await expect( profileRow ).toBeVisible();
		await expect(
			profileRow.getByTestId( 'qlc-report-author' )
		).toHaveText( NAME_HTML );

		// Markup shows as written.
		await expect(
			commentRow.getByTestId( 'qlc-report-author' )
		).toHaveText( NAME_HTML );
		await expect( commentRow.getByTestId( 'qlc-report-text' ) ).toHaveText(
			`"${ TEXT_HTML }"`
		);
		await expect( commentRow ).toContainText( post.title );
		await expect( commentRow ).toContainText( 'Spam (1)' );
		await expect(
			page.locator( '.reports-container' ).locator( 'b, img[src="x"]' )
		).toHaveCount( 0 );

		// Hide: the confirmation quotes the comment as text; the row shows it hidden.
		await commentRow.getByTestId( 'qlc-report-hide' ).click();
		await expect( confirmation ).toContainText(
			'Are you sure you want to hide this comment?'
		);
		await expect( confirmation ).toContainText( TEXT_HTML );
		await expect( confirmation ).toContainText(
			'You can make it visible again from this report while it is pending.'
		);
		await expect( confirmation.locator( 'i, img, b' ) ).toHaveCount( 0 );
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( toast ).toContainText( 'The comment has been hidden.' );
		await expect(
			commentRow.getByTestId( 'qlc-report-hidden' )
		).toBeVisible();
		expect(
			sql(
				`SELECT visible FROM wp_quelora_comments WHERE _id = '${ reported._id }'`
			)
		).toBe( '0' );

		// Show it again.
		await commentRow.getByTestId( 'qlc-report-unhide' ).click();
		await expect( confirmation ).toContainText(
			'Are you sure you want to make this comment visible again?'
		);
		await expect( confirmation ).toContainText( TEXT_HTML );
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( toast ).toContainText( 'The comment is now visible.' );
		await expect(
			commentRow.getByTestId( 'qlc-report-hidden' )
		).toHaveCount( 0 );
		await expect(
			commentRow.getByTestId( 'qlc-report-hide' )
		).toBeVisible();

		// Ban: both reports about the member show it; the member can no longer comment. Then unban.
		await commentRow.getByTestId( 'qlc-report-ban' ).click();
		await expect( confirmation ).toContainText( 'Ban user?' );
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( toast ).toContainText( 'User banned successfully' );
		await expect(
			commentRow.getByTestId( 'qlc-report-banned' )
		).toBeVisible();
		await expect(
			profileRow.getByTestId( 'qlc-report-banned' )
		).toBeVisible();
		const refused = await asMember(
			author,
			'POST',
			`comments/${ post.entity }/comment`,
			{ text: 'While banned' }
		);
		expect( refused.status ).toBe( 403 );
		await commentRow.getByTestId( 'qlc-report-unban' ).click();
		await expect( confirmation ).toContainText( 'Unban user?' );
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( toast ).toContainText( 'User unbanned successfully' );
		await expect(
			commentRow.getByTestId( 'qlc-report-banned' )
		).toHaveCount( 0 );
		await expect(
			profileRow.getByTestId( 'qlc-report-banned' )
		).toHaveCount( 0 );

		// The comment in its post's comments.
		await commentRow.getByTestId( 'qlc-report-view' ).click();
		await expect( page.getByTestId( 'qlc-post-comments' ) ).toBeVisible();
		expect( new URL( page.url() ).searchParams.get( 'post' ) ).toBe(
			postId
		);
		await expect(
			page.locator(
				`[data-testid="qlc-comment"][data-id="${ reported._id }"]`
			)
		).toContainText( TEXT_HTML );
		await page.goBack();
		await expect( commentRow ).toBeVisible();

		// Resolve the profile report with a reason, then the comment report without one.
		const profileReport = await profileRow.getAttribute( 'data-id' );
		await profileRow.getByTestId( 'qlc-report-resolve' ).click();
		await expect( page.getByTestId( 'qlc-prompt' ) ).toContainText(
			'Resolve Report?'
		);
		await page
			.getByTestId( 'qlc-prompt-input' )
			.fill( `  ${ NAME_HTML }  ` );
		await page.getByTestId( 'qlc-prompt-ok' ).click();
		await expect( toast ).toContainText(
			'The report has been marked as resolved.'
		);
		await expect( profileRow ).toHaveCount( 0 );
		expect(
			sql(
				`SELECT CONCAT(status, '|', resolution_reason) FROM wp_quelora_reports WHERE _id = '${ profileReport }'`
			)
		).toBe( `resolved|${ NAME_HTML }` );

		await commentRow.getByTestId( 'qlc-report-resolve' ).click();
		await page.getByTestId( 'qlc-prompt-ok' ).click();
		await expect( commentRow ).toHaveCount( 0 );
		expect(
			sql(
				`SELECT CONCAT(status, '|', IFNULL(resolution_reason, '-')) FROM wp_quelora_reports WHERE target_id = '${ reported._id }'`
			)
		).toBe( 'resolved|-' );

		expect( dialogs ).toEqual( [] );
		expect( await page.evaluate( () => window.__qlcXss ) ).toBeUndefined();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a reported comment its author deleted cannot be shown again', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const withdrawn = await comment(
			author,
			post.entity,
			'A reported e2e comment its author deletes'
		);
		const report = await asMember(
			reporter,
			'POST',
			`comments/${ post.entity }/comment/${ withdrawn._id }/report`,
			{ reason: 'offensive', observation: '', source: 'community' }
		);
		expect( report.status ).toBe( 200 );
		const deleted = await asMember(
			author,
			'DELETE',
			`comments/${ post.entity }/comment/${ withdrawn._id }/delete`
		);
		expect( deleted.status ).toBe( 200 );

		await page.goto( `${ APP_PATH }&tab=reports` );
		await page.getByRole( 'combobox', { name: 'Sort by' } ).click();
		await page.getByRole( 'option', { name: 'Most Recent' } ).click();
		const row = page.locator(
			`[data-testid="qlc-report-row"][data-target="${ withdrawn._id }"]`
		);

		// Decision D77: marked deleted, without "unhide"; the other actions stay.
		await expect( row.getByTestId( 'qlc-report-deleted' ) ).toHaveText(
			'Comment Deleted'
		);
		await expect( row.getByTestId( 'qlc-report-hidden' ) ).toHaveCount( 0 );
		await expect( row.getByTestId( 'qlc-report-unhide' ) ).toHaveCount( 0 );
		await expect( row.getByTestId( 'qlc-report-hide' ) ).toHaveCount( 0 );
		await expect( row.getByTestId( 'qlc-report-resolve' ) ).toBeVisible();
		expect(
			sql(
				`SELECT CONCAT(visible, '|', hidden_by) FROM wp_quelora_comments WHERE _id = '${ withdrawn._id }'`
			)
		).toBe( '0|author' );

		await row.getByTestId( 'qlc-report-resolve' ).click();
		await page.getByTestId( 'qlc-prompt-ok' ).click();
		await expect( row ).toHaveCount( 0 );
		expect( recorded.errors ).toEqual( [] );
	} );
} );
