/**
 * A read-only Quelora Cloud tenant (bridge contract v1 §7 item 18, decision D154, specs/cloud-mode.md §1.5): the site
 * is in cloud mode on the mock cloud (tests/e2e/site/mu-plugin.php), and the account's plan then ends
 * (`quelora_e2e_cloud_read_only`). The cloud keeps serving everything and refuses only new comments and replies.
 *
 * - Test connection learns it from whoami. The screens that read Quelora Cloud keep working, and their answers do not
 *   clear it: every screen of the plugin carries the shell's notice, which cannot be dismissed (no notice outside the
 *   plugin's screens, decision D101).
 * - The Cloud tab shows the account as "No plan: read-only", what readers can still do, and the way out: buy a plan
 *   in the cloud dashboard, or export and return to local mode.
 * - A reader's widget, whose stats say `comment_status: "closed"`, shows the closed state and no composer. On a page
 *   loaded before the change, the refusal of a new comment (`403 tenant_read_only`) switches the thread to the same
 *   closed state, without an error and without sending it again (widget PR #58).
 *
 * It switches the whole site, so it runs with the tests of the site's shared state, alone (GLOBAL_STATE).
 */
import { test, expect } from '@playwright/test';
import { logIn, openScreen } from './lib/admin.mjs';
import { API_PATH, Visitor } from './lib/browser.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** The mock cloud's public API and dashboard (tests/unit/Doubles/MockCloud.php). */
const CLOUD_API = 'https://cloud-api.example.test';
const CLOUD_DASHBOARD = 'https://cloud-dashboard.example.test';

/** The public API's refusal of a new comment or reply for a read-only tenant (bridge contract v1 §7 item 18). */
const READ_ONLY = {
	success: false,
	code: 'tenant_read_only',
	message: 'This site does not accept new comments',
};

/**
 * Runs the end-to-end site's cloud helper.
 *
 * @param {...string} args The action and its arguments.
 * @return {string} The last line it printed.
 */
function cloud( ...args ) {
	return wp( [ 'eval-file', 'tests/e2e/site/cloud.php', ...args ] )
		.split( '\n' )
		.pop();
}

/**
 * The cloud's `/config` for the site: the shape of the cloud's `getClientWidgetConfig` (tests/e2e/cloud-mode.spec.mjs).
 *
 * @param {string} origin The site's origin.
 * @return {Object} The body.
 */
function cloudConfig( origin ) {
	return {
		login: {
			queloraSession: false,
			providers: [],
			baseUrl: '',
			loginUrl: `${ origin }/wp-login.php`,
			logoutUrl: `${ origin }/wp-login.php?action=logout`,
			providerDetails: {},
		},
		captcha: { enabled: false, provider: '', siteKey: '' },
		geolocation: { enabled: false, provider: 'none', apiKey: '' },
		authWidget: {},
		language: {},
		entityConfig: {},
		features: {},
		audio: {},
		comments: { allowGif: false },
		vapid: { publicKey: null },
		nostr: { relays: [] },
		plugins: { ui: [], worker: [] },
	};
}

/**
 * One post of the public API's `/posts/stats`, in the plugin's shape (src/Api/Public/Posts/StatsController.php).
 *
 * @param {string} entity The post's entity.
 * @param {string} status `open` or `closed`.
 * @return {Object} The item.
 */
function stat( entity, status ) {
	return {
		entity,
		likesCount: 0,
		sharesCount: 0,
		commentsCount: 0,
		viewsCount: 0,
		authorLiked: false,
		authorBookmarked: false,
		config: {
			hasActiveSurvey: false,
			ads: { hasInFeed: false, hasOverlays: false },
			visibility: 'public',
			comment_status: status,
			interaction: {
				allow_comments: true,
				allow_likes: true,
				allow_shares: true,
				allow_replies: true,
				allow_view_comments: true,
				allow_bookmarks: true,
				allow_quotes: true,
			},
			limits: { comment_text: 200, reply_text: 200 },
			editing: {
				allow_edits: true,
				edit_time_limit: 5,
				allow_delete: true,
			},
			language: { post_language: 'en', auto_translate: false },
			liveMode: { isLiveActive: false },
		},
	};
}

/**
 * Answers the reader's public API as the cloud does for a read-only tenant: everything is served, the stats say
 * `status`, and a new comment or reply is refused.
 *
 * @param {Visitor}          visitor The reader.
 * @param {{status: string}} state   The `comment_status` the stats answer, which the test changes.
 * @param {Object}           profile The member's own profile (`/profile/get`), as the site served it in local mode.
 * @return {Promise<Array<string>>} The comments the reader's browser tried to create (method and path).
 */
async function readOnlyCloud( visitor, state, profile ) {
	const creates = [];
	await visitor.context.route( `${ CLOUD_API }/**`, ( route ) => {
		const request = route.request();
		const url = new URL( request.url() );
		const path = url.pathname;
		if ( path === '/config' ) {
			return route.fulfill( { json: cloudConfig( visitor.origin ) } );
		}
		if ( path === '/posts/stats' ) {
			const entities = JSON.parse(
				url.searchParams.get( 'entities' ) || '[]'
			);
			return route.fulfill( {
				json: {
					posts: entities.map( ( entity ) =>
						stat( entity, state.status )
					),
					status: 'ok',
				},
			} );
		}
		if ( path === '/profile/get' ) {
			return route.fulfill( { json: profile } );
		}
		const thread = path.match( /^\/posts\/([^/]+)\/thread$/ );
		if ( thread ) {
			return route.fulfill( {
				json: {
					entity: thread[ 1 ],
					likes: 0,
					shares: 0,
					comments: {
						total: 0,
						hasMore: false,
						list: [],
						lastCommentId: null,
					},
				},
			} );
		}
		if (
			request.method() === 'POST' &&
			/^\/comments\/[^/]+\/comment(\/[^/]+\/reply)?$/.test( path )
		) {
			creates.push( `POST ${ path }` );
			return route.fulfill( { status: 403, json: READ_ONLY } );
		}
		return route.fulfill( {
			status: 404,
			json: { success: false, message: 'Not served in this test.' },
		} );
	} );
	return creates;
}

