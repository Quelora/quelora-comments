/**
 * A suspended Quelora Cloud tenant (bridge contract v1, decision D150, specs/cloud-mode.md §1.4): the site is in cloud
 * mode on the mock cloud (tests/e2e/site/mu-plugin.php), whose plan reports modules and limits, and the cloud then
 * suspends the tenant (`quelora_e2e_cloud_suspended`).
 *
 * - A screen that reads Quelora Cloud says why it cannot load, and from then on every screen of the plugin carries
 *   the shell's notice (no notice outside the plugin's screens, decision D101).
 * - The Cloud tab shows the account as suspended, the way out (pay, or export and return to local mode) and the
 *   plan's modules and limits, read-only.
 * - A reader's widget, whose public API answers `403 tenant_suspended`, shows one neutral message in place of the
 *   post's interaction bar (widget PR #53; in an open thread it replaces the thread, PR #52), without the composer
 *   or an error toast, and stops asking the API.
 *
 * It switches the whole site, so it runs with the tests of the site's shared state, alone (GLOBAL_STATE).
 */
import { test, expect } from '@playwright/test';
import { logIn, openScreen } from './lib/admin.mjs';
import { Visitor } from './lib/browser.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** The mock cloud's public API (tests/unit/Doubles/MockCloud.php). */
const CLOUD_API = 'https://cloud-api.example.test';

/** What the mock's integration config reports of the plan (`capabilities.modules` and `capabilities.limits`). */
const PLAN = {
	modules: [ 'surveys', 'advertising' ],
	limits: { comments_monthly: 50000, sites_max: 3 },
};

/** The public API's refusal for a suspended tenant (bridge contract v1 §6). */
const SUSPENDED = {
	success: false,
	code: 'tenant_suspended',
	message: 'Tenant suspended.',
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

test(
	'a suspended tenant: the Cloud tab says so and the widget shows one neutral message',
	GLOBAL_STATE,
	async ( { page, browser } ) => {
		test.setTimeout( 3 * 60 * 1000 );
		const { users } = site();
		wp( [ 'option', 'update', 'quelora_e2e_cloud', '1' ] );
		wp( [
			'option',
			'update',
			'quelora_e2e_cloud_plan',
			JSON.stringify( PLAN ),
		] );
		const reader = await Visitor.create( browser );
		try {
			cloud( 'connect', users.admin.login );
			expect( cloud( 'mode', 'cloud' ) ).toBe( 'Mode: cloud' );
			wp( [ 'option', 'update', 'quelora_e2e_cloud_suspended', '1' ] );

			// The first screen that reads Quelora Cloud meets the refusal and says why.
			await logIn( page, 'admin' );
			await openScreen( page, '&tab=posts' );
			await expect(
				page.getByText( /export your data and return to local mode/ )
			).toBeVisible();

			// From then on every screen of the plugin carries the notice, with the way to the Cloud tab.
			await openScreen( page, '', 'qlc-dashboard' );
			const notice = page.getByTestId( 'qlc-notice-cloud-suspended' );
			await expect( notice ).toContainText(
				'Your Quelora Cloud account is suspended.'
			);
			await notice.getByRole( 'link' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-status' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-cloud-tenant' )
			).toContainText( 'Suspended' );
			await expect(
				page.getByTestId( 'qlc-cloud-suspended' )
			).toContainText( 'export your data and return to local mode' );

			// The plan, read-only, as the cloud reports it.
			const plan = page.getByTestId( 'qlc-cloud-plan-details' );
			await expect( plan ).toContainText( 'Surveys' );
			await expect(
				plan.locator( '[data-limit="comments_monthly"]' )
			).toContainText( 'Comments per month' );
			await expect(
				plan.locator( '[data-limit="sites_max"]' )
			).toHaveCount( 1 );

			// A reader: the public API refuses everything.
			const cloudRequests = [];
			await reader.context.route( `${ CLOUD_API }/**`, ( route ) => {
				cloudRequests.push( new URL( route.request().url() ).pathname );
				return route.fulfill( { status: 403, json: SUSPENDED } );
			} );
			// The page never gets the post's counts: the bar becomes the message, with no button to open the thread.
			await reader.openPost();
			const message = reader.bar().locator( '.ql-tenant-suspended' );
			await expect( message ).toHaveText(
				'Comments are temporarily unavailable.'
			);
			await expect( message ).toHaveAttribute( 'role', 'status' );
			await expect( message ).toBeVisible();
			await expect(
				reader.bar().locator( '[data-interaction-type]' )
			).toHaveCount( 0 );
			await expect( reader.page.locator( '#ql-input' ) ).toBeHidden();
			await expect(
				reader.page.locator( '.ql-toast, .comment-error-message' )
			).toHaveCount( 0 );

			// No retry storm: once the message shows, the widget asks the API nothing more.
			const asked = cloudRequests.length;
			expect( asked, 'The widget met the refusal.' ).toBeGreaterThan( 0 );
			await reader.page.waitForTimeout( 3000 );
			expect( cloudRequests ).toHaveLength( asked );
			await expect(
				reader.page.locator( '.ql-tenant-suspended' )
			).toHaveCount( 1 );
		} finally {
			await reader.context.close();
			wp( [ 'option', 'delete', 'quelora_e2e_cloud_suspended' ] );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud_plan' ] );
			cloud( 'disconnect', users.admin.login );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud' ] );
		}
	}
);
