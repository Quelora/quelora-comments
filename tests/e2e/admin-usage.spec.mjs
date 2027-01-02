/**
 * The Usage tab and the Site Health checks (stage 10, specs/usage-capacity.md §4, §6), as an administrator: with 30
 * days of seeded measures the tab draws its charts with a trend line, lists the hosting facts, the route families
 * and the advice in its fixed order; the top readers (10.4) list seeded read counts and block one; the Dashboard and the
 * Cloud tab point to it; Site Health shows the plugin's three checks with a link to the tab.
 *
 * The seeded rows and the rows the suite's own requests add share the site's usage table and read counts, so the test
 * runs alone (GLOBAL_STATE) and empties them, and the block list, afterwards.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, openScreen, record } from './lib/admin.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** Days seeded, oldest first. */
const DAYS = 30;

/**
 * Seeds DAYS days of measures, one hour a day: reads growing from 2,000 to about 9,000 a day, some writes, slow
 * enough requests, translation calls and a waiting job queue on the last day.
 */
function seed() {
	wp( [
		'eval',
		`
		$usage = new Quelora\\Comments\\Infrastructure\\Usage\\UsageRepository(
			$GLOBALS["wpdb"],
			new Quelora\\Comments\\Infrastructure\\Database\\TableRegistry($GLOBALS["wpdb"]->prefix)
		);
		for ($ago = ${ DAYS - 1 }; $ago >= 0; --$ago) {
			$hour = intdiv(time() - $ago * 86400, 3600) * 3600;
			$reads = 2000 + (${ DAYS - 1 } - $ago) * 240;
			$usage->add($hour, [
				new Quelora\\Comments\\Infrastructure\\Usage\\UsageDelta(
					"rest.threads.read", $reads, intdiv($reads, 10), intdiv($reads, 10) * 45000, intdiv($reads, 10) * 3,
					0, 40960
				),
				new Quelora\\Comments\\Infrastructure\\Usage\\UsageDelta(
					"rest.comments.write", 120, 12, 12 * 120000, 12 * 9, 0, 51200
				),
				new Quelora\\Comments\\Infrastructure\\Usage\\UsageDelta("spend.translation", 40, 0, 0, 0, 12000),
				new Quelora\\Comments\\Infrastructure\\Usage\\UsageDelta("jobs.backlog", 0, 1, 0, 0, 3, 3),
			]);
		}
		`,
	] );
}

/** A synthetic reader (documentation range) and its reads in the last minutes. */
const READER = '203.0.113.250';

/**
 * Seeds the read counts of task 6.9: READER with 40 reads two minutes ago, another address with 20.
 */
function seedReads() {
	wp( [
		'eval',
		`
		$reads = new Quelora\\Comments\\Infrastructure\\Database\\Repository\\ReadCountRepository(
			$GLOBALS["wpdb"],
			new Quelora\\Comments\\Infrastructure\\Database\\TableRegistry($GLOBALS["wpdb"]->prefix)
		);
		$minute = intdiv(time(), 60) * 60 - 120;
		foreach (["${ READER }" => 40, "198.51.100.250" => 20] as $address => $count) {
			$reads->record(Quelora\\Comments\\Infrastructure\\Http\\RateLimit\\ReadBucket::of($address), $minute, $count);
		}
		`,
	] );
}

/** Empties the read counts and the block list. */
function clearReads() {
	wp( [
		'db',
		'query',
		"DELETE FROM wp_quelora_rate_events WHERE bucket LIKE 'read:%'",
	] );
	wp( [ 'option', 'delete', 'quelora_comments_access' ] );
}

