/**
 * Stored markup in comments and member data never runs in the widget (task 6.7, finding R1 of the plan's
 * specs/rich-content.md). A member posts the parser's XSS vectors through the public API: markup hidden from the
 * plugin's tag stripping by a backslash escape or an entity, next to a mention or a link, in a quote and in a fenced
 * code block, and a link that runs into a mention. The author's profile and activity rows are then given a name,
 * given and family name, avatar URL and activity user name holding `"` and markup, as another client or the cloud
 * could store them. A second member reads the thread, the author's profile (with its comment list, whose previews
 * the parser renders), their notifications and a notification toast for an actor with such a name and avatar.
 *
 * Every vector sets `window.__qlcParserXss` if it runs. The test checks that it stays unset, that no element the
 * payloads describe exists in the page, that the payloads show as text, and that the page throws nothing.
 */
import { randomBytes } from 'node:crypto';
import { test, expect } from '@playwright/test';
import {
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

/** An image the site serves itself, so the avatar loads without a request to another host. */
const AVATAR = '/wp-includes/images/w-logo-blue.png';

/** The widget's parts that show comment text and member data. */
const AREAS = [
	'.ql-community-threads',
	'#ql-member-profile-container',
	'#community-ql-notification-list',
	'.ql-toast-container',
];

/** Elements and attributes a payload would add, in those parts (the page itself has scripts). */
const INJECTED = [
	'img[src="x"]',
	...AREAS.flatMap( ( area ) =>
		[
			'script',
			'iframe',
			'[onerror]',
			'[onload]',
			'[onmouseover]',
			'b',
		].map( ( what ) => `${ area } ${ what }` )
	),
].join( ', ' );

/** The author's profile and activity values: each would run or add an element if written into HTML unescaped. */
// Unique to the run (profile names are unique), still breaking out of an attribute: at most 15 characters.
const NAME = `x"><b>${ randomBytes( 2 ).toString( 'hex' ) }</b>`;
const GIVEN_NAME = '<img src=x onerror="window.__qlcParserXss=11">';
const FAMILY_NAME = '" onmouseover="window.__qlcParserXss=12';
const PICTURE = `${ AVATAR }?')"><img src=x onerror="window.__qlcParserXss=13">`;
const ACTIVITY_NAME =
	'x" onload="window.__qlcParserXss=14"><img src=x onerror="window.__qlcParserXss=15">';

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} */
let author;
/** @type {import('./lib/browser.mjs').Visitor} */
let reader;
/** @type {string} The reader's handle, mentioned by the vectors. */
let handle;
/** @type {Object<string, Object>} The vector comments by name. */
const vectors = {};

/**
 * @param {string} value A value for a single-quoted SQL string.
 * @return {string} The value with its quotes doubled.
 */
