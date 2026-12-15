/**
 * Following (decision D89) in the widget, with the switch on (the default): member A follows member B from B's
 * profile; B approves followers (a new profile's default), so B sees A's request under "Pending requests" and
 * approves it; A's button then says Following and both members' counts show the follow. A unfollows from the same
 * button, and when B blocks A, the follow between them ends.
 *
 * The test makes its own post and members. It needs following on, which only `@global-state` tests change (and put
 * back), so it runs with the others.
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
import { wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} The member who follows. */
let follower;
/** @type {import('./lib/browser.mjs').Visitor} The member who is followed. */
let followed;
/** @type {Object} B's comment, whose avatar opens B's profile. */
let followedComment;
/** @type {{follower: string, followed: string}} The members' `author` ids. */
const authors = {};

/**
 * A member's own profile, from the API.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The member.
 * @return {Promise<Object>} The `profile` of `GET /profile/get`.
 */
async function ownProfile( visitor ) {
	const response = await asMember( visitor, 'GET', 'profile/get' );
	expect( response.status ).toBe( 200 );
	return response.body.profile;
}

/**
 * The follows the API counts: A's following and B's followers.
 *
 * @return {Promise<number[]>} `[following of A, followers of B]`.
 */
async function counts() {
	return [
		( await ownProfile( follower ) ).counts.following,
		( await ownProfile( followed ) ).counts.followers,
	];
}

/**
 * Opens B's profile from B's comment, in a new page view of the post, and returns the Follow button there.
 *
 * @return {Promise<import('@playwright/test').Locator>} The button.
 */
async function followButton() {
	await follower.page.goto( follower.post.url );
	await follower.openPost();
	await follower.openThread();
	await follower
		.comment( followedComment._id )
		.locator( '.ql-avatar' )
		.first()
		.click();
	const member = follower.page.locator( '#ql-member-profile-container' );
	await expect( member.locator( '.ql-profile__name' ) ).toBeVisible();
	const button = member.locator(
		`.follow-button[data-member-id="${ authors.followed }"]`
	);
	await expect( button ).toBeVisible();
	return button;
}

/**
 * Opens an entry of a member's profile menu in a new page view of the post.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The member.
 * @param {string}                              action  The entry's `data-action`.
 */
async function openMenuEntry( visitor, action ) {
	await visitor.page.goto( visitor.post.url );
	await visitor.openPost();
	await visitor.openThread();
	await visitor.page.locator( '#ql-comment-bar .profile-settings' ).click();
	await visitor.page
		.locator(
			`.ql-profile-dropup .ql-profile-dropup__item[data-action="${ action }"]`
		)
		.click();
}

test.beforeAll( async ( { browser } ) => {
	const stamp = Date.now();
	post = newPost( `Quelora e2e followers ${ stamp }` );
	post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
	follower = await newMember( browser, `quelora-e2e-fo-${ stamp }` );
	followed = await newMember( browser, `quelora-e2e-fd-${ stamp }` );
	for ( const visitor of [ follower, followed ] ) {
		visitor.post = { id: post.id, url: post.url };
	}
	followedComment = await comment(
		followed,
		post.entity,
		'A comment to be followed for'
	);
	authors.follower = ( await ownProfile( follower ) ).author;
	authors.followed = ( await ownProfile( followed ) ).author;
} );

test.afterEach( () => {
	for ( const visitor of [ follower, followed ] ) {
		expect(
			visitor.foreignRequests(),
			`Requests of ${ visitor.user.login } to other hosts`
		).toEqual( [] );
	}
} );

test.afterAll( async () => {
	await removeMember( follower );
	await removeMember( followed );
	if ( post ) {
		wp( [ 'post', 'delete', String( post.id ), '--force' ] );
	}
} );

test( 'A asks to follow B, who approves the request', async () => {
	const button = await followButton();
	await expect( button ).toHaveAttribute(
		'data-follow-state',
		'not-following'
	);

	const asked = await follower.answerTo(
		'POST',
		/\/profile\/[^/]+\/follow$/,
		() => button.click()
	);
	expect( asked.status() ).toBe( 200 );
	expect( ( await asked.json() ).requiresApproval ).toBe( true );
	await expect( button ).toHaveAttribute( 'data-follow-state', 'pending' );
	expect( await counts() ).toEqual( [ 0, 0 ] );

	await openMenuEntry( followed, 'follow-request' );
	const request = followed.page.locator(
		`#ql-follow-request .follower-item[data-member-id="${ authors.follower }"]`
	);
	await expect( request ).toBeVisible();
	const approved = await followed.answerTo(
		'PATCH',
		/\/profile\/[^/]+\/follow\/approve$/,
		() => request.locator( '.accept-request' ).click()
	);
	expect( approved.status() ).toBe( 200 );
	expect( ( await approved.json() ).message ).toBe( 'Request approved' );
	await expect( request ).toHaveCount( 0 );
	expect( ( await ownProfile( followed ) ).followRequests ).toEqual( [] );
} );

test( 'A follows B: the button says Following and the counts show it', async () => {
	expect( await counts() ).toEqual( [ 1, 1 ] );
	const button = await followButton();
	await expect( button ).toHaveAttribute( 'data-follow-state', 'following' );

	await openMenuEntry( followed, 'view-profile' );
	const profile = followed.page.locator( '#ql-profile' );
	await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();
	await expect(
		profile.locator(
			'.ql-profile__dropdown-item[data-tab="follower"] .ql-profile__dropdown-badge'
		)
	).toHaveText( '1' );
	await expect(
		profile.locator(
			'.ql-profile__dropdown-item[data-tab="followed"] .ql-profile__dropdown-badge'
		)
	).toHaveText( '0' );
} );

test( 'A unfollows B from the same button', async () => {
	const button = await followButton();
	await expect( button ).toHaveAttribute( 'data-follow-state', 'following' );

	const unfollowed = await follower.answerTo(
		'DELETE',
		/\/profile\/[^/]+\/follow$/,
		() => button.click()
	);

	expect( unfollowed.status() ).toBe( 200 );
	await expect( button ).toHaveAttribute(
		'data-follow-state',
		'not-following'
	);
	expect( await counts() ).toEqual( [ 0, 0 ] );
} );

test( 'blocking ends the follow between both members', async () => {
	// Without approval the follow is stored at once.
	sql(
		`UPDATE wp_quelora_profiles SET settings_privacy_followerApproval = 0 WHERE author = '${ authors.followed }'`
	);
	const follow = await asMember(
		follower,
		'POST',
		`profile/${ authors.followed }/follow`
	);
	expect( follow.body ).toEqual( {
		status: 'ok',
		message: 'You are now following this user',
		requiresApproval: false,
	} );
	expect( await counts() ).toEqual( [ 1, 1 ] );

	const blocked = await asMember(
		followed,
		'POST',
		`profile/${ authors.follower }/block`
	);

	expect( blocked.status ).toBe( 200 );
	expect( await counts() ).toEqual( [ 0, 0 ] );
	const again = await asMember(
		follower,
		'POST',
		`profile/${ authors.followed }/follow`
	);
	expect( again.status ).toBe( 403 );
} );
