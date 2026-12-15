/**
 * The jobs tab (specs/admin-ui-porting.md T18; specs/admin-api.md J1–J4), as an administrator: the plugin's jobs
 * list; switching the activity purge off removes its WP-Cron event and stays off after a reload; "run now" queues
 * the purge, which WP-Cron runs at its next spawn, and its run shows in the execution log.
 *
 * WP-Cron's own spawn cannot reach the site from inside its container, so the test calls `wp-cron.php` itself, as a
 * server cron would, with the lock the failed spawn left (WordPress's `doing_wp_cron` parameter).
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The purge's job and WP-Cron hook (src/Infrastructure/Jobs). */
const PURGE = 'activity-purge';
const PURGE_HOOK = 'quelora_comments_purge_activities';

/** The option of the jobs' switches (src/Infrastructure/Jobs/JobSwitches.php). */
const SWITCHES = 'quelora_comments_jobs';

/**
 * The number of scheduled events of a hook.
 *
 * @param {string} hook The hook.
 * @return {number} How many.
 */
function eventsOf( hook ) {
	return Number(
		wp( [ 'cron', 'event', 'list', `--hook=${ hook }`, '--format=count' ] )
	);
}

/**
 * Flips a job's switch and waits for J3 to answer.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          key  The job.
 * @return {Promise<Object>} J3's answer.
 */
async function flip( page, key ) {
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( answer ) =>
				new URL( answer.url() ).pathname.endsWith(
					`/admin/jobs/${ key }`
				) && answer.request().method() === 'PATCH'
		),
		page.getByTestId( `qlc-job-switch-${ key }` ).click(),
	] );
	expect( response.status() ).toBe( 200 );
	return response.json();
}

test.describe( 'admin jobs', GLOBAL_STATE, () => {
	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
	} );

	test.afterAll( () => {
		wp( [ 'option', 'delete', SWITCHES ] );
		if ( eventsOf( PURGE_HOOK ) === 0 ) {
			wp( [ 'cron', 'event', 'schedule', PURGE_HOOK, 'now', 'daily' ] );
		}
	} );

	test( 'a job’s switch persists and removes its event', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await page.goto( `${ APP_PATH }&tab=jobs` );

		await expect( page.getByTestId( 'qlc-jobs-table' ) ).toBeVisible();
		await expect( page.getByTestId( `qlc-job-${ PURGE }` ) ).toContainText(
			PURGE_HOOK
		);
		await expect(
			page.getByTestId( 'qlc-job-posts-backfill' )
		).toContainText( 'Read-only' );
		await expect(
			page.getByTestId( 'qlc-job-switch-posts-backfill' )
		).toBeDisabled();
		const toggle = page.getByTestId( `qlc-job-switch-${ PURGE }` );
		await expect( toggle ).toBeChecked();

		expect( await flip( page, PURGE ) ).toEqual( {
			success: true,
			job: { key: PURGE, enabled: false },
		} );
		await expect( toggle ).not.toBeChecked();
		expect( eventsOf( PURGE_HOOK ) ).toBe( 0 );

		await page.reload();
		await expect( toggle ).not.toBeChecked();

		expect( ( await flip( page, PURGE ) ).job.enabled ).toBe( true );
		await expect( toggle ).toBeChecked();
		expect( eventsOf( PURGE_HOOK ) ).toBe( 1 );
		await page.reload();
		await expect( toggle ).toBeChecked();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'run now queues the job and its run shows in the log', async ( {
		page,
		request,
	} ) => {
		const recorded = record( page );
		await page.goto( `${ APP_PATH }&tab=jobs` );

		await page.getByTestId( `qlc-job-trigger-${ PURGE }` ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			PURGE
		);
		const [ response ] = await Promise.all( [
			page.waitForResponse(
				( answer ) =>
					new URL( answer.url() ).pathname.endsWith(
						`/admin/jobs/${ PURGE }/trigger`
					) && answer.request().method() === 'POST'
			),
			page.getByTestId( 'qlc-confirm-ok' ).click(),
		] );
		expect( response.status() ).toBe( 200 );
		const { jobId } = await response.json();
		expect( jobId ).toMatch( /^manual_local_activity-purge_\d+$/ );

		await page.getByTestId( 'qlc-jobs-tab-logs' ).click();
		const run = page.locator(
			`[data-testid="qlc-job-log"][data-run="${ jobId }"]`
		);
		// What the spawn would have done: WP-Cron runs the queue's event, then the log is read again.
		await expect( async () => {
			const lock = wp( [
				'eval',
				'echo (string) get_transient( "doing_cron" );',
			] );
			const cron = await request.get( '/wp-cron.php', {
				params: lock ? { doing_wp_cron: lock } : {},
			} );
			expect( cron.status() ).toBe( 200 );
			await page.getByTestId( 'qlc-jobs-refresh' ).click();
			await expect( run ).toBeVisible( { timeout: 3000 } );
		} ).toPass( { timeout: 45_000 } );

		await expect(
			run.locator( '[data-testid="qlc-job-status"]' )
		).toHaveAttribute( 'data-status', 'success' );
		await expect( run ).toContainText( 'attempts: 1 · manual: true' );
		await expect( run ).toContainText( PURGE );

		await page.getByTestId( 'qlc-jobs-tab-jobs' ).click();
		// The list was read when the page opened, before the run: read it again. On the shared tests site an earlier
		// run's status hid this; a clean site (tests/release/run.sh) has none.
		await page.getByTestId( 'qlc-jobs-refresh' ).click();
		await expect(
			page
				.getByTestId( `qlc-job-${ PURGE }` )
				.locator( '[data-testid="qlc-job-status"]' )
		).toHaveAttribute( 'data-status', /success|running/ );
		expect( recorded.errors ).toEqual( [] );
	} );
} );