const quoted = ( value ) => value.replace( /'/g, "''" );

/**
 * Checks the page holds nothing a payload added and ran nothing.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectNothingInjected( page ) {
	await expect( page.locator( INJECTED ) ).toHaveCount( 0 );
	expect(
		await page.evaluate( () => window.__qlcParserXss )
	).toBeUndefined();
}

test.describe( 'stored markup in comments and member data', () => {
	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e parser XSS ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		author = await newMember( browser, `quelora-e2e-xa-${ stamp }` );
		reader = await newMember( browser, `quelora-e2e-xr-${ stamp }` );
		for ( const visitor of [ author, reader ] ) {
			visitor.post = { id: post.id, url: post.url };
		}

		const own = await comment( reader, post.entity, 'A reader’s comment' );
		handle = sql(
			`SELECT name FROM wp_quelora_profiles WHERE author = '${ quoted(
				own.author
			) }'`
		).trim();
		expect( handle ).toMatch( /^[A-Za-z0-9_]{3,15}$/ );

		const texts = {
			url: 'a\\&lt;img src=x onerror=window.__qlcParserXss=1 https://e.example/v1',
			mention: `a\\&lt;img src=x onerror=window.__qlcParserXss=2&gt; @${ handle }`,
			script: 'x \\<script>window.__qlcParserXss=3\\</script> https://e.example/v3',
			svg: `\\&lt;svg onload=window.__qlcParserXss=4\\&gt; @${ handle }`,
			quote: `> a\\&lt;img src=x onerror=window.__qlcParserXss=5 @${ handle }`,
			fence: `\`\`\`\n&lt;img src=x onerror=window.__qlcParserXss=6&gt; @${ handle } https://e.example/v6\n\`\`\``,
			bold: `b\\&lt;b class=ql-e2e-xss&gt;bold\\&lt;/b&gt; https://e.example/v7`,
			urlIntoMention: `https://e.example/@${ handle } x`,
		};
		for ( const [ key, text ] of Object.entries( texts ) ) {
			vectors[ key ] = await comment( author, post.entity, text );
		}

		// Member data as another client or the cloud could store it, after the author's last token.
		const authorId = quoted( vectors.url.author );
		sql(
			`UPDATE wp_quelora_profiles SET name = '${ quoted(
				NAME
			) }', given_name = '${ quoted(
				GIVEN_NAME
			) }', family_name = '${ quoted(
				FAMILY_NAME
			) }', picture = '${ quoted(
				PICTURE
			) }' WHERE author = '${ authorId }'`
		);
		sql(
			`UPDATE wp_quelora_activities SET author_username = '${ quoted(
				ACTIVITY_NAME
			) }', picture = '${ quoted(
				PICTURE
			) }' WHERE author = '${ authorId }'`
		);
	} );

	test.afterEach( () => {
		for ( const visitor of [ author, reader ] ) {
			expect(
				visitor.errors,
				`Errors in the page of ${ visitor.user.login }`
			).toEqual( [] );
			expect(
				visitor.foreignRequests(),
				`Requests of ${ visitor.user.login } to other hosts`
			).toEqual( [] );
		}
	} );

	test.afterAll( async () => {
		await removeMember( author );
		await removeMember( reader );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'the thread shows the vectors as text, with their links and mentions', async () => {
		await reader.openPost();
		await reader.openThread();
		for ( const [ key, made ] of Object.entries( vectors ) ) {
			// Parsed: every vector has a link, a mention or a code block, which only the parser's output holds.
			await expect(
				reader.commentBody( made._id ).locator( 'a, pre' ).first(),
				`The parsed ${ key } vector`
			).toBeAttached();
		}
		await expectNothingInjected( reader.page );

		// With the site's richContent the parser shows what was typed (FIDELITY, plan specs/rich-content.md §13): the
		// backslash escapes the `&`, and the entity shows as the member typed it, not as a `<`.
		await expect( reader.commentBody( vectors.url._id ) ).toContainText(
			'a&lt;img src=x onerror=window.__qlcParserXss=1'
		);
		await expect(
			reader
				.commentBody( vectors.url._id )
				.locator( 'a.ql-link-external[href="https://e.example/v1"]' )
		).toHaveCount( 1 );
		await expect( reader.commentBody( vectors.mention._id ) ).toContainText(
			'a&lt;img src=x onerror=window.__qlcParserXss=2&gt;'
		);
		await expect(
			reader
				.commentBody( vectors.mention._id )
				.locator( `a[data-callback="mention:${ handle }"]` )
		).toHaveCount( 1 );
		await expect(
			reader.commentBody( vectors.quote._id ).locator( 'blockquote' )
		).toContainText( 'a&lt;img src=x onerror=window.__qlcParserXss=5' );
		const fence = reader
			.commentBody( vectors.fence._id )
			.locator( 'pre code' );
		await expect( fence ).toContainText(
			'&lt;img src=x onerror=window.__qlcParserXss=6&gt;'
		);
		// A highlighted code block (D133, on by default) is code: its mention and URL stay text.
		await expect( fence ).toContainText(
			`@${ handle } https://e.example/v6`
		);
		await expect( fence.locator( 'a' ) ).toHaveCount( 0 );
		await expect( reader.commentBody( vectors.bold._id ) ).toContainText(
			'b&lt;b class=ql-e2e-xss&gt;bold&lt;/b&gt;'
		);

		// The link that runs into a mention: with embeds on (D133, the default) `render_markdown` reads the text left
		// to right, so the URL is one link and no mention (plan specs/rich-content.md §4.3). The legacy path (embeds
		// off, the cloud) keeps the output recorded in §3.2: the URL takes `<a` of the mention's anchor, the rest of
		// that anchor is text. Neither adds an element.
		const joined = reader.commentBody( vectors.urlIntoMention._id );
		await expect( joined.locator( 'a' ) ).toHaveCount( 1 );
		await expect( joined.locator( 'a' ) ).toHaveAttribute(
			'href',
			`https://e.example/@${ handle }`
		);
		await expect( joined ).not.toContainText( 'data-callback' );
	} );

	test( 'the author’s profile shows their name, avatar and comment previews as text', async () => {
		await reader.page.reload();
		await reader.openPost();
		await reader.openThread();
		await reader
			.comment( vectors.url._id )
			.locator( '.ql-avatar' )
			.first()
			.click();
		const member = reader.page.locator( '#ql-member-profile-container' );
		await expect( member.locator( '.ql-profile__name' ) ).toContainText(
			NAME
		);
		await expect( member.locator( '.ql-profile__username' ) ).toContainText(
			`${ GIVEN_NAME } ${ FAMILY_NAME }`
		);
		await expect( member.locator( '.ql-profile__avatar' ) ).toHaveAttribute(
			'style',
			/w-logo-blue\.png/
		);

		// The previews are first escaped text, then the parser's HTML: wait for the parsed links.
		const list = member.locator(
			'.ql-profile__content.comments .ql-profile__list'
		);
		await expect(
			list.locator( '.ql-markdown-body a.ql-link-external' ).first()
		).toBeAttached();
		await expect( list ).toContainText(
			'a&lt;img src=x onerror=window.__qlcParserXss=1'
		);
		await expectNothingInjected( reader.page );
	} );

	test( 'the reader’s notifications show the actor as text', async () => {
		await reader.page.reload();
		await reader.openPost();
		await reader.openThread();
		await reader.page
			.locator( '#ql-comment-bar .profile-settings' )
			.click();
		await reader.page
			.locator( '.ql-profile-dropup__item[data-action="activity"]' )
			.click();
		const list = reader.page.locator( '#community-ql-notification-list' );
		const mention = list
			.locator( 'li.ql-notification-item[data-type="mention"]' )
			.first();
		await expect( mention ).toBeVisible();
		await expect( mention.locator( '.ql-notification__actor' ) ).toHaveText(
			ACTIVITY_NAME
		);
		await expectNothingInjected( reader.page );
	} );

	test( 'a notification toast shows the actor’s name as text and only an image URL as the avatar', async () => {
		await reader.page.reload();
		await reader.openPost();
		const name = 'Eve" onload="window.__qlcParserXss=20';
		await reader.page.evaluate(
			( { actorName, picture } ) => {
				const router = window.QueloraApp.Modules.NotificationRouter;
				// As the cloud's server-sent events deliver it.
				for ( const [ id, url ] of [
					[ 'e2e-toast-1', picture ],
					[ 'e2e-toast-2', 'javascript:window.__qlcParserXss=21' ],
				] ) {
					router.dispatch(
						{
							payload: {
								_id: id,
								isNotification: true,
								type: 'reply',
								actor: {
									author: 'e2e-actor',
									name: actorName,
									picture: url,
								},
								preview:
									'<img src=x onerror="window.__qlcParserXss=22">',
								extra: {},
							},
						},
						'sse'
					);
				}
			},
			{ actorName: name, picture: AVATAR }
		);
		const toasts = reader.page.locator( '.ql-toast' );
		await expect( toasts ).toHaveCount( 2 );
		const avatar = toasts.locator( 'img' );
		await expect( avatar ).toHaveCount( 1 );
		await expect( avatar ).toHaveAttribute( 'alt', name );
		await expect( avatar ).toHaveAttribute( 'src', AVATAR );
		await expect
			.poll( () =>
				avatar.evaluate( ( element ) =>
					element.complete ? element.naturalWidth : 0
				)
			)
			.toBeGreaterThan( 0 );
		await expect( toasts.first() ).toContainText( name );
		await expectNothingInjected( reader.page );
	} );
} );
