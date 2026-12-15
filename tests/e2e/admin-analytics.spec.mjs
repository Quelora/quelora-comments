/**
 * The dashboard and the analytics tab (specs/admin-ui-porting.md T16, T17; specs/admin-api.md T1–T4), as a moderator
 * (the editor `quelora-e2e-moderator`): the KPI cards show T1's totals and the charts draw the seeded activity; a new
 * date range loads again; the post analytics list and compares the seeded post; switching section keeps the range;
 * the moderation section shows the recorded token usage. No map code is loaded (decision D48).
 *
 * The tests run on a post and a member of their own, created and deleted here, and seed the token usage option.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, record } from './lib/admin.mjs';
import {
	asMember,
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The option the token usage is kept in (src/Domain/Moderation/TokenUsage.php). */
const TOKEN_USAGE = 'quelora_comments_token_usage';

/** This file's post. */
let post;

/**
 * The query of the last request to a statistics route.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {RegExp}                          path The route.
 * @param {() => Promise<void>}             act  What sends it.
 * @return {Promise<{query: URLSearchParams, body: Object}>} Its query and answer.
 */
async function loadOf( page, path, act ) {
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( answer ) =>
				path.test( new URL( answer.url() ).pathname ) &&
				answer.request().method() === 'GET'
		),
		act(),
	] );
	expect( response.status() ).toBe( 200 );
	return {
		query: new URL( response.url() ).searchParams,
		body: await response.json(),
	};
}

