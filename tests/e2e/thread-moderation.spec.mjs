/**
 * Moderation from the thread (stage 11.1, specs/frontend-moderation.md): with AI moderation off (the suite's
 * default settings) it is on, so a member with `moderate_comments` gets a pending comment in place with its badge,
 * and the comment menu's moderator row approves, hides (after a second click), shows, bans the author (after a second
 * click) and lifts the ban, each through the public moderation routes. A plain member gets neither the pending
 * comment nor the row, and a request they forge answers 403 with nothing changed.
 *
 * The same controls work in the thread in the page on desktop (11.5): that test sets "Show comments" to the page and
 * puts it back, so it is `@global-state`.
 *
 * The test makes its own post, members and comments, and removes them afterwards. Nothing creates pending comments
 * yet (11.3 will), so the pending one is set in the database before anyone reads the thread.
 */
import { test, expect } from '@playwright/test';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** @type {{ id: number, title: string, entity: string, url: string }} */
let post;

/** @type {import('./lib/browser.mjs').Visitor} The comments' author. */
let author;

/** @type {import('./lib/browser.mjs').Visitor} A member with `moderate_comments`. */
let moderator;

/** @type {import('./lib/browser.mjs').Visitor} A member without it. */
let member;

/** @type {Object} */
let shown;

/** @type {Object} */
let pending;

test.beforeAll( async ( { browser } ) => {
	const stamp = Date.now();
	post = newPost( `Quelora e2e thread moderation ${ stamp }` );
	post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
	author = await newMember( browser, `quelora-e2e-tma-${ stamp }` );
	moderator = await newMember( browser, `quelora-e2e-tmm-${ stamp }` );
	member = await newMember( browser, `quelora-e2e-tmu-${ stamp }` );
	wp( [
		'user',
		'add-cap',
		String( moderator.user.id ),
		'moderate_comments',
	] );
	for ( const visitor of [ author, moderator, member ] ) {
		visitor.post = { id: post.id, url: post.url };
	}
	shown = await comment( author, post.entity, 'A comment every reader sees' );
	pending = await comment(
		author,
		post.entity,
		'A comment waiting for approval'
	);
	// Pending comments are never counted: take this one out of the post's and the author's counters.
	sql(
		`UPDATE wp_quelora_comments SET visible = 0, hidden_by = 'pending' WHERE _id = '${ pending._id }'`
	);
	sql(
		`UPDATE wp_quelora_posts SET commentCount = commentCount - 1 WHERE entity = '${ post.entity }'`
	);
	sql(
		`UPDATE wp_quelora_profiles SET commentsCount = commentsCount - 1 WHERE author = '${ pending.author }'`
	);
} );

test.afterAll( async () => {
	await removeMember( author );
	await removeMember( moderator );
	await removeMember( member );
	if ( post ) {
		wp( [ 'post', 'delete', String( post.id ), '--force' ] );
	}
} );

/**
 * A comment's row in the database.
 *
 * @param {string} id The comment id.
 * @return {string} `visible` and `hidden_by`, tab-separated (`NULL` for none).
 */
const row = ( id ) =>
	sql(
		`SELECT visible, IFNULL(hidden_by, 'NULL') FROM wp_quelora_comments WHERE _id = '${ id }'`
	);

/** @return {string} The author's ban flag in the database. */
const banned = () =>
	sql(
		`SELECT isBanned FROM wp_quelora_profiles WHERE author = '${ shown.author }'`
	);

/**
 * Clicks a moderator button of the open comment menu and waits for its answer.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The moderator.
 * @param {string}                              action  The button's action.
 * @param {boolean}                             confirm Whether it asks for a second click first.
 * @return {Promise<import('@playwright/test').Response>} The answer.
 */
async function press( visitor, action, confirm = false ) {
	const button = visitor.page.locator(
		`.ql-modal .ql-action-bar__row--moderation [data-mod-action="${ action }"]`
	);
	if ( confirm ) {
		await button.click();
		await expect( button ).toHaveText( /Click again to confirm/ );
	}
	return visitor.answerTo( 'POST', /\/moderation(\/author)?$/, () =>
		button.click()
	);
}

test( 'a member gets no pending comment and no moderator control, and a forged request answers 403', async () => {
	await member.openPost();
	await member.openThread();
	await expect( member.comment( shown._id ) ).toBeVisible();
	await expect( member.comment( pending._id ) ).toHaveCount( 0 );
	await expect( member.page.locator( '.ql-mod-badge' ) ).toHaveCount( 0 );

	await member.openCommentMenu( shown._id );
	await expect(
		member.page.locator( '.ql-modal .report-button' )
	).toBeVisible();
	await expect(
		member.page.locator( '.ql-modal .ql-action-bar__row--moderation' )
	).toHaveCount( 0 );

	for ( const [ path, action ] of [
		[
			`comments/${ post.entity }/comment/${ shown._id }/moderation`,
			'hide',
		],
		[
			`comments/${ post.entity }/comment/${ pending._id }/moderation`,
			'approve',
		],
		[
			`comments/${ post.entity }/comment/${ shown._id }/moderation/author`,
			'ban',
		],
	] ) {
		const forged = await asMember( member, 'POST', path, { action } );
		expect( forged.status, path ).toBe( 403 );
	}
	expect( row( shown._id ) ).toBe( '1\tNULL' );
	expect( row( pending._id ) ).toBe( '0\tpending' );
	expect( banned() ).toBe( '0' );
	expect( member.errors ).toEqual( [] );
} );

