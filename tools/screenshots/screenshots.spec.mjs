/**
 * The WordPress.org screenshots (readme.txt, "Screenshots"), saved as .wordpress-org/screenshot-<n>.png at 1280×800.
 * Run by tools/screenshots.sh on a clean site where the release zip was installed.
 *
 * The site is seeded here with synthetic content only: invented names on example.test addresses, posts and comments
 * written for the screenshots. The end-to-end global setup's own posts are removed first.
 *
 * SPDX-License-Identifier: MIT
 */
import { createHash } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, ROOT } from '../../tests/e2e/lib/admin.mjs';
import { Visitor } from '../../tests/e2e/lib/browser.mjs';
import { asMember, sql } from '../../tests/e2e/lib/moderation.mjs';
import { site, wp } from '../../tests/e2e/lib/site.mjs';

/** Where the screenshots go: the SVN assets of the plugin, not the zip. */
const OUT = fileURLToPath(
	new URL( '../../.wordpress-org/', import.meta.url )
);

/** Names of the global setup's users and of two more members; the widget shows the handle made from the names. */
const PEOPLE = {
	a: [ 'Ada', 'Moreno' ],
	b: [ 'Bruno', 'Keller' ],
	admin: [ 'Alma', 'Reyes' ],
	moderator: [ 'Mateo', 'Silva' ],
	clara: [ 'Clara', 'Ito' ],
	omar: [ 'Omar', 'Haddad' ],
};

/** A phone's viewport, for the screenshot of the widget on a phone. */
const MOBILE = { width: 390, height: 844 };