test.describe( 'usage and capacity', GLOBAL_STATE, () => {
	test.beforeAll( () => {
		wp( [ 'db', 'query', 'DELETE FROM wp_quelora_usage' ] );
		seed();
	} );

	test.afterAll( () => {
		wp( [ 'db', 'query', 'DELETE FROM wp_quelora_usage' ] );
		clearReads();
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'admin' );
	} );

	test( 'the Usage tab draws 90 days with trends, the facts and the advice in order', async ( {
		page,
	} ) => {
		const recorded = record( page );
		await openScreen( page, '&tab=usage', 'qlc-usage-advice' );

		await expect( page.getByTestId( 'qlc-tab-usage' ) ).toBeVisible();
		await expect( page.getByTestId( 'qlc-usage' ) ).toContainText(
			'a persistent object cache, then a real cron'
		);
		for ( const chart of [
			'requests',
			'time',
			'memory',
			'jobs',
			'calls',
		] ) {
			const panel = page.getByTestId( `qlc-usage-chart-${ chart }` );
			await expect(
				panel.locator( '.recharts-surface' ).first()
			).toBeVisible();
		}
		const requests = page.getByTestId( 'qlc-usage-chart-requests' );
		await expect( requests ).toContainText( 'Trend' );
		await expect(
			requests.locator( '.recharts-line path[stroke-dasharray="6 4"]' )
		).toHaveCount( 1 );
		await expect(
			page.getByTestId( 'qlc-usage-chart-calls' )
		).toContainText( 'Translation' );
		await expect( page.getByTestId( 'qlc-usage-empty' ) ).toHaveCount( 0 );

		const advice = page.locator( '[data-testid^="qlc-usage-advice-"]' );
		await expect( advice ).toHaveCount( 4 );
		expect(
			await advice.evaluateAll( ( items ) =>
				items.map( ( item ) => item.dataset.testid )
			)
		).toEqual( [
			'qlc-usage-advice-object_cache',
			'qlc-usage-advice-real_cron',
			'qlc-usage-advice-optional_work',
			'qlc-usage-advice-cloud',
		] );
		// About 8,400 requests a day over the last week and no persistent object cache on the tests site.
		await expect(
			page.getByTestId( 'qlc-usage-advice-object_cache' )
		).toHaveAttribute( 'data-status', 'recommended' );
		await expect(
			page.getByTestId( 'qlc-usage-advice-object_cache' )
		).toContainText( 'Redis or Memcached' );
		await expect(
			page.getByTestId( 'qlc-usage-advice-cloud' )
		).not.toHaveAttribute( 'data-status', 'recommended' );

		await expect(
			page.getByTestId( 'qlc-usage-fact-object_cache' )
		).toContainText( 'None' );
		await expect(
			page.getByTestId( 'qlc-usage-fact-memory' )
		).toContainText( 'MB' );
		await expect(
			page.getByTestId( 'qlc-usage-family-threads' )
		).toBeVisible();
		await expect(
			page.getByTestId( 'qlc-usage-family-comments' )
		).toBeVisible();
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'the top readers list the busiest addresses and block one', async ( {
		page,
	} ) => {
		clearReads();
		seedReads();
		await openScreen( page, '&tab=usage', 'qlc-usage-readers' );
		const panel = page.getByTestId( 'qlc-usage-readers' );
		await expect( panel ).toContainText( 'Top readers' );
		await expect(
			page.getByTestId( 'qlc-usage-readers-day' )
		).toHaveAttribute( 'aria-pressed', 'true' );
		await expect(
			page.getByTestId( 'qlc-usage-readers-week' )
		).toBeDisabled();
		await expect(
			page
				.getByTestId( 'qlc-usage-readers-chart' )
				.locator( '.recharts-bar-rectangle' )
		).not.toHaveCount( 0 );
		const row = page.getByTestId( `qlc-usage-reader-${ READER }` );
		await expect( row ).toContainText( '40' );
		await expect(
			page.getByTestId( 'qlc-usage-reader-198.51.100.250' )
		).toContainText( '20' );

		await page.getByTestId( 'qlc-usage-readers-hour' ).click();
		await expect( row ).toBeVisible();

		await row.getByRole( 'button', { name: `Block ${ READER }` } ).click();
		await expect( page.getByTestId( 'qlc-confirm' ) ).toContainText(
			`Block ${ READER }?`
		);
		await page.getByTestId( 'qlc-confirm-ok' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).last() ).toContainText(
			'is on the block list'
		);
		await expect( row ).toContainText( 'Blocked' );
		expect(
			wp( [
				'option',
				'get',
				'quelora_comments_access',
				'--format=json',
			] )
		).toContain( READER );
	} );

	test( 'the Dashboard and the Cloud tab point to it', async ( { page } ) => {
		await openScreen( page, '', 'qlc-dashboard' );
		const line = page.getByTestId( 'qlc-dashboard-usage' );
		await expect( line ).toContainText( 'ask more of this server' );
		await line.getByTestId( 'qlc-dashboard-usage-link' ).click();
		await expect( page ).toHaveURL( /tab=usage/ );
		await expect( page.getByTestId( 'qlc-usage-advice' ) ).toBeVisible();

		await openScreen( page, '&tab=cloud', 'qlc-cloud-promotion' );
		await expect(
			page.getByTestId( 'qlc-cloud-promotion-usage' )
		).toContainText( 'not to unlock features' );
	} );

	test( 'Site Health shows the three checks with a link to the tab', async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/site-health.php' );
		for ( const id of [
			'quelora_comments_object_cache',
			'quelora_comments_cron',
			'quelora_comments_capacity',
		] ) {
			const trigger = page.locator(
				`[aria-controls="health-check-accordion-block-${ id }"]`
			);
			await expect( trigger ).toBeAttached();
			await expect(
				page.locator( `#health-check-accordion-block-${ id }` )
			).toContainText( 'See Quelora → Comments → Usage' );
		}
		await expect(
			page.locator(
				'[aria-controls="health-check-accordion-block-quelora_comments_object_cache"]'
			)
		).toContainText(
			'A persistent object cache would lighten Quelora Comments'
		);
		const link = page
			.locator(
				'#health-check-accordion-block-quelora_comments_capacity a'
			)
			.first();
		expect( await link.getAttribute( 'href' ) ).toContain(
			`${ APP_PATH.replace( '/wp-admin/', '' ) }&tab=usage`
		);
	} );
} );
