/**
 * The widget's feature switches in local mode (decision D89): the plugin's `/config` turns off what it does not offer,
 * so the widget shows no action that cannot work. A member's comment box has no microphone, the settings no "Remember
 * my session" and no push or new-post switch, and the profile form links to the WordPress profile screen instead of
 * its password section. A GIF comment's preview in the profile's Comments tab is an image, not the stored
 * `![GIF](giphy|<id>)` notation. GIFs are on (the switch and a key) until the last test turns them off: the stored
 * GIF then shows as a `[GIF]` label and the page asks Giphy for nothing (decision D132).
 *
 * Following follows the administrator's switch (`followers.enabled` in the `quelora_settings` option). With it off,
 * which these tests set first, another member's profile has no Follow button, the own profile no Followers or
 * Following tab, the menu no "Pending requests" and no "Search accounts" and the settings no follower switches; the
 * last test turns it on and finds all of them. The option is put back afterwards, so the file is `@global-state`.
 *
 * The test makes its own post, two members and their comment. The widget loads GIF images from Giphy's CDN; the test
 * answers those requests itself with a one-pixel GIF, so nothing leaves the machine. It also gives the page a stand-in
 * for the Web Speech API, which the widget needs before it offers dictation, so only the switch leaves the
 * microphone out.
 */
import { test, expect } from '@playwright/test';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/**
 * A Giphy id (letters and digits, as the widget's notation requires) and the image URL the widget builds from it.
 */
const GIF_ID = 'qlE2eFeatureGif';
const GIF_URL = `https://media.giphy.com/media/${ GIF_ID }/giphy.gif`;

/**
 * Requests to Giphy's CDN, which the test answers.
 */
const GIPHY_MEDIA = /^https:\/\/media\.giphy\.com\/media\//;

/**
 * A transparent one-pixel GIF.
 */
const PIXEL = Buffer.from(
	'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7',
	'base64'
);

/**
 * The start of the GIF comment's text, to find it in lists.
 */
const GIF_TEXT = 'A GIF for the profile preview';

/** The option holding the site settings, and its value before the tests (null when it did not exist). */
const SETTINGS = 'quelora_settings';
/** @type {?string} */
let savedSettings = null;
/** The option holding the post defaults (the GIF switch), and its value before the tests. */
const POST_CONFIG = 'quelora_post_config';
/** @type {?string} */
let savedPostConfig = null;

/**
 * Turns GIFs on or off: the switch (`postConfig.comments.allowGif`) and a stored Giphy key, which the widget's
 * `comments.allowGif` needs both. The key is written encrypted, as the settings screen stores it, without touching
 * the other modules.
 *
 * @param {boolean} enabled Whether the site offers GIFs.
 */
function setGifs( enabled ) {
	wp( [
		'eval',
		`$tree = json_decode( (string) get_option( '${ SETTINGS }', '{}' ), true );
		$tree = is_array( $tree ) ? $tree : array();
		$cipher = new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher( new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() );
		$tree['giphy'] = ${ enabled ? "array( 'apiKeyCipher' => $cipher->encrypt( 'e2e-giphy-key' ), 'searchUrl' => '', 'trendingUrl' => '' )" : "array( 'searchUrl' => '', 'trendingUrl' => '' )" };
		update_option( '${ SETTINGS }', wp_json_encode( $tree ) );
		$post = json_decode( (string) get_option( '${ POST_CONFIG }', '{}' ), true );
		$post = is_array( $post ) ? $post : array();
		$post['comments'] = array( 'allowGif' => ${ enabled ? 'true' : 'false' } );
		update_option( '${ POST_CONFIG }', wp_json_encode( $post ) );`,
	] );
}

/**
 * Turns following on or off in the stored site settings, as the settings screen's switch does.
 *
 * @param {boolean} enabled Whether members can follow each other.
 */
function setFollowing( enabled ) {
	wp( [
		'eval',
		`$tree = json_decode( (string) get_option( '${ SETTINGS }', '{}' ), true );
		$tree = is_array( $tree ) ? $tree : array();
		$tree['followers'] = array( 'enabled' => ${ enabled ? 'true' : 'false' } );
		update_option( '${ SETTINGS }', wp_json_encode( $tree ) );`,
	] );
}

