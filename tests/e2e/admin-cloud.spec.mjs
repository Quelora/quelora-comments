/**
 * The Quelora Cloud tab (task 5.9): from the Dashboard tab's line about Quelora Cloud and the tab's promotion card, an
 * administrator accepts Quelora Cloud's terms (Connect waits for them, decision D149) and moves the site to the mock
 * cloud (tests/e2e/site/mu-plugin.php) through the guided flow alone, with a reload in the middle of it and of the
 * export, uploads the package to it (decision D158) and acknowledges what it did not import, and comes back to local
 * mode from the account card by bringing back from it the package Quelora Cloud would export. The notices of the app shell are dismissed per user and stay dismissed.
 *
 * It switches the whole site, so it runs with the tests of the site's shared state, alone (GLOBAL_STATE).
 */
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test, expect } from '@playwright/test';
import { APP_PATH, logIn, openScreen, record, ROOT } from './lib/admin.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/** The plugin's folder, which WP-CLI runs in (lib/site.mjs). */
const PLUGIN = fileURLToPath( new URL( '../../', import.meta.url ) );

/** The mock cloud's public API (tests/unit/Doubles/MockCloud.php). */
const CLOUD_API = 'https://cloud-api.example.test';

/**
 * The newest releases of the changelog of readme.txt, so that the test needs no change in each release.
 *
 * @param {number} count How many.
 * @return {{version: string, opening: string}[]} Each release with the first words of its first item.
 */
