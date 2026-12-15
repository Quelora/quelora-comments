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
		const [ first, second ] = posts;

		for ( const key of [ 'a', 'b', 'admin', 'clara', 'omar' ] ) {
			const context = await browser.newContext();
			const visitor = new Visitor(
				context,
				await context.newPage(),
				users[ key ]
			);
			visitor.post = { id: first.id, url: first.url };
			await visitor.logIn();
			members[ key ] = visitor;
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
		// A profile's handle comes from the login, which the global setup fixed (`quelora-e2e-a`); the widget shows the
		// handle, so the screenshots get one made from the member's name.
		for ( const [ key, names ] of Object.entries( PEOPLE ) ) {
			const handle = names.join( '' ).toLowerCase();
			sql(
				`UPDATE wp_quelora_profiles SET name = '${ handle }' WHERE email = '${ users[ key ].login }@example.test'`
			);
		}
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

	test( '2-5: the admin screens', async ( { page } ) => {
		await logIn( page, 'admin' );

		await page.goto( APP_PATH );
		await expect(
			page.locator( `${ ROOT } .recharts-surface` ).first()
		).toBeVisible();
		await save( page, 2 );

		await page.goto( `${ APP_PATH }&tab=posts` );
		await expect(
			page.locator( ROOT ).getByText( POSTS[ 0 ].title )
		).toBeVisible();
		await save( page, 3 );

		const postId = sql(
			`SELECT _id FROM wp_quelora_posts WHERE entity = '${ posts[ 0 ].entity }'`
		);
		await page.goto(
			`${ APP_PATH }&tab=posts&view=comments&post=${ postId }`
		);
		await expect(
			page.locator( ROOT ).getByText( DISCUSSION[ 0 ][ 1 ] )
		).toBeVisible();
		await save( page, 4 );

		await page.goto( `${ APP_PATH }&tab=settings&section=toxicity` );
		await expect(
			page.getByTestId( 'qlc-settings-tab-toxicity' )
		).toBeVisible();
		await save( page, 5 );
	} );

	test( '6: the report dialog', async () => {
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
		await save( visitor.page, 6 );
	} );
} );