/**
 * Expects the drawer's thread in its closed state: the "comments are closed" line, no composer.
 *
 * @param {Visitor} visitor The reader.
 */
async function expectClosed( visitor ) {
	await expect(
		visitor.page.locator( '#ql-comments .ql-comment-disabled' )
	).toBeVisible();
	await expect(
		visitor.page.locator( '#ql-comments .ql-comment-bar' )
	).toBeHidden();
	await expect( visitor.page.locator( '#ql-input' ) ).toBeHidden();
}

test(
	'a read-only tenant: the Cloud tab says so, nothing stops, and the widget shows the closed state',
	GLOBAL_STATE,
	async ( { page, browser } ) => {
		test.setTimeout( 3 * 60 * 1000 );
		const { users } = site();
		wp( [ 'option', 'update', 'quelora_e2e_cloud', '1' ] );
		const reader = await Visitor.create( browser, 'a' );
		try {
			// The member signs in while the site is local; the mock cloud then serves the profile the site served.
			const ownProfile = reader.page.waitForResponse(
				( response ) =>
					response.request().method() === 'GET' &&
					response.url().includes( API_PATH + 'profile/get' )
			);
			await reader.logIn();
			await reader.openPost();
			const profile = await ( await ownProfile ).json();

			cloud( 'connect', users.admin.login );
			expect( cloud( 'mode', 'cloud' ) ).toBe( 'Mode: cloud' );
			wp( [ 'option', 'update', 'quelora_e2e_cloud_read_only', '1' ] );

			// Test connection learns it from whoami, and the test passes: the key is fine.
			await logIn( page, 'admin' );
			await openScreen(
				page,
				'&tab=cloud&section=connection',
				'qlc-cloud-test'
			);
			await page.getByTestId( 'qlc-cloud-test' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-test-result' )
			).toBeVisible();

			// A screen that reads Quelora Cloud still works: no refusal. Its answers do not clear the status, which the
			// next screen's notice shows.
			await openScreen( page, '&tab=posts' );
			await expect(
				page.getByTestId( 'qlc-notice-cloud-read-only' )
			).toBeVisible();
			await expect(
				page.getByText(
					/Quelora Cloud (is not available|account is suspended)/
				)
			).toHaveCount( 0 );

			// Every screen of the plugin carries the notice, without a close button, with the way to the Cloud tab.
			await openScreen( page, '', 'qlc-dashboard' );
			const notice = page.getByTestId( 'qlc-notice-cloud-read-only' );
			await expect( notice ).toContainText(
				'Your Quelora Cloud account has no plan: it is read-only.'
			);
			await expect( notice.getByRole( 'button' ) ).toHaveCount( 0 );
			await notice.getByRole( 'link' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-tenant' )
			).toContainText( 'No plan: read-only' );
			const state = page.getByTestId( 'qlc-cloud-read-only' );
			await expect( state ).toContainText(
				'Visitors can read and react, but no new comments or replies are accepted until a plan is bought.'
			);
			await expect(
				page.getByTestId( 'qlc-cloud-read-only-buy' )
			).toHaveAttribute( 'href', CLOUD_DASHBOARD );
			await expect(
				page.getByTestId( 'qlc-cloud-read-only-buy' )
			).toHaveAttribute( 'target', '_blank' );
			await expect(
				page.getByTestId( 'qlc-cloud-read-only-way-back' )
			).toBeVisible();
			// Nothing waits: the sync is not paused, unlike a refused key or a suspension.
			await expect( page.getByTestId( 'qlc-cloud-paused' ) ).toHaveCount(
				0
			);
			await expect(
				page.getByTestId( 'qlc-cloud-suspended' )
			).toHaveCount( 0 );

			// A reader: the stats say the post is closed, so the thread has no composer.
			const cloudState = { status: 'closed' };
			const creates = await readOnlyCloud( reader, cloudState, profile );
			await reader.page.reload();
			await reader.openPost();
			await reader
				.bar()
				.locator( '[data-interaction-type="comment"]' )
				.click();
			await expect(
				reader.page.locator( '#ql-comments.active' )
			).toBeVisible();
			await expectClosed( reader );

			// A page loaded before the change: the post is open, and the new comment meets the refusal.
			cloudState.status = 'open';
			await reader.page.reload();
			await reader.openPost();
			await reader
				.bar()
				.locator( '[data-interaction-type="comment"]' )
				.click();
			await expect( reader.page.locator( '#ql-input' ) ).toBeVisible();
			await reader.page.locator( '#ql-input' ).click();
			await reader.page.keyboard.type( 'Sent while the plan had ended' );
			await reader.page.locator( '#ql-send' ).click();
			await expectClosed( reader );
			await expect(
				reader.page.locator( '.comment-error-message' )
			).toHaveCount( 0 );
			await expect(
				reader.page.getByText( READ_ONLY.message )
			).toHaveCount( 0 );
			await expect(
				reader.page.locator(
					'.ql-community-threads .ql-loading-message'
				)
			).toHaveCount( 0 );
			// Sent once, never again.
			await reader.page.waitForTimeout( 2000 );
			expect( creates ).toHaveLength( 1 );
		} finally {
			await reader.context.close();
			wp( [ 'option', 'delete', 'quelora_e2e_cloud_read_only' ] );
			cloud( 'disconnect', users.admin.login );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud' ] );
		}
	}
);