/** The site settings store, through WP-CLI (tests/e2e/inline-thread.spec.mjs). */
const STORE =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher(' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() ) ) )';

/** The comment with a video link and a code block (embeds and highlighting, on by default), within the 200 characters. */
const RICH = [
	"Last year's festival in two minutes: https://www.youtube.com/watch?v=aqz-KE-bpKQ",
	'',
	'For the website countdown:',
	'',
	'```js',
	'const days = Math.ceil( ( festival - Date.now() ) / 864e5 );',
	'```',
].join( '\n' );

/**
 * Saves "Show comments": the panel (`drawer`) or the thread in the page on desktop (`inline_desktop`).
 *
 * @param {string} value The value.
 */
function setDisplay( value ) {
	wp( [
		'eval',
		`${ STORE }->saveThread( [ 'display' => '${ value }' ] );`,
	] );
}

/**
 * Turns gamification on, as Quelora → Extensions does (tests/e2e/gamification-widget.spec.mjs).
 */
function enableGamification() {
	wp( [
		'eval',
		"\\Quelora\\Comments\\Plugin::extensions( $GLOBALS['wpdb'], new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(), new \\Quelora\\Comments\\Extensions\\ExtensionPoints( static function () {} ) )->enable( 'gamification' );",
	] );
}

/**
 * Runs the site's job queue once, as WP-Cron would: points, notifications and counters.
 */
function runJobs() {
	wp( [ 'cron', 'event', 'run', 'quelora_comments_run_jobs' ] );
}

/** The posts, the first one with the discussion of the widget's screenshot. */
const POSTS = [
	{
		title: 'Notes from the spring reading club',
		text: [
			'Thanks to everyone who came to the spring meeting. We talked about the novel of the month for almost two hours, and the ending divided the room more than any book this year.',
			'The next meeting is on the first Thursday of the month, at the same place and time. The list of books for the summer is below; vote for your favourite in the comments.',
		],
	},
	{
		title: 'A new garden for the community centre',
		text: [
			'The community centre has room for a small garden behind the main hall. Volunteers met last week to plan the beds, the paths and a corner for the children.',
		],
	},
	{
		title: 'Five ideas for the summer festival',
		text: [
			'The festival committee collected ideas from the neighbourhood: an open-air cinema, a book swap, a cooking contest, a music stage and a morning run.',
		],
	},
];

/** The member's comment of each thread, and its replies: `[member, text, replies]`. */
const DISCUSSION = [
	[
		'clara',
		'Thanks for the summary. The discussion about the ending was the best part of the evening.',
		[
			[
				'b',
				'Agreed. I changed my mind about the last chapter twice that night.',
			],
			[ 'a', 'Same here. Could we pick a shorter book for next month?' ],
		],
	],
	[
		'b',
		'Is the next meeting still on the first Thursday? I would like to bring a friend.',
		[
			[
				'admin',
				'Yes, same place and time, and friends are welcome. The summer list is in the post.',
			],
		],
	],
	[
		'omar',
		'My vote goes to the travel diary on the summer list. Short chapters, perfect for the holidays.',
		[],
	],
	[
		'a',
		'I missed the meeting this time. Is there a recording or a summary of the discussion?',
		[],
	],
];

/**
 * A published post with paragraphs of text.
 *
 * @param {{title: string, text: string[]}} post The post.
 * @return {{id: number, url: string, entity: string, title: string}} It, with the entity the plugin derives from it.
 */
function publish( { title, text } ) {
	const id = Number(
		wp( [
			'post',
			'create',
			'--post_status=publish',
			'--comment_status=open',
			`--post_title=${ title }`,
			`--post_content=${ text
				.map(
					( paragraph ) =>
						`<!-- wp:paragraph -->\n<p>${ paragraph }</p>\n<!-- /wp:paragraph -->`
				)
				.join( '\n\n' ) }`,
			'--porcelain',
		] )
	);
	return {
		id,
		title,
		url: wp( [ 'post', 'url', String( id ) ] ),
		entity: createHash( 'sha256' )
			.update( `post-${ id }` )
			.digest( 'hex' )
			.slice( 0, 24 ),
	};
}

/**
 * Saves a screenshot of the viewport.
 *
 * @param {import('@playwright/test').Page} page   The page.
 * @param {number}                          number The screenshot's number in readme.txt.
 */
async function save( page, number ) {
	// Charts and drawers animate in; let them settle.
	await page.waitForTimeout( 1500 );
	await page.screenshot( { path: `${ OUT }screenshot-${ number }.png` } );
}

test.describe.configure( { mode: 'serial' } );

test.describe( 'WordPress.org screenshots', () => {
	/** The posts, in POSTS's order. */
	const posts = [];

	/** Each member's browser, logged in, by key. */
	const members = {};

	/** The comments of the discussion, in the order they were made. */
	const comments = [];

	test.beforeAll( async ( { browser } ) => {
		mkdirSync( OUT, { recursive: true } );

		// The global setup's posts and listing category are the suite's, not the screenshots'.
		const ids = wp( [
			'post',
			'list',
			'--post_type=post',
			'--post_status=any',
			'--format=ids',
		] );
		if ( ids ) {
			wp( [ 'post', 'delete', ...ids.split( ' ' ), '--force' ] );
		}
		wp( [ 'term', 'delete', 'category', 'quelora-e2e-many', '--by=slug' ] );
		// The plugin keeps a row for every post it saw created; the dashboard would count the suite's.
		sql(
			"DELETE FROM wp_quelora_posts WHERE title LIKE 'Quelora end-to-end%'"
		);
		// Avatars would be loaded from Gravatar; the widget shows initials instead.
		wp( [ 'option', 'update', 'show_avatars', '0' ] );
		wp( [ 'option', 'update', 'blogname', 'Riverside Community' ] );
		wp( [
			'option',
			'update',
			'blogdescription',
			'News and conversations from the neighbourhood',
		] );

		const { users, password } = site();
		for ( const key of [ 'clara', 'omar' ] ) {
			const login = `quelora-demo-${ key }`;
			const id = Number(
				wp( [
					'user',
					'create',
					login,
					`${ login }@example.test`,
					'--role=subscriber',
					`--user_pass=${ password }`,
					'--porcelain',
				] )
			);
			users[ key ] = { login, id };
		}
		// Names before the first request of each member, which creates their profile from them.
		for ( const [ key, [ first, last ] ] of Object.entries( PEOPLE ) ) {
			wp( [
				'user',
				'update',
				String( users[ key ].id ),
				`--first_name=${ first }`,
				`--last_name=${ last }`,
				`--display_name=${ first } ${ last }`,
				`--nickname=${ first }`,
			] );
		}

		for ( const post of POSTS ) {
			posts.push( publish( post ) );
		}
		// On before the first comment, so the members earn points for the discussion.
		enableGamification();
		const [ first, second ] = posts;

		const member = async ( key ) => {
			const context = await browser.newContext();
			const visitor = new Visitor(
				context,
				await context.newPage(),
				users[ key ]
			);
			visitor.post = { id: first.id, url: first.url };
			await visitor.logIn();
			return visitor;
		};
		for ( const key of [ 'a', 'b', 'admin', 'clara', 'omar' ] ) {
			members[ key ] = await member( key );
			// The first request creates the member's profile.
			await asMember( members[ key ], 'GET', 'profile/get' );
		}
		// A profile's handle comes from the login, which the global setup fixed (`quelora-e2e-a`); the widget shows the
		// handle, and comments, notifications and points copy it when made, so the screenshots get one made from the
		// member's name before the first of them.
		for ( const [ key, names ] of Object.entries( PEOPLE ) ) {
			const handle = names.join( '' ).toLowerCase();
			sql(
				`UPDATE wp_quelora_profiles SET name = '${ handle }' WHERE email = '${ users[ key ].login }@example.test'`
			);
		}
		// Each browser keeps the profiles it saw, its own under the old handle: the members start again in new ones.
		for ( const key of Object.keys( members ) ) {
			await members[ key ].close();
			members[ key ] = await member( key );
		}
		// Two quests for the gamification panel (tests/e2e/gamification-widget.spec.mjs).
		for ( const [ title, icon, frequency, action, count, xp, coins ] of [
			[
				'Join a discussion today',
				'comment',
				'DAILY',
				'COMMENT_CREATED',
				1,
				30,
				10,
			],
			[
				'Like five comments this week',
				'favorite',
				'WEEKLY',
				'LIKE_GIVEN',
				5,
				50,
				20,
			],
		] ) {
			sql(
				'INSERT INTO wp_quelora_gamification_quests (_id, title, icon, frequency, active, ' +
					'criteria_actionType, criteria_targetCount, rewards_xp, rewards_coins, sort_order, created_at) ' +
					`VALUES ('${ createHash( 'sha256' ).update( title ).digest( 'hex' ).slice( 0, 24 ) }', '${ title }', ` +
					`'${ icon }', '${ frequency }', 1, '${ action }', ${ count }, ${ xp }, ${ coins }, -1, UTC_TIMESTAMP(3))`
			);
		}

		const write = async ( key, path, body = {}, method = 'POST' ) => {
			const answer = await asMember( members[ key ], method, path, body );
			expect( [ 200, 201 ] ).toContain( answer.status );
			return answer.body;
		};
		const say = async ( key, post, text, parent ) =>
			(
				await write(
					key,
					`comments/${ post.entity }/comment${
						parent ? `/${ parent }/reply` : ''
					}`,
					{ text }
				)
			).comment;
		const like = ( key, post, id ) =>
			write(
				key,
				`comments/${ post.entity }/comment/${ id }/like`,
				{},
				'PUT'
			);

		for ( const [ key, text, replies ] of DISCUSSION ) {
			const made = await say( key, first, text );
			comments.push( made );
			for ( const [ replier, reply ] of replies ) {
				comments.push( await say( replier, first, reply, made._id ) );
			}
		}
		// Likes from the other members, more on the first thread.
		const [ opening, reply ] = comments;
		for ( const key of [ 'a', 'b', 'omar', 'admin' ] ) {
			await like( key, first, opening._id );
		}
		for ( const key of [ 'clara', 'omar' ] ) {
			await like( key, first, reply._id );
		}
		for ( const key of [ 'a', 'b', 'clara', 'omar' ] ) {
			await write( key, `posts/${ first.entity }/like`, {}, 'PUT' );
		}
		await write( 'clara', `posts/${ second.entity }/like`, {}, 'PUT' );
		await say(
			'omar',
			second,
			'Count me in for the Saturday shifts. I can bring tools for the paths.'
		);
		await say(
			'clara',
			second,
			'Could one bed be for herbs? The cooking club would look after it.'
		);
		// The festival post: a video link and a code block.
		await say( 'omar', posts[ 2 ], RICH );
		await say(
			'clara',
			posts[ 2 ],
			'The open-air cinema gets my vote. The square is perfect for it.'
		);
		// Ada's notifications: a reply to her question and a like on it.
		const question = comments.find(
			( made ) => made.text === DISCUSSION[ 3 ][ 1 ]
		);
		await say(
			'admin',
			first,
			'Yes: the summary is on the club page, and the next meeting will be recorded.',
			question._id
		);
		await like( 'clara', first, question._id );
		await like( 'b', first, question._id );
		// Ada's followers: without approval each follow is stored at once.
		const author = ( await asMember( members.a, 'GET', 'profile/get' ) )
			.body.profile.author;
		sql(
			`UPDATE wp_quelora_profiles SET settings_privacy_followerApproval = 0 WHERE author = '${ author }'`
		);
		for ( const key of [ 'b', 'clara', 'omar' ] ) {
			await write( key, `profile/${ author }/follow` );
		}
		// The points are paid by the tick: its WP-Cron event queues a run, the runner applies it.
		wp( [
			'cron',
			'event',
			'run',
			'quelora_comments_job_gamification-tick',
		] );
		runJobs();
		runJobs();
	} );

	test.afterAll( async () => {
		for ( const visitor of Object.values( members ) ) {
			await visitor.close();
		}
	} );

	test( '1: the widget under a post', async () => {
		const visitor = members.a;
		await visitor.page.goto( posts[ 0 ].url );
		await visitor.openPost();
		await visitor.openThread();
		const thread = visitor.page.locator( '#ql-comments' );
		await expect( thread.getByText( DISCUSSION[ 0 ][ 1 ] ) ).toBeVisible();
		// The first comment's replies, open.
		await thread.getByText( 'View 2 answers' ).click();
		await expect(
			thread.getByText( DISCUSSION[ 0 ][ 2 ][ 1 ][ 1 ] )
		).toBeVisible();
		await save( visitor.page, 1 );
	} );

	test( '2: the thread in the page on desktop', async ( { browser } ) => {
		setDisplay( 'inline_desktop' );
		const visitor = await Visitor.create( browser, 'a' );
		try {
			visitor.post = { id: posts[ 0 ].id, url: posts[ 0 ].url };
			await visitor.logIn();
			await visitor.page.goto( posts[ 0 ].url );
			await visitor.openPost();
			const box = visitor.page.locator( '#ql-inline-root' );
			await expect(
				visitor.page.locator( '[data-quelora-inline-state="active"]' )
			).toHaveCount( 1 );
			await expect( box.getByText( DISCUSSION[ 0 ][ 1 ] ) ).toBeVisible();
			await visitor.page.evaluate( () =>
				document
					.getElementById( 'ql-inline-root' )
					.scrollIntoView( { block: 'start' } )
			);
			await visitor.page.mouse.wheel( 0, -120 );
			await save( visitor.page, 2 );
		} finally {
			setDisplay( 'drawer' );
			await visitor.close();
		}
	} );

	test( '3: the widget on a phone', async ( { browser } ) => {
		const visitor = await Visitor.create( browser, 'b', {
			viewport: MOBILE,
			isMobile: true,
			hasTouch: true,
			deviceScaleFactor: 2,
		} );
		try {
			visitor.post = { id: posts[ 0 ].id, url: posts[ 0 ].url };
			await visitor.logIn();
			await visitor.page.goto( posts[ 0 ].url );
			await visitor.openPost();
			await visitor.openThread();
			await expect(
				visitor.page
					.locator( '#ql-comments' )
					.getByText( DISCUSSION[ 1 ][ 1 ] )
			).toBeVisible();
			await save( visitor.page, 3 );
		} finally {
			await visitor.close();
		}
	} );

	test( '4: a video link and a code block in a comment', async () => {
		const visitor = members.clara;
		visitor.post = { id: posts[ 2 ].id, url: posts[ 2 ].url };
		await visitor.page.goto( posts[ 2 ].url );
		await visitor.openPost();
		await visitor.openThread();
		const thread = visitor.page.locator( '#ql-comments' );
		await expect(
			thread.locator( '.ql-embed[data-embed="youtube"]' )
		).toBeVisible();
		await expect( thread.locator( 'pre code' ).first() ).toBeVisible();
		await save( visitor.page, 4 );
		visitor.post = { id: posts[ 0 ].id, url: posts[ 0 ].url };
	} );

	test( '5: the notifications', async () => {
		const visitor = members.a;
		await visitor.page.goto( posts[ 0 ].url );
		await visitor.openPost();
		await visitor.openThread();
		await visitor.page
			.locator( '#ql-comment-bar .profile-settings' )
			.click();
		await visitor.page
			.locator( '.ql-profile-dropup__item[data-action="activity"]' )
			.click();
		const list = visitor.page.locator( '#community-ql-notification-list' );
		await expect( list ).toBeVisible();
		await expect(
			list.locator( 'li.ql-notification-item[data-type="reply"]' ).first()
		).toBeVisible();
		await save( visitor.page, 5 );
	} );

	test( '6: a member profile', async () => {
		const visitor = members.a;
		await visitor.page.goto( posts[ 0 ].url );
		await visitor.openPost();
		await visitor.openThread();
		await visitor.page
			.locator( '#ql-comment-bar .profile-settings' )
			.click();
		await visitor.page
			.locator(
				'.ql-profile-dropup .ql-profile-dropup__item[data-action="view-profile"]'
			)
			.click();
		const profile = visitor.page.locator( '#ql-profile' );
		await expect( profile.locator( '.ql-profile__name' ) ).toBeVisible();
		await expect(
			profile.locator(
				'.ql-profile__dropdown-item[data-tab="follower"] .ql-profile__dropdown-badge'
			)
		).toHaveText( '3' );
		await save( visitor.page, 6 );
	} );

	test( '7: gamification in the widget', async () => {
		const visitor = members.clara;
		await visitor.page.goto( posts[ 0 ].url );
		await visitor.openPost();
		await visitor.openThread();
		await visitor.page.locator( '#ql-comments .profile-settings' ).click();
		await visitor.page
			.locator(
				'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
			)
			.click();
		const panel = visitor.page.locator( '#ql-gamification' );
		await expect( panel ).toHaveClass( /\bactive\b/ );
		await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
			'aria-busy',
			'false'
		);
		await expect(
			panel.locator( '.ql-gamification__level-badge' )
		).toBeVisible();
		await save( visitor.page, 7 );
	} );

	test( '8: the report dialog', async () => {
		const visitor = members.a;
		await visitor.page.goto( posts[ 0 ].url );
		await visitor.openPost();
		// Another member's comment: its dialog offers a report.
		const [ , text ] = DISCUSSION[ 2 ];
		const { _id: id } = comments.find(
			( candidate ) => candidate.text === text
		);
		await visitor.openCommentMenu( id );
		const dialog = visitor.page.getByRole( 'dialog' );
		await dialog.locator( 'button.report-button' ).click();
		// The member clicks the reason's row, its label.
		const row = dialog
			.locator( 'label.report-option' )
			.filter( { has: visitor.page.locator( 'input[value="spam"]' ) } );
		const reason = row.getByRole( 'radio' );
		await row.click();
		await expect( reason ).toBeChecked();
		await expect(
			dialog.locator( 'button.ql-btn--primary.report-button' )
		).toBeEnabled();
		await save( visitor.page, 8 );
	} );

	test( '9-14: the admin screens', async ( { page } ) => {
		await logIn( page, 'admin' );

		await page.goto( APP_PATH );
		await expect(
			page.locator( `${ ROOT } .recharts-surface` ).first()
		).toBeVisible();
		await save( page, 9 );

		await page.goto( `${ APP_PATH }&tab=posts` );
		await expect(
			page.locator( ROOT ).getByText( POSTS[ 0 ].title )
		).toBeVisible();
		await save( page, 10 );

		const postId = sql(
			`SELECT _id FROM wp_quelora_posts WHERE entity = '${ posts[ 0 ].entity }'`
		);
		await page.goto(
			`${ APP_PATH }&tab=posts&view=comments&post=${ postId }`
		);
		await expect(
			page.locator( ROOT ).getByText( DISCUSSION[ 0 ][ 1 ] )
		).toBeVisible();
		await save( page, 11 );

		await page.goto( `${ APP_PATH }&tab=settings&section=toxicity` );
		await expect(
			page.getByTestId( 'qlc-settings-tab-toxicity' )
		).toBeVisible();
		await save( page, 12 );

		await page.goto( `${ APP_PATH }&tab=gamification&section=overview` );
		await expect(
			page.getByTestId( 'qlc-gamification-overview' )
		).toBeVisible();
		await save( page, 13 );

		await page.goto( `${ APP_PATH }&tab=usage` );
		await expect( page.getByTestId( 'qlc-usage-readers' ) ).toBeVisible();
		await save( page, 14 );
	} );
} );
