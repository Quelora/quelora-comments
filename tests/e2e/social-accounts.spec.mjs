/**
 * Members' social accounts (task 11.4, decision D145, plan specs/social-accounts.md §13): the administrator turns them
 * on in Settings → Profiles with Instagram, X and WhatsApp checked; a member fills their accounts in from their own profile (handles only; a
 * URL is refused in the form); another member sees them only in the profile modal, as links that open in a new tab
 * with `nofollow ugc noopener noreferrer`, without WhatsApp (followers only by default), and never in the thread; a
 * profile that shows its activity to followers only shows a non-follower nothing; a guest gets no profile at all and
 * no handle anywhere in the page; a moderator clears a member's links from the Users screen; with the switch off
 * nothing is drawn and `/config` has no `profile.socialLinks`.
 *
 * The switch is the site's (`quelora_settings`), so the file is `@global-state`; the option is put back afterwards.
 * The post and the members are the file's own.
 */
import { test, expect } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { API_PATH, Visitor } from './lib/browser.mjs';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

const SETTINGS = 'quelora_settings';
const REL = 'nofollow ugc noopener noreferrer';

/** The handles the owner types, as the profile shows them. */
const INSTAGRAM = 'e2e.qlsocial';
const X = 'e2eqlsocialx';
const WHATSAPP = '5491155550110';

/** @type {?string} */
let savedSettings = null;
/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {Visitor} The member who adds the accounts. */
let owner;
/** @type {Visitor} A member who reads them. */
let viewer;
/** @type {Object} The owner's comment, whose avatar opens their profile. */
let ownerComment;

/**
 * Turns social accounts on (Instagram, X and WhatsApp checked) or off in the stored site settings.
 *
 * @param {boolean} enabled Whether members may add them.
 */
function setSocialLinks( enabled ) {
	wp( [
		'eval',
		`$tree = json_decode( (string) get_option( '${ SETTINGS }', '{}' ), true );
		$tree = is_array( $tree ) ? $tree : array();
		$tree['profiles'] = array( 'socialLinks' => array(
			'enabled' => ${ enabled ? 'true' : 'false' },
			'networks' => array( 'instagram' => true, 'x' => true, 'whatsapp' => true ),
			'eligibility' => 'everyone',
		) );
		update_option( '${ SETTINGS }', wp_json_encode( $tree ) );`,
	] );
}

/**
 * Who sees the owner's activity (and so their accounts).
 *
 * @param {string} audience `everyone`, `followers` or `onlyme`.
 */
function setOwnerActivity( audience ) {
	sql(
		`UPDATE wp_quelora_profiles SET settings_privacy_showActivity = '${ audience }' WHERE wp_user_id = ${ owner.user.id }`
	);
}

/**
 * Opens an entry of a member's profile menu in a new page view of the post.
 *
 * @param {Visitor} visitor The member.
 * @param {string}  action  The entry's `data-action`.
 */
async function openMenuEntry( visitor, action ) {
	await visitor.page.goto( post.url );
	await visitor.openPost();
	await visitor.openThread();
	await visitor.page.locator( '#ql-comment-bar .profile-settings' ).click();
	await visitor.page
		.locator(
			`.ql-profile-dropup .ql-profile-dropup__item[data-action="${ action }"]`
		)
		.click();
}

/**
 * Opens the owner's profile from their comment, as the viewer, in a new page view of the post.
 *
 * @return {Promise<import('@playwright/test').Locator>} The member profile.
 */
async function ownerProfileAsViewer() {
	await viewer.page.goto( post.url );
	await viewer.openPost();
	await viewer.openThread();
	await viewer
		.comment( ownerComment._id )
		.locator( '.ql-avatar' )
		.first()
		.click();
	const profile = viewer.page.locator( '#ql-member-profile-container' );
	await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();
	return profile;
}

test.describe.configure( { mode: 'serial' } );