test.describe.configure( { mode: 'serial' } );

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} The member who comments. */
let author;
/** @type {import('./lib/browser.mjs').Visitor} A member who reads the comment. */
let reader;
/** @type {Object} The GIF comment. */
let gifComment;
/** @type {string} The WordPress profile screen. */
let profileUrl;

test.describe( 'widget feature switches', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		try {
			savedSettings = wp( [ 'option', 'get', SETTINGS ] );
		} catch {
			savedSettings = null;
		}
		try {
			savedPostConfig = wp( [ 'option', 'get', POST_CONFIG ] );
		} catch {
			savedPostConfig = null;
		}
		setFollowing( false );
		setGifs( true );
		const stamp = Date.now();
		post = newPost( `Quelora e2e feature switches ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		profileUrl = wp( [ 'eval', "echo admin_url( 'profile.php' );" ] );
		author = await newMember( browser, `quelora-e2e-fa-${ stamp }` );
		reader = await newMember( browser, `quelora-e2e-fr-${ stamp }` );
		for ( const visitor of [ author, reader ] ) {
			visitor.post = { id: post.id, url: post.url };
			await visitor.context.route( GIPHY_MEDIA, ( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'image/gif',
					body: PIXEL,
				} )
			);
			await visitor.context.addInitScript( () => {
				if (
					! ( 'SpeechRecognition' in window ) &&
					! ( 'webkitSpeechRecognition' in window )
				) {
					window.webkitSpeechRecognition = function () {};
				}
			} );
		}
		gifComment = await comment(
			author,
			post.entity,
			`${ GIF_TEXT } ![GIF](giphy|${ GIF_ID })`
		);
	} );

	test.afterEach( () => {
		for ( const visitor of [ author, reader ] ) {
			expect(
				visitor
					.foreignRequests()
					.filter( ( url ) => ! GIPHY_MEDIA.test( url ) ),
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
		if ( savedPostConfig === null ) {
			wp( [ 'option', 'delete', POST_CONFIG ] );
		} else {
			wp( [ 'option', 'update', POST_CONFIG, savedPostConfig ] );
		}
		await removeMember( author );
		await removeMember( reader );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	/**
	 * Opens the post's comments in a new page view and an entry of the profile menu.
	 *
	 * @param {import('./lib/browser.mjs').Visitor} visitor The member.
	 * @param {string}                              action  The entry's `data-action`.
	 * @return {Promise<import('@playwright/test').Locator>} The menu.
	 */
	async function openMenuEntry( visitor, action ) {
		await visitor.page.goto( visitor.post.url );
		await visitor.openPost();
		await visitor.openThread();
		await visitor.page
			.locator( '#ql-comment-bar .profile-settings' )
			.click();
		const menu = visitor.page.locator( '.ql-profile-dropup' );
		await menu
			.locator( `.ql-profile-dropup__item[data-action="${ action }"]` )
			.click();
		return menu;
	}

	test( 'following off: the comment box has no microphone and another member’s profile no Follow button', async () => {
		await reader.openPost();
		await reader.openThread();
		await expect( reader.comment( gifComment._id ) ).toBeVisible();

		// The page offers the Web Speech API, so the widget would add the microphone but for the switch.
		expect(
			await reader.page.evaluate(
				() =>
					'SpeechRecognition' in window ||
					'webkitSpeechRecognition' in window
			)
		).toBe( true );
		await expect( reader.page.locator( '#ql-input' ) ).toBeVisible();
		await expect( reader.page.locator( '.ql-voice-button' ) ).toHaveCount(
			0
		);

		await reader
			.comment( gifComment._id )
			.locator( '.ql-avatar' )
			.first()
			.click();
		const member = reader.page.locator( '#ql-member-profile-container' );
		await expect( member.locator( '.ql-profile__name' ) ).toBeVisible();
		// The widget draws an empty placeholder where the Follow button would be.
		await expect(
			member.locator( '.ql-profile__actions .follow-placeholder' )
		).toHaveCount( 1 );
		await expect( member.locator( '.follow-button' ) ).toHaveCount( 0 );
		await expect(
			member.locator(
				'.ql-profile__dropdown-item[data-tab="follower"], .ql-profile__dropdown-item[data-tab="followed"]'
			)
		).toHaveCount( 0 );
	} );

	test( 'following off: the menu has no "Pending requests" or "Search accounts" and the settings no follower, push, new-post or session switch', async () => {
		const menu = await openMenuEntry( author, 'settings' );
		await expect(
			menu.locator(
				'.ql-profile-dropup__item[data-action="view-profile"]'
			)
		).toHaveCount( 1 );
		await expect(
			menu.locator(
				'.ql-profile-dropup__item[data-action="follow-request"]'
			)
		).toHaveCount( 0 );
		// "Search accounts" exists to find people to follow: the widget leaves it out with followers off.
		await expect(
			menu.locator( '.ql-profile-dropup__item[data-action="followers"]' )
		).toHaveCount( 0 );
		// Nothing else takes their place: the menu holds exactly these entries.
		expect(
			await menu
				.locator( '.ql-profile-dropup__item' )
				.evaluateAll( ( items ) =>
					items.map( ( item ) => item.dataset.action )
				)
		).toEqual( [ 'view-profile', 'settings', 'activity', 'logout' ] );

		const settings = author.page.locator( '#ql-community-settings' );
		await expect( settings ).toBeVisible();
		/**
		 * The option holding a switch. The widget hides an option whose feature is off with `display: none`; options of
		 * a closed accordion keep their own display, so the check does not depend on which section is open.
		 *
		 * @param {string} key The switch's `data-setting-key`.
		 * @return {import('@playwright/test').Locator} The option.
		 */
		const option = ( key ) =>
			settings.locator(
				`.ql-settings__option:has(> .ql-switch [data-setting-key="${ key }"])`
			);
		for ( const key of [ 'notifications.web', 'notifications.email' ] ) {
			await expect( option( key ), key ).toHaveCount( 1 );
			await expect( option( key ), key ).not.toHaveCSS(
				'display',
				'none'
			);
		}
		for ( const key of [
			'session.rememberSession',
			'followerApproval',
			'notifications.types.newFollowers',
			'notifications.types.newPosts',
			'notifications.push',
		] ) {
			await expect( option( key ), key ).toHaveCount( 1 );
			await expect( option( key ), key ).toHaveCSS( 'display', 'none' );
		}
		await expect(
			settings.locator( '.ql-settings__btn[data-value="followers"]' )
		).toHaveCSS( 'display', 'none' );
		await expect(
			settings.locator( '.ql-settings__btn[data-value="everyone"]' )
		).not.toHaveCSS( 'display', 'none' );
	} );

	test( 'following off: the own profile has no Followers or Following tab and shows a GIF comment as an image', async () => {
		await openMenuEntry( author, 'view-profile' );
		const profile = author.page.locator( '#ql-profile' );
		await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();

		await expect(
			profile.locator( '.ql-profile__dropdown-item[data-tab="blocked"]' )
		).toHaveCount( 1 );
		await expect(
			profile.locator(
				'.ql-profile__dropdown-item[data-tab="follower"], .ql-profile__dropdown-item[data-tab="followed"]'
			)
		).toHaveCount( 0 );
		await expect(
			profile.locator(
				'.ql-profile__content.follower, .ql-profile__content.followed'
			)
		).toHaveCount( 0 );

		// The Comments tab is the one open.
		const item = profile
			.locator( '.ql-profile__content.comments .ql-profile__list li' )
			.filter( { hasText: GIF_TEXT } );
		await expect( item ).toHaveCount( 1 );
		const image = item.locator( `img[src="${ GIF_URL }"]` );
		await expect( image ).toBeVisible();
		await expect
			.poll( () =>
				image.evaluate( ( element ) =>
					element.complete ? element.naturalWidth : 0
				)
			)
			.toBeGreaterThan( 0 );
		await expect( item ).not.toContainText( '![GIF]' );
		await expect( item ).not.toContainText( 'giphy|' );
	} );

	test( 'the profile form links to the WordPress profile screen instead of changing the password', async () => {
		await openMenuEntry( author, 'view-profile' );
		const profile = author.page.locator( '#ql-profile' );
		await profile.locator( '#ql-profile-edit-trigger' ).click();

		// The form opens in the widget's dialog, which its title names.
		const dialog = author.page.getByRole( 'dialog' );
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toHaveAccessibleName( /\S/ );
		await expect( dialog.locator( '#edit-name' ) ).toBeVisible();
		await expect(
			author.page.locator( '#ql-toggle-password-btn' )
		).toHaveCount( 0 );
		const link = dialog.locator( 'a.ql-profile-external-link' );
		await expect( link ).toBeVisible();
		await expect( link ).toHaveAttribute( 'href', profileUrl );
		await expect( link ).not.toContainText( '{{' );

		// The screen it links to is where the member changes the password.
		const screen = await author.context.newPage();
		await screen.goto( profileUrl );
		await expect( screen.locator( '#your-profile' ) ).toBeVisible();
		await screen.close();
	} );

	test( 'following on: another member’s profile has a Follow button, the own profile its tabs and the menu its entries', async () => {
		setFollowing( true );

		await reader.page.goto( reader.post.url );
		await reader.openPost();
		await reader.openThread();
		await reader
			.comment( gifComment._id )
			.locator( '.ql-avatar' )
			.first()
			.click();
		const member = reader.page.locator( '#ql-member-profile-container' );
		await expect( member.locator( '.ql-profile__name' ) ).toBeVisible();
		await expect( member.locator( '.follow-button' ) ).toBeVisible();
		await expect(
			member.locator( '.ql-profile__actions .follow-placeholder' )
		).toHaveCount( 0 );

		const menu = await openMenuEntry( author, 'settings' );
		expect(
			await menu
				.locator( '.ql-profile-dropup__item' )
				.evaluateAll( ( items ) =>
					items.map( ( item ) => item.dataset.action )
				)
		).toEqual( [
			'view-profile',
			'settings',
			'activity',
			'follow-request',
			'followers',
			'logout',
		] );
		const settings = author.page.locator( '#ql-community-settings' );
		await expect( settings ).toBeVisible();
		await expect(
			settings.locator(
				'.ql-settings__option:has(> .ql-switch [data-setting-key="followerApproval"])'
			)
		).not.toHaveCSS( 'display', 'none' );
		await expect(
			settings.locator( '.ql-settings__btn[data-value="followers"]' )
		).not.toHaveCSS( 'display', 'none' );

		await openMenuEntry( author, 'view-profile' );
		const profile = author.page.locator( '#ql-profile' );
		await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();
		for ( const tab of [ 'follower', 'followed', 'blocked' ] ) {
			await expect(
				profile.locator(
					`.ql-profile__dropdown-item[data-tab="${ tab }"]`
				),
				tab
			).toHaveCount( 1 );
		}
	} );

	test( 'GIFs off: a stored GIF shows as a label and the page asks Giphy for nothing', async () => {
		setGifs( false );
		const giphy = [];
		reader.page.on( 'request', ( request ) => {
			if ( /giphy\.com/.test( request.url() ) ) {
				giphy.push( request.url() );
			}
		} );

		await reader.page.goto( reader.post.url );
		await reader.openPost();
		await reader.openThread();
		const body = reader.commentBody( gifComment._id );
		await expect( body ).toContainText( GIF_TEXT );
		await expect( body.locator( '.ql-gif-off' ) ).toHaveText( '[GIF]' );
		await expect( body.locator( 'img[src*="giphy.com"]' ) ).toHaveCount(
			0
		);
		await expect( reader.page.locator( '.ql-gif-picker-btn' ) ).toHaveCount(
			0
		);
		expect( giphy ).toEqual( [] );

		// A new GIF is refused while GIFs are off.
		const refused = await asMember(
			reader,
			'POST',
			`comments/${ post.entity }/comment`,
			{ text: 'Again ![GIF](giphy|qlE2eOther)' }
		);
		expect( refused ).toEqual( {
			status: 403,
			body: { message: 'GIFs are not allowed for this post.' },
		} );
	} );
} );
