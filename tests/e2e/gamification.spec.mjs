/**
 * Gamification claims on a real server (task 7.3, specs/gamification.md §5.4): with the extension turned on, a member
 * who completed a daily quest and acted today sends several claims of the quest and of the streak at once, as a
 * double click or two open tabs would. Each request runs in its own PHP process and database connection, and the
 * claims of one member wait for each other on the member's gamification row: each reward is paid once, the other
 * requests are refused with the cloud's text (G11).
 *
 * Turning gamification on is site-wide (its listener records every member's writes), so the test runs with the
 * `@global-state` ones and turns it off again; its tables and rows stay, as turning it off keeps the data.
 */
import { randomBytes } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { API_PATH } from './lib/browser.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { runJobs } from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** Concurrent claims of each kind. */
const CLAIMS = 4;

/**
 * Turns the extension on or off through the plugin's extension registry, as the admin switch does (task 7.6).
 *
 * @param {boolean} on Whether to turn it on.
 */
function switchGamification( on ) {
	wp( [
		'eval',
		"\\Quelora\\Comments\\Plugin::extensions( $GLOBALS['wpdb'], new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(), new \\Quelora\\Comments\\Extensions\\ExtensionPoints( static function () {} ) )->" +
			( on ? 'enable' : 'disable' ) +
			"( 'gamification' );",
	] );
}

test.describe( 'gamification claims', GLOBAL_STATE, () => {
	/** @type {string} */
	let prefix;
	/** @type {string} */
	let quest;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {number} */
	let postId;

	test.beforeAll( () => {
		switchGamification( true );
		prefix = wp( [ 'db', 'prefix' ] );
	} );

	test.afterAll( async () => {
		if ( quest ) {
			sql(
				`UPDATE ${ prefix }quelora_gamification_quests SET active = 0 WHERE _id = '${ quest }'`
			);
		}
		switchGamification( false );
		await removeMember( member );
		if ( postId ) {
			wp( [ 'post', 'delete', String( postId ), '--force' ] );
		}
	} );

	test( 'concurrent claims of one member pay each reward once', async ( {
		browser,
	} ) => {
		quest = randomBytes( 12 ).toString( 'hex' );
		sql(
			`INSERT INTO ${ prefix }quelora_gamification_quests (_id, title, icon, frequency, active, ` +
				'criteria_actionType, criteria_targetCount, rewards_xp, rewards_coins, sort_order, created_at) ' +
				`VALUES ('${ quest }', 'Comment once', 'star', 'DAILY', 1, 'COMMENT_CREATED', 1, 30, 10, 0, ` +
				'UTC_TIMESTAMP(3))'
		);
		const stamp = Date.now();
		const post = newPost( `Quelora e2e gamification ${ stamp }` );
		postId = post.id;
		member = await newMember( browser, `quelora-e2e-gami-${ stamp }` );
		await comment(
			member,
			post.entity,
			'A comment that completes the quest'
		);
		const profile = sql(
			`SELECT _id FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
		);

		// The tick's WP-Cron event queues a run (its due check finds the comment's event), the runner applies it.
		wp( [
			'cron',
			'event',
			'run',
			'quelora_comments_job_gamification-tick',
		] );
		runJobs();
		expect(
			sql(
				`SELECT currentCount FROM ${ prefix }quelora_gamification_quest_progresses ` +
					`WHERE profile_id = '${ profile }' AND quest_id = '${ quest }'`
			)
		).toBe( '1' );

		const minted = await member.mint();
		const bodies = [
			...Array( CLAIMS ).fill( { type: 'quest', id: quest } ),
			...Array( CLAIMS ).fill( { type: 'streak' } ),
		];
		const answers = await member.page.evaluate(
			( { url, token, clientId, claims } ) =>
				Promise.all(
					claims.map( async ( body ) => {
						const response = await window.fetch( url, {
							method: 'POST',
							headers: {
								Authorization: `Bearer ${ token }`,
								'Content-Type': 'application/json',
								'X-Client-Id': clientId,
							},
							body: JSON.stringify( body ),
						} );
						return {
							type: body.type,
							status: response.status,
							body: await response.json(),
						};
					} )
				),
			{
				url: API_PATH + 'gamification/claim',
				token: minted.data.token,
				clientId: wp( [ 'option', 'get', 'quelora_client_id' ] ),
				claims: bodies,
			}
		);

		for ( const [ type, refusal, coins, xp ] of [
			[ 'quest', 'Quest already claimed', 10, 30 ],
			[ 'streak', 'Streak already claimed today', 50, 2500 ],
		] ) {
			const own = answers.filter( ( answer ) => type === answer.type );
			const paid = own.filter( ( answer ) => 200 === answer.status );
			expect( paid, JSON.stringify( own ) ).toHaveLength( 1 );
			expect( paid[ 0 ].body ).toMatchObject( {
				success: true,
				rewardAmount: coins,
				rewardXp: xp,
			} );
			expect(
				own
					.filter( ( answer ) => 200 !== answer.status )
					.map( ( answer ) => [ answer.status, answer.body ] )
			).toEqual(
				Array( CLAIMS - 1 ).fill( [
					400,
					{ success: false, message: refusal },
				] )
			);
		}
		expect(
			sql(
				`SELECT type, COUNT(*) FROM ${ prefix }quelora_gamification_ledgers WHERE profile_id = '${ profile }' ` +
					"AND type IN ('QUEST_REWARD', 'STREAK_BONUS') GROUP BY type ORDER BY type"
			)
		).toBe( 'QUEST_REWARD\t1\nSTREAK_BONUS\t1' );
	} );
} );