function newestReleases( count ) {
	const changelog = readFileSync( `${ PLUGIN }readme.txt`, 'utf8' ).split(
		'== Changelog =='
	)[ 1 ];
	return [ ...changelog.matchAll( /^= ([\d.]+) =\n\* ([\w' ]+)/gm ) ]
		.slice( 0, count )
		.map( ( [ , version, opening ] ) => ( {
			version,
			opening: opening.trim(),
		} ) );
}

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
 * Runs the site's job queue once, as WP-Cron would.
 */
function runJobs() {
	wp( [ 'cron', 'event', 'run', 'quelora_comments_run_jobs' ] );
}

/**
 * Holds WP-Cron's spawn lock, as a spawn that is still running does, for its 60 seconds (WP_CRON_LOCK_TIMEOUT) or
 * until releaseCronSpawn(). WordPress 6.9 and later spawn WP-Cron at the end of a request, so the request that
 * queues the export would otherwise start the queue and finish the export before the page shows its progress.
 * runJobs() is not held: WP-CLI runs the event itself.
 */
function holdCronSpawn() {
	wp( [
		'eval',
		'set_transient( "doing_cron", sprintf( "%.22F", microtime( true ) ) );',
	] );
}

/**
 * Lets WP-Cron spawn again.
 */
function releaseCronSpawn() {
	wp( [ 'transient', 'delete', 'doing_cron' ] );
}

/**
 * Runs the job queue until the test id shows, as the tab's progress poll reads it.
 *
 * @param {import('@playwright/test').Page} page   The page.
 * @param {string}                          testId What shows once the jobs are done.
 */
async function runJobsUntil( page, testId ) {
	await expect
		.poll(
			async () => {
				runJobs();
				return page.getByTestId( testId ).isVisible();
			},
			{ timeout: 60 * 1000, intervals: [ 1000, 2000, 3000 ] }
		)
		.toBe( true );
}

/**
 * Checks every warning the list asks to acknowledge.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function acknowledgeAll( page ) {
	const boxes = page.locator( `${ ROOT } [data-testid^="qlc-cloud-ack-"]` );
	for ( const box of await boxes.all() ) {
		await box.check();
	}
}

/**
 * The step the guided move is at.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {import('@playwright/test').Locator} The flow.
 */
const flow = ( page ) => page.getByTestId( 'qlc-cloud-flow' );

/**
 * Forgets what the administrator dismissed or saw in the notice slot.
 *
 * @param {number} userId The user.
 */
function forgetNotices( userId ) {
	wp( [
		'eval',
		`delete_user_option( ${ Number(
			userId
		) }, 'quelora_comments_notices' );`,
	] );
}

/**
 * The answer of an open availability switch, kept as if an administrator had pressed "Check availability": what the
 * site's setup leaves (tests/e2e/site/setup.php), put back by the tests that forget it.
 */
const KEEP_OPEN =
	"set_transient( 'quelora_comments_cloud_availability', [ 'available' => true, 'signUpUrl' => null, 'checkedAt' => time(), 'failed' => false ], DAY_IN_SECONDS );";

/**
 * Whether an answer of the availability switch is kept.
 *
 * @return {string} `yes` or `no`.
 */
function answerKept() {
	return wp( [
		'eval',
		"echo false === get_transient( 'quelora_comments_cloud_availability' ) ? 'no' : 'yes';",
	] );
}

test(
	'the Cloud tab asks whether Quelora Cloud takes new sites only on the button; closed, nothing promotes or connects it (D165)',
	GLOBAL_STATE,
	async ( { page } ) => {
		const { users } = site();
		forgetNotices( users.admin.id );
		wp( [ 'option', 'update', 'quelora_e2e_cloud_closed', '1' ] );
		wp( [ 'transient', 'delete', 'quelora_comments_cloud_availability' ] );
		try {
			await logIn( page, 'admin' );
			// Before anyone asked, the Dashboard tab does not promote the cloud, nor ask the switch.
			await openScreen( page, '', 'qlc-dashboard' );
			await expect(
				page.getByTestId( 'qlc-notice-cloud-promotion' )
			).toHaveCount( 0 );
			expect( answerKept() ).toBe( 'no' );

			// Opening the tab reads nothing: it says what the check contacts and waits for the button, in the
			// overview and in place of the connection and the move.
			await openScreen( page, '&tab=cloud', 'qlc-cloud-availability' );
			await expect(
				page.getByTestId( 'qlc-cloud-availability' )
			).toContainText( 'comments.quelora.org' );
			await expect(
				page.getByTestId( 'qlc-cloud-unavailable' )
			).toHaveCount( 0 );
			await expect(
				page.getByTestId( 'qlc-cloud-promotion-move' )
			).toHaveCount( 0 );
			for ( const section of [ 'connection', 'move' ] ) {
				await openScreen(
					page,
					`&tab=cloud&section=${ section }`,
					'qlc-cloud-availability'
				);
				await expect(
					page.getByTestId( 'qlc-cloud-connect-form' )
				).toHaveCount( 0 );
				await expect(
					page.getByTestId( 'qlc-cloud-terms' )
				).toHaveCount( 0 );
			}
			expect( answerKept() ).toBe( 'no' );

			// The button asks; the switch answers closed.
			await openScreen( page, '&tab=cloud', 'qlc-cloud-availability' );
			await page.getByTestId( 'qlc-cloud-availability-check' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-unavailable' )
			).toContainText( 'Quelora Cloud is not available yet' );
			await expect(
				page.getByTestId( 'qlc-cloud-availability' )
			).toHaveCount( 0 );
			expect( answerKept() ).toBe( 'yes' );
			await expect(
				page.getByTestId( 'qlc-cloud-promotion' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-cloud-promotion-move' )
			).toHaveCount( 0 );
			for ( const section of [ 'connection', 'move' ] ) {
				await openScreen(
					page,
					`&tab=cloud&section=${ section }`,
					'qlc-cloud-unavailable'
				);
				await expect(
					page.getByTestId( 'qlc-cloud-connect-form' )
				).toHaveCount( 0 );
				await expect(
					page.getByTestId( 'qlc-cloud-terms' )
				).toHaveCount( 0 );
			}
			await openScreen( page, '', 'qlc-dashboard' );
			await expect(
				page.getByTestId( 'qlc-notice-cloud-promotion' )
			).toHaveCount( 0 );

			// Opened: once the kept answer is gone and an administrator asks again, the tab offers the cloud, and
			// the Dashboard tab follows.
			wp( [ 'option', 'delete', 'quelora_e2e_cloud_closed' ] );
			wp( [
				'transient',
				'delete',
				'quelora_comments_cloud_availability',
			] );
			await openScreen( page, '&tab=cloud', 'qlc-cloud-availability' );
			await page.getByTestId( 'qlc-cloud-availability-check' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-promotion-move' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-cloud-unavailable' )
			).toHaveCount( 0 );
			await openScreen( page, '', 'qlc-dashboard' );
			await expect(
				page.getByTestId( 'qlc-notice-cloud-promotion' )
			).toBeVisible();
		} finally {
			wp( [ 'option', 'delete', 'quelora_e2e_cloud_closed' ] );
			wp( [ 'eval', KEEP_OPEN ] );
			forgetNotices( users.admin.id );
		}
	}
);

test(
	'an administrator moves to Quelora Cloud through the guided flow and comes back',
	GLOBAL_STATE,
	async ( { page }, testInfo ) => {
		test.setTimeout( 4 * 60 * 1000 );
		const { users, post } = site();
		forgetNotices( users.admin.id );
		wp( [ 'option', 'update', 'quelora_e2e_cloud', '1' ] );
		// As if an administrator had asked and Quelora Cloud takes new sites: the Dashboard line waits for it (D165).
		wp( [ 'eval', KEEP_OPEN ] );
		expect( cloud( 'terms', 'forget', users.admin.login ) ).toBe( 'false' );
		const recorded = record( page );
		try {
			await logIn( page, 'admin' );

			// The Dashboard tab's one line about Quelora Cloud, then the tab's promotion card.
			await openScreen( page, '', 'qlc-dashboard' );
			const line = page.getByTestId( 'qlc-notice-cloud-promotion' );
			await expect( line ).toBeVisible();
			await page
				.getByTestId( 'qlc-notice-cloud-promotion-learn' )
				.click();
			const promotion = page.getByTestId( 'qlc-cloud-promotion' );
			await expect( promotion ).toBeVisible();
			await expect( page.getByTestId( 'qlc-cloud-mode' ) ).toContainText(
				'Local'
			);
			await expect(
				page.getByTestId( 'qlc-cloud-emails' )
			).toContainText( 'Sent by this site' );
			const outside = await promotion
				.locator( 'a[href]' )
				.evaluateAll( ( links ) =>
					links
						.map( ( link ) => new URL( link.href ) )
						.filter(
							( url ) => url.origin !== window.location.origin
						)
						.map( ( url ) => url.href )
				);
			for ( const href of outside ) {
				expect( href, 'No tracking parameter.' ).not.toMatch( /[?#]/ );
			}

			// The guided move: an account, the connection and its test.
			await page.getByTestId( 'qlc-cloud-promotion-move' ).click();
			await expect( flow( page ) ).toHaveAttribute(
				'data-step',
				'account'
			);
			await page.getByTestId( 'qlc-cloud-account-ready' ).click();
			await expect( flow( page ) ).toHaveAttribute(
				'data-step',
				'connect'
			);
			await page
				.getByTestId( 'qlc-cloud-connection-string' )
				.fill( cloud( 'connection-string' ) );

			// The terms first: an unchecked box, both documents in a new tab, Connect disabled until it is checked.
			const terms = page.getByTestId( 'qlc-cloud-terms' );
			const accept = page.getByTestId( 'qlc-cloud-terms-accept' );
			await expect( terms ).toHaveAttribute( 'data-current', 'false' );
			await expect(
				page.getByTestId( 'qlc-cloud-terms-summary' )
			).toBeVisible();
			await expect( accept ).not.toBeChecked();
			await expect(
				page.getByTestId( 'qlc-cloud-terms-link' )
			).toHaveAttribute( 'href', 'https://quelora.org/comments/terms' );
			await expect(
				page.getByTestId( 'qlc-cloud-privacy-link' )
			).toHaveAttribute( 'href', 'https://quelora.org/comments/privacy' );
			for ( const link of [
				'qlc-cloud-terms-link',
				'qlc-cloud-privacy-link',
			] ) {
				await expect( page.getByTestId( link ) ).toHaveAttribute(
					'target',
					'_blank'
				);
			}
			await expect(
				page.getByTestId( 'qlc-cloud-connect' )
			).toBeDisabled();
			await accept.click();
			await expect( terms ).toHaveAttribute( 'data-current', 'true' );
			await expect( accept ).toBeChecked();
			await expect( accept ).toBeDisabled();
			await expect(
				page.getByTestId( 'qlc-cloud-terms-accepted' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-cloud-connect' )
			).toBeEnabled();
			await page.getByTestId( 'qlc-cloud-connect' ).click();
			await page.getByTestId( 'qlc-cloud-flow-test' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-test-result' )
			).toBeVisible();
			await expect( flow( page ) ).toHaveAttribute(
				'data-step',
				'checklist'
			);

			// A reload resumes where the move is.
			await openScreen(
				page,
				'&tab=cloud&section=move',
				'qlc-cloud-flow'
			);
			await expect( flow( page ) ).toHaveAttribute(
				'data-step',
				'checklist'
			);
			await expect(
				page.getByTestId( 'qlc-cloud-terms-accepted' )
			).toBeVisible();
			await acknowledgeAll( page );
			await page.getByTestId( 'qlc-cloud-start' ).click();
			await expect( flow( page ) ).toHaveAttribute(
				'data-step',
				'package'
			);

			// The export runs on the job queue, shows its progress and resumes after a reload.
			holdCronSpawn();
			await page.getByTestId( 'qlc-cloud-export' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-export-progress' )
			).toBeVisible();
			await page.reload();
			await expect(
				page.getByTestId( 'qlc-cloud-export-progress' )
			).toBeVisible();
			releaseCronSpawn();
			await runJobsUntil( page, 'qlc-cloud-package' );

			const sha256 = (
				await page.getByTestId( 'qlc-cloud-sha256' ).textContent()
			).trim();
			const downloading = page.waitForEvent( 'download' );
			await page.getByTestId( 'qlc-cloud-download' ).click();
			const exported = testInfo.outputPath( 'site-export.zip' );
			await ( await downloading ).saveAs( exported );
			expect(
				createHash( 'sha256' )
					.update( readFileSync( exported ) )
					.digest( 'hex' )
			).toBe( sha256 );

			// The upload (decision D158): the job queue sends the package, the mock cloud imports it and reports
			// what it did not import, which the switch asks to acknowledge.
			await page.getByTestId( 'qlc-cloud-upload-start' ).click();
			await expect
				.poll(
					async () => {
						runJobs();
						return flow( page ).getAttribute( 'data-step' );
					},
					{ timeout: 60 * 1000, intervals: [ 1000, 2000, 3000 ] }
				)
				.toBe( 'switch' );
			await expect(
				page
					.getByTestId( 'qlc-cloud-step-switch-content' )
					.getByTestId( 'qlc-cloud-upload-not-imported' )
			).toContainText( 'gamificationledgers' );
			await expect(
				page.getByTestId( 'qlc-cloud-ack-cloud_not_imported' )
			).toBeVisible();
			// And what it skipped: the totals per collection, the reasons grouped, a warning to acknowledge.
			await expect(
				page
					.getByTestId( 'qlc-cloud-step-switch-content' )
					.getByTestId( 'qlc-cloud-upload-skipped' )
			).toContainText( 'profiles 1' );
			await expect(
				page.getByTestId( 'qlc-cloud-ack-cloud_skipped' )
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-cloud-switch-emails' )
			).toContainText( 'Quelora Cloud sends the notification e-mails' );
			await acknowledgeAll( page );
			await page.getByTestId( 'qlc-cloud-switch' ).click();
			await page.getByTestId( 'qlc-confirm-ok' ).click();

			// Cloud mode: the account card, the e-mails sent by the cloud, the widget on the cloud's public API.
			await page.waitForURL( /tab=cloud&section=overview/ );
			await expect(
				page.getByTestId( 'qlc-cloud-account' )
			).toBeVisible();
			await expect( page.getByTestId( 'qlc-cloud-mode' ) ).toContainText(
				'Quelora Cloud'
			);
			await expect(
				page.getByTestId( 'qlc-cloud-emails' )
			).toContainText( 'Sent by Quelora Cloud' );
			await expect(
				page.getByTestId( 'qlc-cloud-promotion' )
			).toHaveCount( 0 );
			expect( wp( [ 'option', 'get', 'quelora_comments_mode' ] ) ).toBe(
				'cloud'
			);
			const html = await (
				await page.context().request.get( post.url )
			).text();
			expect( html ).toContain( CLOUD_API.replace( 'https://', '' ) );

			// The way back: the account card opens the import, which brings the package Quelora Cloud exports.
			await page.getByTestId( 'qlc-cloud-way-back' ).click();
			await expect(
				page.getByTestId( 'qlc-cloud-import' )
			).toBeVisible();
			const back = testInfo.outputPath( 'cloud-export.zip' );
			expect(
				cloud(
					'cloud-package',
					relative( PLUGIN, exported ),
					relative( PLUGIN, back )
				)
			).toBe( 'written' );
			expect( cloud( 'cloud-export', relative( PLUGIN, back ) ) ).toBe(
				createHash( 'sha256' )
					.update( readFileSync( back ) )
					.digest( 'hex' )
			);
			await page.getByTestId( 'qlc-cloud-fetch-start' ).click();
			await runJobsUntil( page, 'qlc-cloud-import-ready' );
			await expect(
				page.getByTestId( 'qlc-cloud-import-behind' )
			).toContainText( 'pushsubscriptions' );
			await page.getByTestId( 'qlc-cloud-import-users-unlinked' ).check();
			await expect(
				page.getByTestId( 'qlc-cloud-import-switch' )
			).toBeChecked();
			await page.getByTestId( 'qlc-cloud-import-confirm' ).click();
			await page.getByTestId( 'qlc-confirm-ok' ).click();
			await runJobsUntil( page, 'qlc-cloud-import-report' );
			await expect(
				page.getByTestId( 'qlc-cloud-import-switched' )
			).toBeVisible();
			expect( wp( [ 'option', 'get', 'quelora_comments_mode' ] ) ).toBe(
				'local'
			);

			// Back in local mode, the line about Quelora Cloud is dismissed for good, for this administrator only.
			await openScreen( page, '', 'qlc-dashboard' );
			await expect( line ).toBeVisible();
			// The line goes at once, but the dismissal is stored by a request the app does not wait for (best effort,
			// NoticeSlot.jsx): reopening the screen before it is answered showed the line again under load.
			const dismissed = page.waitForResponse(
				( response ) =>
					/notices(\/|%2F)dismiss/i.test( response.url() ) &&
					response.request().method() === 'POST'
			);
			await page
				.getByTestId( 'qlc-notice-cloud-promotion-dismiss' )
				.click();
			await expect( line ).toHaveCount( 0 );
			expect( ( await dismissed ).status() ).toBe( 200 );
			await openScreen( page, '', 'qlc-dashboard' );
			await expect( page.getByTestId( 'qlc-notice-slot' ) ).toHaveCount(
				0
			);
			expect( recorded.errors ).toEqual( [] );
		} finally {
			releaseCronSpawn();
			cloud( 'disconnect', users.admin.login );
			wp( [ 'option', 'delete', 'quelora_e2e_cloud' ] );
			forgetNotices( users.admin.id );
		}
	}
);

test(
	'"What\'s new" shows the bundled changelog once after an update',
	GLOBAL_STATE,
	async ( { page } ) => {
		const { users } = site();
		// As if the administrator last saw an older version.
		wp( [
			'eval',
			`update_user_option( ${ Number(
				users.admin.id
			) }, 'quelora_comments_notices', [ 'version' => '0.9.0' ] );`,
		] );
		try {
			await logIn( page, 'admin' );
			await openScreen( page, '&tab=posts', 'qlc-post-row' );
			await expect(
				page.getByTestId( 'qlc-notice-whats-new' )
			).toBeVisible();
			await page.getByTestId( 'qlc-notice-whats-new-open' ).click();
			const dialog = page.getByTestId( 'qlc-whats-new' );
			// The newest releases of the changelog are listed, the latest one first, each with its text.
			const releases = dialog.getByTestId( 'qlc-whats-new-release' );
			const newest = newestReleases( 3 );
			await expect( releases ).toHaveCount( newest.length );
			for ( const [ index, release ] of newest.entries() ) {
				await expect( releases.nth( index ) ).toContainText(
					release.version
				);
				await expect( releases.nth( index ) ).toContainText(
					release.opening
				);
			}
			await page.getByTestId( 'qlc-whats-new-close' ).click();
			await expect(
				page.getByTestId( 'qlc-notice-whats-new' )
			).toHaveCount( 0 );

			await page.goto( `${ APP_PATH }&tab=posts` );
			await expect(
				page.getByTestId( 'qlc-post-row' ).first()
			).toBeVisible();
			await expect(
				page.getByTestId( 'qlc-notice-whats-new' )
			).toHaveCount( 0 );
			// Always at hand in the header.
			await page.getByTestId( 'qlc-whats-new-button' ).click();
			await expect( page.getByTestId( 'qlc-whats-new' ) ).toBeVisible();
		} finally {
			forgetNotices( users.admin.id );
		}
	}
);