test.describe( 'members’ social accounts', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		try {
			savedSettings = wp( [ 'option', 'get', SETTINGS ] );
		} catch {
			savedSettings = null;
		}
		setSocialLinks( false );
		const stamp = Date.now();
		post = newPost( `Quelora e2e social accounts ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		owner = await newMember( browser, `quelora-e2e-so-${ stamp }` );
		viewer = await newMember( browser, `quelora-e2e-sv-${ stamp }` );
		for ( const visitor of [ owner, viewer ] ) {
			visitor.post = { id: post.id, url: post.url };
		}
		ownerComment = await comment(
			owner,
			post.entity,
			'A comment by a member with social accounts'
		);
	} );

	test.afterEach( () => {
		for ( const visitor of [ owner, viewer ] ) {
			expect(
				visitor.foreignRequests(),
				`Requests of ${ visitor.user.login } to other hosts`
			).toEqual( [] );
		}
	} );

	test.afterAll( async () => {
		if ( savedSettings === null ) {
			wp( [ 'option', 'delete', SETTINGS ] );
		} else {
			wp( [ 'option', 'update', SETTINGS, savedSettings ] );
		}
		await removeMember( owner );
		await removeMember( viewer );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'the administrator turns them on in Settings → Profiles', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=settings&section=profiles` );
		const enabled = page.getByTestId( 'qlc-settings-social-enabled' );
		await expect( enabled ).not.toBeChecked();
		await enabled.check();
		for ( const network of [ 'instagram', 'x', 'whatsapp' ] ) {
			await page
				.getByTestId( `qlc-settings-social-${ network }` )
				.check();
		}
		await expect(
			page.getByTestId( 'qlc-settings-social-everyone' )
		).toBeChecked();
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
			'Settings saved.'
		);

		const config = await asMember( viewer, 'GET', 'config' );
		expect( config.body.profile.socialLinks ).toBe( true );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a member fills their accounts in from their own profile', async () => {
		await openMenuEntry( owner, 'view-profile' );
		const profile = owner.page.locator( '#ql-profile' );
		await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();
		const band = profile.locator(
			'.ql-profile__social[data-social-links="own"]'
		);
		await expect( band.locator( '.ql-profile__social-link' ) ).toHaveCount(
			0
		);
		await band.locator( '.ql-profile__social-edit' ).click();

		const form = owner.page.locator( '.ql-modal .ql-social-form' );
		await expect( form.locator( '.ql-social-field' ) ).toHaveCount( 3 );
		const warning = form.locator( '[data-social-warning]' );
		await expect( warning ).toBeHidden();

		// A link is refused in the form: nothing is sent.
		await form
			.locator( '#ql-social-instagram' )
			.fill( 'https://evil.example/e2e' );
		await owner.page.locator( '.ql-modal .save-button' ).click();
		await expect(
			form.locator( '.ql-social-field[data-network="instagram"]' )
		).toHaveClass( /has-error/ );
		expect( owner.requestsTo( 'profile/social-links' ) ).toEqual( [] );

		await form.locator( '#ql-social-instagram' ).fill( `@${ INSTAGRAM }` );
		await form.locator( '#ql-social-x' ).fill( X );
		await form
			.locator( '#ql-social-whatsapp' )
			.fill( '+54 9 11 5555-0110' );
		await expect( warning ).toBeVisible();
		await expect( form.locator( '#ql-social-audience' ) ).toHaveValue(
			'followers'
		);
		const [ saved ] = await Promise.all( [
			owner.page.waitForResponse(
				( response ) =>
					response.url().includes( 'profile/social-links' ) &&
					response.request().method() === 'PUT'
			),
			owner.page.locator( '.ql-modal .save-button' ).click(),
		] );
		expect( saved.status() ).toBe( 200 );

		await expect( band.locator( '.ql-profile__social-link' ) ).toHaveCount(
			3
		);
		await expect(
			band.locator( '.ql-profile__social-link--whatsapp' )
		).toHaveAttribute( 'href', `https://wa.me/${ WHATSAPP }` );
		const stored = await asMember( owner, 'GET', 'profile/get' );
		expect( stored.body.profile.socialLinksEdit.values ).toEqual( {
			instagram: INSTAGRAM,
			x: X,
			whatsapp: WHATSAPP,
		} );
	} );

	test( 'another member sees them only in the profile modal, as safe links', async () => {
		const profile = await ownerProfileAsViewer();
		const links = profile.locator( '.ql-profile__social-link' );
		await expect( links ).toHaveCount( 2 );
		await expect(
			profile.locator( '.ql-profile__social-link--instagram' )
		).toHaveAttribute( 'href', `https://instagram.com/${ INSTAGRAM }` );
		await expect(
			profile.locator( '.ql-profile__social-link--x' )
		).toHaveAttribute( 'href', `https://x.com/${ X }` );
		for ( const link of await links.all() ) {
			await expect( link ).toHaveAttribute( 'rel', REL );
			await expect( link ).toHaveAttribute( 'target', '_blank' );
		}
		await expect(
			profile.locator( '.ql-profile__social-link--whatsapp' )
		).toHaveCount( 0 );
		await expect(
			profile.locator( '.ql-profile__social-report' )
		).toBeVisible();

		// Nowhere else: not in the thread, not in its answer.
		await expect(
			viewer.page.locator(
				'.ql-community-threads .ql-profile__social-link'
			)
		).toHaveCount( 0 );
		const thread = await asMember(
			viewer,
			'GET',
			`posts/${ post.entity }/thread`
		);
		expect( thread.status ).toBe( 200 );
		const json = JSON.stringify( thread.body );
		expect( json ).not.toContain( X );
		expect( json ).not.toContain( 'socialLinks' );
	} );

	test( 'a non-follower sees what the profile’s privacy allows, a guest nothing', async ( {
		browser,
	} ) => {
		setOwnerActivity( 'followers' );
		try {
			const profile = await ownerProfileAsViewer();
			await expect(
				profile.locator( '.ql-profile__social' )
			).toHaveCount( 0 );
			const read = await asMember(
				viewer,
				'GET',
				`profile/${ ownerComment.author }/get`
			);
			expect( read.body.profile.socialLinks ).toBeUndefined();
		} finally {
			setOwnerActivity( 'everyone' );
		}

		const guest = await Visitor.create( browser );
		try {
			await guest.page.goto( post.url );
			await guest.page
				.locator( '[data-entity-anchor]' )
				.scrollIntoViewIfNeeded();
			const html = await guest.page.content();
			expect( html ).not.toContain( INSTAGRAM );
			expect( html ).not.toContain( X );
			// The profile reads ask for a member's token.
			const answer = await guest.page.evaluate(
				async ( { url, clientId } ) =>
					(
						await window.fetch( url, {
							headers: { 'X-Client-Id': clientId },
						} )
					).status,
				{
					url: `${ API_PATH }profile/${ ownerComment.author }/get`,
					clientId: wp( [ 'option', 'get', 'quelora_client_id' ] ),
				}
			);
			expect( answer ).toBe( 401 );
		} finally {
			await guest.close();
		}
	} );

	test( 'a moderator clears a member’s links from the Users screen', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const own = ( await asMember( owner, 'GET', 'profile/get' ) ).body
			.profile;
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=users` );
		await expect( page.getByTestId( 'qlc-users' ) ).toBeVisible();
		await page.getByLabel( 'Search' ).fill( own.name );
		const row = page.locator(
			`[data-testid="qlc-user-row"][data-author="${ own.author }"]`
		);
		await expect( row ).toHaveCount( 1 );
		await row.getByTestId( 'qlc-user-clear-links' ).click();
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'Profile links cleared'
		);

		const after = ( await asMember( owner, 'GET', 'profile/get' ) ).body
			.profile;
		expect( after.socialLinks ).toEqual( [] );
		expect( after.socialLinksEdit.values ).toEqual( {} );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'with the switch off nothing is drawn', async () => {
		setSocialLinks( false );
		const config = await asMember( viewer, 'GET', 'config' );
		expect( config.body.profile.socialLinks ).toBeUndefined();

		const profile = await ownerProfileAsViewer();
		await expect( profile.locator( '.ql-profile__social' ) ).toHaveCount(
			0
		);
		await openMenuEntry( owner, 'view-profile' );
		const own = owner.page.locator( '#ql-profile' );
		await expect( own.locator( '.ql-profile__name' ) ).toBeVisible();
		await expect( own.locator( '.ql-profile__social' ) ).toHaveCount( 0 );
	} );
} );