test( 'a moderator approves, hides, shows, bans and lifts the ban from the thread', async () => {
	const { page } = moderator;
	await moderator.openPost();
	await moderator.openThread();

	// The pending comment is drawn in place, with its text and the badge.
	const waiting = moderator.comment( pending._id );
	await expect( waiting ).toHaveAttribute( 'data-mod-state', 'pending' );
	await expect( moderator.commentBody( pending._id ) ).toContainText(
		'A comment waiting for approval'
	);
	await expect( waiting.locator( '.ql-mod-badge' ) ).toHaveText(
		'Pending approval'
	);

	// Approve.
	await moderator.openCommentMenu( pending._id );
	const controls = page.locator(
		'.ql-modal .ql-action-bar__row--moderation'
	);
	await expect( controls.locator( '[data-mod-action]' ) ).toHaveCount( 3 );
	let answer = await press( moderator, 'approve' );
	expect( answer.status() ).toBe( 200 );
	await expect( waiting ).toHaveAttribute( 'data-mod-state', 'visible' );
	await expect( waiting.locator( '.ql-mod-badge' ) ).toHaveCount( 0 );
	expect( row( pending._id ) ).toBe( '1\tNULL' );

	// Hide asks for a second click.
	const visible = moderator.comment( shown._id );
	await moderator.openCommentMenu( shown._id );
	answer = await press( moderator, 'hide', true );
	expect( answer.status() ).toBe( 200 );
	await expect( visible ).toHaveAttribute( 'data-mod-state', 'hidden' );
	await expect( visible.locator( '.ql-mod-badge' ) ).toHaveText( 'Hidden' );
	expect( row( shown._id ) ).toBe( '0\tmoderator' );

	// Show.
	await moderator.openCommentMenu( shown._id );
	answer = await press( moderator, 'show' );
	expect( answer.status() ).toBe( 200 );
	await expect( visible ).toHaveAttribute( 'data-mod-state', 'visible' );
	expect( row( shown._id ) ).toBe( '1\tNULL' );

	// Ban asks for a second click; the lift does not.
	await moderator.openCommentMenu( shown._id );
	answer = await press( moderator, 'ban', true );
	expect( answer.status() ).toBe( 200 );
	await expect( visible ).toHaveAttribute( 'data-author-banned', 'true' );
	expect( banned() ).toBe( '1' );

	await moderator.openCommentMenu( shown._id );
	answer = await press( moderator, 'unban' );
	expect( answer.status() ).toBe( 200 );
	await expect( visible ).toHaveAttribute( 'data-author-banned', 'false' );
	expect( banned() ).toBe( '0' );

	expect( moderator.errors ).toEqual( [] );
	expect( moderator.foreignRequests() ).toEqual( [] );
} );

/** The site settings store, through WP-CLI (as inline-thread.spec.mjs). */
const STORE =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher(' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() ) ) )';

test.describe( 'in the thread in the page on desktop', GLOBAL_STATE, () => {
	/** "Show comments" before the test, put back afterwards. */
	let before;

	test.beforeAll( () => {
		before = wp( [
			'eval',
			`echo ${ STORE }->load()->thread()->display();`,
		] );
		wp( [
			'eval',
			`${ STORE }->saveThread( [ 'display' => 'inline_desktop' ] );`,
		] );
	} );

	test.afterAll( () => {
		if ( before ) {
			wp( [
				'eval',
				`${ STORE }->saveThread( [ 'display' => '${ before }' ] );`,
			] );
		}
	} );

	test( 'a moderator approves, hides and shows in the page thread', async () => {
		const { page } = moderator;
		await page.setViewportSize( { width: 1280, height: 800 } );
		await page.goto( post.url );
		await page.locator( '[data-entity-anchor]' ).scrollIntoViewIfNeeded();
		await moderator.waitForBar();
		await expect(
			page.locator( '[data-quelora-inline-state="active"]' )
		).toHaveCount( 1 );
		// The comments box: its own "⋯" menu carries the moderator's controls.
		const inline = ( id ) =>
			page.locator(
				`#ql-inline-root .ql-box__comment[data-comment-id="${ id }"]`
			);
		const moderate = async ( id, action, confirm = false ) => {
			await inline( id )
				.locator(
					':scope > .ql-box__main > .ql-box__meta .ql-box__menu-button'
				)
				.click();
			const item = inline( id ).locator(
				`:scope > .ql-box__main > .ql-box__meta .ql-box__menu [data-menu-action="mod:${ action }"]`
			);
			if ( confirm ) {
				await item.click();
				await expect( item ).toHaveText( /Click again to confirm/ );
			}
			return moderator.answerTo( 'POST', /\/moderation(\/author)?$/, () =>
				item.click()
			);
		};
		await expect( inline( pending._id ) ).toHaveAttribute(
			'data-mod-state',
			'pending'
		);
		await expect( page.locator( '#ql-comments.active' ) ).toHaveCount( 0 );

		let answer = await moderate( pending._id, 'approve' );
		expect( answer.status() ).toBe( 200 );
		await expect( inline( pending._id ) ).toHaveAttribute(
			'data-mod-state',
			'visible'
		);
		expect( row( pending._id ) ).toBe( '1\tNULL' );

		answer = await moderate( shown._id, 'hide', true );
		expect( answer.status() ).toBe( 200 );
		await expect( inline( shown._id ) ).toHaveAttribute(
			'data-mod-state',
			'hidden'
		);
		await expect(
			inline( shown._id ).locator( '.ql-box__badge--moderation' )
		).toHaveText( 'Hidden' );

		answer = await moderate( shown._id, 'show' );
		expect( answer.status() ).toBe( 200 );
		await expect( inline( shown._id ) ).toHaveAttribute(
			'data-mod-state',
			'visible'
		);
		await expect( page.locator( '#ql-comments.active' ) ).toHaveCount( 0 );
		expect( row( shown._id ) ).toBe( '1\tNULL' );
		expect( moderator.errors ).toEqual( [] );
	} );
} );