test.describe( 'admin analytics', GLOBAL_STATE, () => {
	/** The member's browser, logged in. */
	let visitor;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e analytics ${ stamp }` );
		visitor = await newMember( browser, `quelora-e2e-an-${ stamp }` );
		const first = await comment(
			visitor,
			post.entity,
			'The first e2e comment of the analytics'
		);
		await comment( visitor, post.entity, 'The second e2e comment' );
		await comment( visitor, post.entity, 'An e2e reply', first._id );
		for ( const reaction of [ 'like', 'share' ] ) {
			const answer = await asMember(
				visitor,
				'PUT',
				`posts/${ post.entity }/${ reaction }`,
				{}
			);
			expect( answer.status ).toBe( 200 );
		}
	} );

	test.afterAll( async () => {
		await removeMember( visitor );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
		wp( [ 'option', 'delete', TOKEN_USAGE ] );
	} );

	test.beforeEach( async ( { page } ) => {
		await logIn( page, 'moderator' );
	} );

	test( 'the dashboard shows the totals and draws today’s activity, and a new range loads again', async ( {
		page,
	} ) => {
		const recorded = record( page );

		const today = await loadOf( page, /\/admin\/stats\/get$/, () =>
			page.goto( APP_PATH )
		);

		await expect( page.getByTestId( 'qlc-dashboard' ) ).toBeVisible();
		for ( const field of [
			'totalUsers',
			'totalPosts',
			'totalComments',
			'totalLikes',
			'totalShares',
		] ) {
			await expect( page.getByTestId( `qlc-kpi-${ field }` ) ).toHaveText(
				String( today.body[ field ] )
			);
		}
		expect( today.body.totalPosts ).toBeGreaterThanOrEqual( 1 );
		expect( today.body.totalComments ).toBeGreaterThanOrEqual( 3 );
		const hours = today.body.statsByHour;
		const sum = ( key ) =>
			hours.reduce( ( total, hour ) => total + hour[ key ], 0 );
		expect( sum( 'commentsAdded' ) ).toBeGreaterThanOrEqual( 2 );
		expect( sum( 'repliesAdded' ) ).toBeGreaterThanOrEqual( 1 );
		expect( sum( 'likesAdded' ) ).toBeGreaterThanOrEqual( 1 );
		expect( sum( 'sharesAdded' ) ).toBeGreaterThanOrEqual( 1 );
		// Today's hours up to now: the comment bars and the like and share areas of this hour.
		await expect(
			page.locator(
				'[data-testid="qlc-hourly-chart"] .recharts-bar-rectangle path'
			)
		).not.toHaveCount( 0 );
		await expect(
			page.locator( '[data-testid="qlc-activity-chart"] .recharts-area' )
		).toHaveCount( 2 );

		const week = await loadOf( page, /\/admin\/stats\/get$/, () =>
			page.getByTestId( 'qlc-range-lastWeek' ).click()
		);
		expect(
			new Date( today.query.get( 'dateFrom' ) ) -
				new Date( week.query.get( 'dateFrom' ) )
		).toBe( 7 * 24 * 60 * 60 * 1000 );
		expect( week.query.get( 'dateTo' ) ).toBe(
			today.query.get( 'dateTo' )
		);
		await expect( page.getByTestId( 'qlc-kpi-totalPosts' ) ).toHaveText(
			String( week.body.totalPosts )
		);
		await expect(
			page.locator(
				'[data-testid="qlc-hourly-chart"] .recharts-bar-rectangle path'
			)
		).not.toHaveCount( 0 );

		const requests = recorded.requests.filter( ( url ) =>
			/\.js(\?|$)/.test( url )
		);
		expect(
			requests.filter( ( url ) =>
				/leaflet|simple-maps|cities|topojson/i.test( url )
			)
		).toEqual( [] );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'post analytics lists the post and compares it, and the section keeps the range', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const first = await loadOf( page, /\/stats\/get\/posts\/list$/, () =>
			page.goto( `${ APP_PATH }&tab=analytics` )
		);
		expect( first.query.get( 'sortBy' ) ).toBe( 'commentCount' );

		// Newest first (a second click on the column): this file's post is the newest.
		await loadOf( page, /\/stats\/get\/posts\/list$/, () =>
			page.getByTestId( 'qlc-post-stats-sort-created_at' ).click()
		);
		const sorted = await loadOf( page, /\/stats\/get\/posts\/list$/, () =>
			page.getByTestId( 'qlc-post-stats-sort-created_at' ).click()
		);
		expect( sorted.query.get( 'sortOrder' ) ).toBe( 'desc' );
		const row = page.locator(
			`[data-testid="qlc-post-stats-row"][data-entity="${ post.entity }"]`
		);
		const listed = sorted.body.data.find(
			( item ) => item.entity === post.entity
		);
		expect( listed ).toMatchObject( { likesCount: 1, sharesCount: 1 } );
		expect( listed.commentCount ).toBeGreaterThanOrEqual( 2 );
		await expect( row ).toContainText( post.title );
		// The cells after the title: date, views, likes, comments, shares.
		await expect( row.locator( 'td' ).nth( 4 ) ).toHaveText(
			String( listed.commentCount )
		);
		await expect( row.locator( 'td' ).nth( 5 ) ).toHaveText( '1' );

		const compared = page.getByTestId( 'qlc-post-stats-compared' );
		if ( ( await row.getAttribute( 'aria-checked' ) ) !== 'true' ) {
			await loadOf(
				page,
				new RegExp( `/stats/get/post/${ post.entity }$` ),
				() => row.click()
			);
		}
		await expect( compared ).toContainText( post.title );
		await expect(
			page.locator( '[data-testid="qlc-post-chart"] .recharts-line' )
		).not.toHaveCount( 0 );
		await expect(
			page.locator(
				'[data-testid="qlc-post-chart"] .recharts-legend-item',
				{
					hasText: post.title,
				}
			)
		).toBeVisible();

		// A range chosen here stays for the moderation section and back.
		const week = await loadOf( page, /\/stats\/get\/posts\/list$/, () =>
			page.getByTestId( 'qlc-range-lastWeek' ).click()
		);
		const moderation = await loadOf(
			page,
			/\/stats\/get\/moderation-analytics$/,
			() => page.getByTestId( 'qlc-analytics-section-moderation' ).click()
		);
		expect( new URL( page.url() ).searchParams.get( 'section' ) ).toBe(
			'moderation'
		);
		expect( moderation.query.get( 'dateFrom' ) ).toBe(
			week.query.get( 'dateFrom' )
		);
		expect( moderation.query.get( 'dateTo' ) ).toBe(
			week.query.get( 'dateTo' )
		);
		const back = await loadOf( page, /\/stats\/get\/posts\/list$/, () =>
			page.getByTestId( 'qlc-analytics-section-posts' ).click()
		);
		expect( back.query.get( 'dateFrom' ) ).toBe(
			week.query.get( 'dateFrom' )
		);
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'moderation analytics shows the recorded token usage', async ( {
		page,
	} ) => {
		const recorded = record( page );
		const day = new Date().toISOString().slice( 0, 10 );
		wp( [
			'option',
			'update',
			TOKEN_USAGE,
			JSON.stringify( {
				[ day ]: {
					'openai\tgpt-4o-mini\tmoderation': [ 1200, 300, 1500, 3 ],
					'gemini\tgemini-2.0-flash\tnolan_analysis': [
						400, 100, 500, 1,
					],
				},
			} ),
			'--format=json',
			'--autoload=no',
		] );

		const loaded = await loadOf(
			page,
			/\/stats\/get\/moderation-analytics$/,
			() => page.goto( `${ APP_PATH }&tab=analytics&section=moderation` )
		);

		expect( loaded.body.totals.totalTokens ).toBe( 2000 );
		await expect( page.getByTestId( 'qlc-kpi-totalTokens' ) ).toHaveText(
			( 2000 ).toLocaleString( 'en-US' )
		);
		await expect( page.getByTestId( 'qlc-kpi-promptTokens' ) ).toHaveText(
			( 1600 ).toLocaleString( 'en-US' )
		);
		await expect(
			page.getByTestId( 'qlc-kpi-completionTokens' )
		).toHaveText( '400' );
		await expect(
			page.locator( '[data-testid="qlc-token-chart"] .recharts-area' )
		).toHaveCount( 2 );
		await expect(
			page.locator(
				'[data-testid="qlc-task-chart"] .recharts-pie-sector'
			)
		).toHaveCount( 2 );

		// The task filter asks T4 again for one task.
		const filtered = await loadOf(
			page,
			/\/stats\/get\/moderation-analytics$/,
			async () => {
				await page.getByTestId( 'qlc-task-filter' ).click();
				await page
					.getByRole( 'option', { name: 'Task: moderation' } )
					.click();
			}
		);
		expect( filtered.query.get( 'taskType' ) ).toBe( 'moderation' );
		await expect( page.getByTestId( 'qlc-kpi-totalTokens' ) ).toHaveText(
			( 1500 ).toLocaleString( 'en-US' )
		);
		expect( recorded.errors ).toEqual( [] );
	} );
} );
