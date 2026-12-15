/**
 * The users screen (specs/admin-ui-porting.md T15; specs/admin-api.md U1–U3, M5, M6), as a moderator (the editor
 * `quelora-e2e-moderator`): a member shows in the list and is found by name; ban and unban from the list update the
 * row; a ban from the post comments view (T13) shows here; the modal's statistics and comments tabs load, and a
 * comment opens its post's comments; the statistics refresh only in real-time mode while the browser tab is visible
 * (decision D59). A name and a comment with markup show as text (defect C2).
 *
 * The tests run on a post and a member of their own, created and deleted here.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import {
	TEXT_HTML,
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** This file's post, member, the member's `author` id, given name and comments, and the post's `_id`. */
let post;
let author;
let givenName;
let postId;
/** A user name with markup, unique to the run (names are unique, at most 15 characters). */
let nameHtml;
const comments = {};

test.describe( 'admin users', () => {
	/** The member's browser, logged in. */
	let visitor;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e users screen ${ stamp }` );
		visitor = await newMember( browser, `quelora-e2e-us-${ stamp }` );
		comments.first = await comment(
			visitor,
			post.entity,
			'The first e2e comment of the users screen'
		);
		comments.second = await comment(
			visitor,
			post.entity,
			'The second e2e comment of the users screen'
		);
		author = comments.first.author;
		givenName = `Usersscreen${ stamp }`;
		nameHtml = `<i>${ String( stamp ).slice( -6 ) }</i>`;

		sql(
			`UPDATE wp_quelora_profiles SET name = '${ nameHtml }', given_name = '${ givenName }' WHERE author = '${ author }'`
		);
		sql(
			`UPDATE wp_quelora_comments SET text = '${ TEXT_HTML }' WHERE _id = '${ comments.second._id }'`
		);
		postId = sql(
			`SELECT _id FROM wp_quelora_posts WHERE entity = '${ post.entity }'`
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

	/**
	 * Opens the Users tab and searches the member.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 * @return {Promise<import('@playwright/test').Locator>} The member's row.
	 */
	const findMember = async ( page ) => {
		await page.goto( `${ APP_PATH }&tab=users` );
		await expect( page.getByTestId( 'qlc-users' ) ).toBeVisible();
		await page.getByLabel( 'Search' ).fill( givenName );
		const rows = page.getByTestId( 'qlc-user-row' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toHaveAttribute( 'data-author', author );
		return rows.first();
	};

	const isBanned = () =>
		sql(
			`SELECT isBanned FROM wp_quelora_profiles WHERE author = '${ author }'`
		);

	test( 'the list finds a member, bans and unbans, showing markup as text', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const row = await findMember( page );

		await expect( row.getByTestId( 'qlc-user-name' ) ).toHaveText(
			nameHtml
		);
		await expect( row.getByTestId( 'qlc-user-full-name' ) ).toHaveText(
			`(${ givenName })`
		);
		await expect( row.locator( 'i, b' ) ).toHaveCount( 0 );
		await expect( row.getByTestId( 'qlc-user-banned' ) ).toHaveCount( 0 );

		// Ban: the confirmation, the notice, the chip and the stored flag.
		await row.getByTestId( 'qlc-user-ban' ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Ban user?'
		);
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'User banned successfully'
		);
		await expect( row.getByTestId( 'qlc-user-banned' ) ).toBeVisible();
		expect( isBanned() ).toBe( '1' );

		// Unban from the same row.
		await row.getByTestId( 'qlc-user-unban' ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			'Unban user?'
		);
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'User unbanned successfully'
		);
		await expect( row.getByTestId( 'qlc-user-banned' ) ).toHaveCount( 0 );
		await expect( row.getByTestId( 'qlc-user-ban' ) ).toBeVisible();
		expect( isBanned() ).toBe( '0' );

		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a member banned from a post’s comments shows as banned', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto(
			`${ APP_PATH }&tab=posts&view=comments&post=${ postId }`
		);
		await page
			.locator(
				`[data-testid="qlc-comment"][data-id="${ comments.first._id }"]`
			)
			.getByTestId( 'qlc-comment-ban' )
			.first()
			.click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'has been banned'
		);
		expect( isBanned() ).toBe( '1' );

		const row = await findMember( page );
		await expect( row.getByTestId( 'qlc-user-banned' ) ).toBeVisible();
		await expect( row.getByTestId( 'qlc-user-unban' ) ).toBeVisible();

		// Lift the ban for the next tests.
		await row.getByTestId( 'qlc-user-unban' ).click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( row.getByTestId( 'qlc-user-banned' ) ).toHaveCount( 0 );
		expect( isBanned() ).toBe( '0' );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the modal shows the statistics and the comments, and opens a comment’s post', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const row = await findMember( page );
		await row.getByTestId( 'qlc-user-view' ).click();

		const modal = page.getByTestId( 'qlc-user-modal' );
		await expect( modal.getByTestId( 'qlc-user-modal-name' ) ).toHaveText(
			nameHtml
		);
		await expect(
			modal.getByTestId( 'qlc-user-stats-comments' )
		).toHaveText( '2' );
		await expect( modal.getByTestId( 'qlc-user-stats-likes' ) ).toHaveText(
			'0'
		);
		await expect(
			modal.getByTestId( 'qlc-user-stats-replies' )
		).toHaveText( '0' );
		await expect(
			modal.locator( '[data-testid="qlc-user-stats-chart"] svg' ).first()
		).toBeVisible();

		// The comments, newest first; markup shows as written.
		await modal.getByTestId( 'qlc-user-modal-comments-tab' ).click();
		const items = modal.getByTestId( 'qlc-user-comment' );
		await expect( items ).toHaveCount( 2 );
		await expect( items.first() ).toHaveAttribute(
			'data-id',
			comments.second._id
		);
		await expect(
			items.first().getByTestId( 'qlc-user-comment-text' )
		).toHaveText( TEXT_HTML );
		await expect( modal.locator( 'img[src="x"]' ) ).toHaveCount( 0 );

		// The search narrows the list.
		await modal.getByTestId( 'qlc-user-comments-search' ).fill( 'first' );
		await expect( items ).toHaveCount( 1 );
		await expect( items.first() ).toHaveAttribute(
			'data-id',
			comments.first._id
		);

		// A comment opens its post's comments.
		await items.first().getByTestId( 'qlc-user-comment-view' ).click();
		await expect( page.getByTestId( 'qlc-post-comments' ) ).toBeVisible();
		await expect( modal ).toHaveCount( 0 );
		const url = new URL( page.url() );
		expect( url.searchParams.get( 'tab' ) ).toBe( 'posts' );
		expect( url.searchParams.get( 'view' ) ).toBe( 'comments' );
		expect( url.searchParams.get( 'post' ) ).toBe( postId );

		expect( await page.evaluate( () => window.__qlcXss ) ).toBeUndefined();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the statistics refresh only in real-time mode while the tab is visible', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.clock.install();
		const statsRequests = () =>
			recorded.requests.filter( ( url ) =>
				new URL( url ).pathname.endsWith(
					`/client/users/${ author }/stats`
				)
			).length;
		const setHidden = ( hidden ) =>
			page.evaluate( ( value ) => {
				Object.defineProperty( document, 'hidden', {
					configurable: true,
					get: () => value,
				} );
				document.dispatchEvent( new Event( 'visibilitychange' ) );
			}, hidden );

		const row = await findMember( page );
		await row.getByTestId( 'qlc-user-view' ).click();
		const modal = page.getByTestId( 'qlc-user-modal' );
		await expect(
			modal.getByTestId( 'qlc-user-stats-comments' )
		).toHaveText( '2' );
		expect( statsRequests() ).toBe( 1 );

		// Real-time mode off: nothing more.
		await page.clock.runFor( 65000 );
		expect( statsRequests() ).toBe( 1 );

		// On: every 30 seconds.
		await modal.getByLabel( 'Realtime' ).check();
		await page.clock.runFor( 31000 );
		await expect.poll( statsRequests ).toBe( 2 );

		// Hidden browser tab: paused; shown again: at once, then at the interval.
		await setHidden( true );
		await page.clock.runFor( 65000 );
		expect( statsRequests() ).toBe( 2 );
		await setHidden( false );
		await expect.poll( statsRequests ).toBe( 3 );
		await page.clock.runFor( 31000 );
		await expect.poll( statsRequests ).toBe( 4 );

		// The comments tab: no statistics requests.
		await modal.getByTestId( 'qlc-user-modal-comments-tab' ).click();
		await expect( modal.getByTestId( 'qlc-user-comment' ) ).toHaveCount(
			2
		);
		await page.clock.runFor( 65000 );
		expect( statsRequests() ).toBe( 4 );

		expect( recorded.errors ).toEqual( [] );
	} );
} );
