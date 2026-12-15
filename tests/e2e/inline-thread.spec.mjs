/**
 * The thread in the page on desktop (task 11.5, decision D146, plan specs/inline-thread.md §13 item 6).
 *
 * The administrator chooses "Show comments: in the page on desktop" in Settings → General. At desktop widths the
 * active post's thread then replaces the server-rendered latest comments in the page container the anchor prints
 * (`[data-quelora-inline-thread="post-{ID}"]`), without shrinking it; the comment button and the `#QUELORA-*` links
 * scroll the page to it; the comment bar, replies and the quote tool work there. Mobile widths and listings keep the
 * drawer, a resize across the breakpoint moves the thread, and with the setting off nothing changes. The layout shift
 * is measured against the budget of the spec's §11 and recorded (`inline-thread-cls.json` in the test's output and
 * an annotation), and the thread is captured in light and dark on the default block theme and the classic themes
 * the site has (Twenty Twenty-Five, Twenty Twenty-One, Astra, GeneratePress); with `QUELORA_E2E_SCREENSHOTS` set to
 * a folder, the captures are copied there too.
 *
 * The setting, the theme and the run's listing are the site's, so every test is `@global-state`; the setting and
 * the theme are put back afterwards. The posts and the member are this file's own.
 */
import { copyFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn } from './lib/admin.mjs';
import { API_PATH, Visitor } from './lib/browser.mjs';
import { newMember, newPost, removeMember } from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The spec's desktop and mobile viewports (§13 item 6). */
const DESKTOP = { width: 1280, height: 800 };
const MOBILE = { width: 375, height: 812 };

const ROOT = '#ql-inline-root';
const TITLE = '#ql-inline-title';
/** The box's root comments, its bounded list and the line under it. */
const COMMENTS = `${ ROOT } .ql-box__items > .ql-box__comment`;
const LIST_BOX = `${ ROOT } .ql-box__list`;
const SUMMARY = `${ ROOT } .ql-box__summary`;
/** Every element of the box: none outside the page mode. */
const ANY_BOX = '#ql-inline-root, [class*="ql-box"]';
const LIST = '.quelora-recent-comments';
const OPEN_DRAWER = '#ql-comments.active';
const ACTIVE = '[data-quelora-inline-state="active"]';

/** Comments of the long post: one page of 15 and a second one, and more than the 10 the server renders. */
const LONG_COMMENTS = 20;

/** The site settings store, through WP-CLI. */
const STORE =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher(' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() ) ) )';

/**
 * The stored "Show comments" value.
 *
 * @return {string} `drawer` or `inline_desktop`.
 */
function display() {
	return wp( [ 'eval', `echo ${ STORE }->load()->thread()->display();` ] );
}

/**
 * Saves "Show comments" as the settings screen does in cloud mode (the module alone).
 *
 * @param {string} value `drawer` or `inline_desktop`.
 */
function setDisplay( value ) {
	wp( [
		'eval',
		`${ STORE }->saveThread( [ 'display' => '${ value }' ] );`,
	] );
}

/**
 * Posts comments (or replies) as a member, with one token, slower than the strict write limit (10 in 2 s).
 *
 * @param {Visitor}  member The member, logged in.
 * @param {string}   entity The post's entity.
 * @param {string[]} texts  The texts, oldest first.
 * @param {?string}  parent The comment replied to, or null.
 * @return {Promise<Object[]>} The comments the API created.
 */
async function post( member, entity, texts, parent = null ) {
	const { data } = await member.mint();
	const clientId = wp( [ 'option', 'get', 'quelora_client_id' ] );
	const created = [];
	for ( const text of texts ) {
		const answer = await member.page.evaluate(
			async ( { url, token, client, body } ) => {
				const response = await window.fetch( url, {
					method: 'POST',
					headers: {
						Authorization: `Bearer ${ token }`,
						'Content-Type': 'application/json',
						'X-Client-Id': client,
					},
					body: JSON.stringify( { text: body } ),
				} );
				return { status: response.status, body: await response.json() };
			},
			{
				url: `${ API_PATH }comments/${ entity }/comment${
					parent ? `/${ parent }/reply` : ''
				}`,
				token: data.token,
				client: clientId,
				body: text,
			}
		);
		expect( answer.status ).toBe( 201 );
		created.push( answer.body.comment );
		await member.page.waitForTimeout( 250 );
	}
	return created;
}

/**
 * A post of this file, with its permalink.
 *
 * @param {string} label      Part of the title.
 * @param {number} paragraphs Paragraphs of synthetic text before the comments.
 * @return {Object} `{ id, title, entity, url }`.
 */
function article( label, paragraphs ) {
	const made = newPost(
		`Quelora e2e inline thread ${ label } ${ Date.now() }`,
		paragraphs
	);
	made.url = wp( [ 'eval', `echo get_permalink( ${ made.id } );` ] );
	return made;
}

/**
 * Waits until the comments box shows in the page container: taken over, its first page rendered.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function waitForInline( page ) {
	await expect( page.locator( ACTIVE ) ).toHaveCount( 1 );
	await expect( page.locator( ROOT ) ).toBeVisible();
	await expect(
		page.locator( `${ COMMENTS }, ${ ROOT } .ql-box__empty` ).first()
	).toBeVisible();
	await expect( page.locator( LIST_BOX ) ).toHaveAttribute(
		'aria-busy',
		'false'
	);
}

/**
 * A comment of the box, by id (a reply too).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          id   The comment's id.
 * @return {import('@playwright/test').Locator} Its article.
 */
function boxComment( page, id ) {
	return page.locator(
		`${ ROOT } .ql-box__comment[data-comment-id="${ id }"]`
	);
}

/**
 * Publishes from a composer of the box and returns the comment the API created.
 *
 * @param {import('@playwright/test').Page}    page     The page.
 * @param {import('@playwright/test').Locator} composer The composer.
 * @param {string}                             text     The text.
 * @return {Promise<Object>} The `comment` of the 201 response.
 */
async function publish( page, composer, text ) {
	const field = composer.locator( '.ql-box__field' );
	await field.click();
	await field.fill( text );
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( answer ) =>
				answer.request().method() === 'POST' &&
				/\/comments\/[^/]+\/comment(\/[^/]+\/reply)?$/.test(
					answer.url()
				)
		),
		composer.locator( '.ql-box__publish' ).click(),
	] );
	expect( response.status() ).toBe( 201 );
	return ( await response.json() ).comment;
}

/**
 * Scrolls down the page in steps, as a reader with a mouse wheel does, until the element is on screen.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector The element.
 * @param {number}                          pause    Milliseconds between two 300 px steps: 120 skims the page at
 *                                                   about 2,500 px/s, 300 reads it at about 1,000 px/s.
 */
async function scrollTo( page, selector, pause = 120 ) {
	await page.mouse.move( DESKTOP.width / 2, DESKTOP.height / 2 );
	for ( let step = 0; step < 120; step++ ) {
		const box = await page.locator( selector ).first().boundingBox();
		const height = page.viewportSize().height;
		if ( box && box.y < height * 0.5 ) {
			return;
		}
		await page.mouse.wheel( 0, 300 );
		await page.waitForTimeout( pause );
	}
	throw new Error( `${ selector } never came on screen.` );
}

/**
 * The top of an element relative to the viewport, once it no longer moves (smooth scrolling).
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector The element.
 * @return {Promise<number>} Its top, in CSS pixels.
 */
async function settledTop( page, selector ) {
	let previous = Number.NaN;
	for ( let i = 0; i < 40; i++ ) {
		const top = await page
			.locator( selector )
			.first()
			.evaluate( ( node ) => node.getBoundingClientRect().top );
		if ( Math.abs( top - previous ) < 0.5 ) {
			return top;
		}
		previous = top;
		await page.waitForTimeout( 100 );
	}
	return previous;
}

/** Records every layout shift without recent input, from the page's first script (spec §11), with what moved. */
function observeShifts() {
	window.__qlShifts = [];
	window.__qlShiftSources = [];
	const describe = ( node ) => {
		if ( ! node || ! node.nodeName ) {
			return '?';
		}
		const id = node.id ? `#${ node.id }` : '';
		const classes =
			typeof node.className === 'string' && node.className.trim()
				? `.${ node.className.trim().split( /\s+/ ).join( '.' ) }`
				: '';
		return `${ node.nodeName.toLowerCase() }${ id }${ classes }`;
	};
	new window.PerformanceObserver( ( list ) =>
		list.getEntries().forEach( ( entry ) => {
			if ( entry.hadRecentInput ) {
				return;
			}
			window.__qlShifts.push( entry.value );
			window.__qlShiftSources.push( {
				value: Number( entry.value.toFixed( 5 ) ),
				at: Math.round( entry.startTime ),
				active: Boolean(
					document.querySelector(
						'[data-quelora-inline-state="active"]'
					)
				),
				sources: ( entry.sources || [] ).map(
					( source ) =>
						`${ describe( source.node ) } ${ Math.round(
							source.previousRect.y
						) }→${ Math.round( source.currentRect.y ) }`
				),
			} );
		} )
	).observe( { type: 'layout-shift', buffered: true } );
}

/**
 * The layout shift of a page, once its network has been idle.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<number>} The sum of its shifts.
 */
async function cls( page ) {
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 500 );
	const { total, sources } = await page.evaluate( () => ( {
		total: window.__qlShifts.reduce( ( sum, value ) => sum + value, 0 ),
		sources: window.__qlShiftSources,
	} ) );
	if ( sources.length > 0 ) {
		// eslint-disable-next-line no-console
		console.log( `layout shifts ${ JSON.stringify( sources ) }` );
	}
	return total;
}

/**
 * A fresh anonymous browser at desktop size that records layout shifts.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @return {Promise<Object>} `{ context, page }`.
 */
async function shiftRecorder( browser ) {
	const context = await browser.newContext( {
		viewport: DESKTOP,
		locale: 'en-US',
	} );
	await context.addInitScript( observeShifts );
	return { context, page: await context.newPage() };
}

test.describe( 'the thread in the page on desktop', GLOBAL_STATE, () => {
	/** The long post (comments below the first screen), the short one and the empty one. */
	let long;
	let short;
	let empty;
	/** The long post's comments, oldest first, and a reply to an older one. */
	let comments;
	let reply;
	let member;
	let before;

	test.beforeAll( async ( { browser } ) => {
		test.setTimeout( 180 * 1000 );
		// Run again in a new worker after a failure: `before` is then the value afterAll put back.
		before = display();
		setDisplay( 'inline_desktop' );
		long = article( 'long', 8 );
		short = article( 'short', 0 );
		empty = article( 'empty', 0 );
		member = await newMember(
			browser,
			`quelora-e2e-inline-${ Date.now() }`
		);
		comments = await post(
			member,
			long.entity,
			Array.from(
				{ length: LONG_COMMENTS },
				( _, i ) =>
					`Inline thread comment number ${
						i + 1
					}, a sentence long enough to wrap once on a phone.`
			)
		);
		// An older comment, on the thread's second page: its link loads the list from it.
		[ reply ] = await post(
			member,
			long.entity,
			[ 'A reply to an older comment, reached by its link.' ],
			comments[ 2 ]._id
		);
		await post( member, short.entity, [
			'The first comment of the short post.',
			'The second comment of the short post.',
			'The third comment of the short post.',
		] );
	} );

	test.afterAll( async () => {
		if ( before ) {
			setDisplay( before );
		}
		await removeMember( member );
		for ( const made of [ long, short, empty ] ) {
			if ( made ) {
				wp( [ 'post', 'delete', String( made.id ), '--force' ] );
			}
		}
	} );

	test( "the administrator chooses it in Settings → General, with the box's height, and the page gets the container and the switch", async ( {
		page,
		request,
	} ) => {
		setDisplay( 'drawer' );
		await logIn( page, 'admin' );
		await page.goto( `${ APP_PATH }&tab=settings&section=general` );
		const drawer = page.getByTestId( 'qlc-settings-thread-display-drawer' );
		const inline = page.getByTestId(
			'qlc-settings-thread-display-inline_desktop'
		);
		const height = page.getByTestId( 'qlc-settings-thread-max-height' );
		await expect( drawer ).toBeChecked();
		await expect( height ).toHaveCount( 0 );
		await expect(
			page.getByTestId( 'qlc-settings-thread-display' )
		).toContainText(
			'Mobile screens always use the panel; on post listings, the comment button opens the post.'
		);
		await page.goto( `${ APP_PATH }&tab=settings&section=entity` );
		const goTo = page.getByTestId( 'qlc-entity-goto' );
		await expect( goTo ).toBeEnabled();
		const savedGoTo = await goTo.isChecked();
		await page.goto( `${ APP_PATH }&tab=settings&section=general` );
		await inline.check();
		// The box's maximum height shows with the page mode: 640 by default, 360 to 1200.
		await expect( height ).toHaveValue( '640' );
		await height.fill( '800' );
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
			'Settings saved.'
		);
		await page.reload();
		await expect( inline ).toBeChecked();
		await expect( height ).toHaveValue( '800' );
		expect( display() ).toBe( 'inline_desktop' );
		// "Navigate to Entity" is on and locked while the thread is in the page; the saved value is kept.
		await page.goto( `${ APP_PATH }&tab=settings&section=entity` );
		await expect( goTo ).toBeChecked();
		await expect( goTo ).toBeDisabled();
		await expect( page.getByTestId( 'qlc-entity-goto-help' ) ).toHaveText(
			'On while comments are shown in the page on desktop, so listings open the post.'
		);

		const html = await ( await request.get( long.url ) ).text();
		expect( html ).toContain(
			`<div class="quelora-inline-thread" data-quelora-inline-thread="post-${ long.id }"><section class="quelora-recent-comments">`
		);
		const config = JSON.parse(
			html.match( /window\.QUELORA_CONFIG = (\{.*?\});\n/ )[ 1 ]
		);
		expect( config.bootstrapConfig.thread ).toEqual( {
			inlineDesktop: true,
			inlineMaxHeight: 800,
		} );
		expect( config.overrides.entityConfig.goTo ).toBe( true );
		expect( config.bootstrapConfig.entityConfig.goTo === true ).toBe(
			savedGoTo
		);
		// An empty list: the container is printed empty.
		const blank = await ( await request.get( empty.url ) ).text();
		expect( blank ).toContain(
			`<div class="quelora-inline-thread" data-quelora-inline-thread="post-${ empty.id }"></div>`
		);
		expect( blank ).toContain(
			'@media (scripting:enabled) and (max-width:768px){.quelora-recent-comments{display:none}}'
		);

		// Back to the default height for the other tests.
		await page.goto( `${ APP_PATH }&tab=settings&section=general` );
		await height.fill( '640' );
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
			'Settings saved.'
		);
	} );

	test( 'desktop: the box replaces the server-rendered comments; its list is bounded and loads more inside, never with the page', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		visitor.post = long;
		const { page } = visitor;
		await page.goto( long.url );

		// Visible from the first paint at desktop widths: its space is taken before the widget runs.
		const container = page.locator(
			`[data-quelora-inline-thread="post-${ long.id }"]`
		);
		await expect( container.locator( LIST ) ).toBeVisible();
		await expect( page.locator( ACTIVE ) ).toHaveCount( 0 );

		await scrollTo( page, '[data-entity-anchor]' );
		await visitor.waitForBar();
		await waitForInline( page );
		await expect( page.locator( LIST ) ).toBeHidden();
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		const total = LONG_COMMENTS + 1;
		await expect( page.locator( TITLE ) ).toHaveText(
			`${ total } comments`
		);
		await expect(
			page.locator(
				`${ ROOT } .ql-box__sort-option[aria-pressed="true"]`
			)
		).toHaveText( 'Newest' );
		// A guest: the prompt to log in instead of the composer.
		await expect(
			page.locator( `${ ROOT } .ql-box__guest` )
		).toBeVisible();
		await expect( page.locator( `${ ROOT } .ql-box__field` ) ).toHaveCount(
			0
		);
		// The drawer's thread view stays in the drawer.
		await expect(
			page.locator( '#ql-comments #ql-thread-view' )
		).toHaveCount( 1 );

		const roots = page.locator( COMMENTS );
		await expect( roots ).toHaveCount( 15 );
		await expect( roots.first() ).toContainText(
			`Inline thread comment number ${ LONG_COMMENTS },`
		);
		const list = page.locator( LIST_BOX );
		const bounds = await list.evaluate( ( node ) => ( {
			maxHeight: window.getComputedStyle( node ).maxHeight,
			overflowY: window.getComputedStyle( node ).overflowY,
			height: node.clientHeight,
			content: node.scrollHeight,
		} ) );
		expect( bounds.maxHeight ).toBe( '640px' );
		expect( bounds.overflowY ).toBe( 'auto' );
		expect( bounds.height ).toBeLessThanOrEqual( 640 );
		expect( bounds.content ).toBeGreaterThan( bounds.height );
		await expect( page.locator( SUMMARY ) ).toHaveText(
			`Showing 15 of ${ total }`
		);

		// The page's own scroll, down to the footer, loads nothing.
		await page.mouse.move( DESKTOP.width / 2, 40 );
		for ( let i = 0; i < 8; i++ ) {
			await page.evaluate( () =>
				window.scrollTo( 0, document.documentElement.scrollHeight )
			);
			await page.waitForTimeout( 250 );
		}
		await page.waitForTimeout( 1000 );
		await expect( roots ).toHaveCount( 15 );

		// The box's own scroll loads the next page from inside it.
		await list.evaluate( ( node ) =>
			node.scrollIntoView( { block: 'center' } )
		);
		for (
			let i = 0;
			i < 20 && ( await roots.count() ) < LONG_COMMENTS;
			i++
		) {
			await list.evaluate( ( node ) => {
				node.scrollTop = node.scrollHeight;
			} );
			await page.waitForTimeout( 300 );
		}
		await expect( roots ).toHaveCount( LONG_COMMENTS );
		await expect( roots.last() ).toContainText(
			'Inline thread comment number 1,'
		);
		await expect( page.locator( SUMMARY ) ).toHaveText(
			`Showing ${ total } of ${ total }`
		);
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		expect( visitor.errors ).toEqual( [] );
		expect( visitor.foreignRequests() ).toEqual( [] );
		await visitor.close();
	} );

	test( 'desktop: the comment button scrolls to the box and focuses its heading', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		visitor.post = long;
		const { page } = visitor;
		await visitor.openPost();
		await page.evaluate( () => window.scrollTo( 0, 0 ) );
		await page.waitForTimeout( 300 );

		await visitor
			.bar()
			.locator( '[data-interaction-type="comment"]' )
			.click();

		await expect( page.locator( TITLE ) ).toBeFocused();
		await waitForInline( page );
		const top = await settledTop( page, ROOT );
		expect( top ).toBeGreaterThanOrEqual( 0 );
		expect( top ).toBeLessThan( 150 );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		await visitor.close();
	} );

	test( 'anchors: #QUELORA-E scrolls to the box, #QUELORA-Q loads the box to the comment, a reply link to the reply', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		const { page } = visitor;

		await page.goto( `${ long.url }#QUELORA-E-${ long.entity }` );
		await waitForInline( page );
		await expect( page.locator( TITLE ) ).toBeFocused();
		const top = await settledTop( page, ROOT );
		expect( top ).toBeGreaterThanOrEqual( 0 );
		expect( top ).toBeLessThan( 150 );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );

		// An older comment, on the second page: the box starts at it, scrolls its list to it and marks it.
		const older = comments[ 2 ]._id;
		await page.goto( 'about:blank' );
		await page.goto(
			`${ long.url }#QUELORA-Q-${ long.entity }-${ older }`
		);
		await waitForInline( page );
		const linked = boxComment( page, older );
		await expect( linked ).toBeVisible();
		await expect( linked ).toBeInViewport();
		await expect( linked ).toBeFocused();
		await expect(
			page.locator( `${ ROOT } .ql-box__anchored` )
		).toContainText( 'Show all comments' );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		// "Show all comments" goes back to the first page.
		await page.locator( `${ ROOT } .ql-box__show-all` ).click();
		await expect( page.locator( COMMENTS ).first() ).toContainText(
			`Inline thread comment number ${ LONG_COMMENTS },`
		);

		await page.goto( 'about:blank' );
		await page.goto(
			`${ long.url }#QUELORA-Q-${ long.entity }-${ older }-${ reply._id }`
		);
		await waitForInline( page );
		const replied = boxComment( page, older ).locator(
			`.ql-box__comment[data-comment-id="${ reply._id }"]`
		);
		await expect( replied ).toBeVisible();
		await expect( replied ).toBeInViewport();
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		expect( visitor.errors ).toEqual( [] );
		await visitor.close();
	} );

	test( 'a member comments, replies in line, likes, edits and sorts in the box; a guest is offered the login', async ( {
		browser,
	} ) => {
		const { page } = member;
		member.errors.length = 0;
		await page.setViewportSize( DESKTOP );
		member.post = short;
		await page.goto( short.url );
		await scrollTo( page, '[data-entity-anchor]' );
		await member.waitForBar();
		await waitForInline( page );

		// The composer on top: one line that opens into the full composer.
		const composer = page.locator(
			`${ ROOT } .ql-box__compose .ql-box__composer`
		);
		await expect( composer.locator( '.ql-box__field' ) ).toHaveAttribute(
			'placeholder',
			'Write a comment…'
		);
		await expect( composer.locator( '.ql-box__publish' ) ).toBeHidden();
		await composer.locator( '.ql-box__field' ).click();
		await expect( composer ).toHaveClass( /ql-box__composer--open/ );
		await expect( composer.locator( '.ql-box__publish' ) ).toBeVisible();

		// A published comment comes first.
		const made = await publish(
			page,
			composer,
			'A comment written in the box.'
		);
		await expect( page.locator( COMMENTS ).first() ).toHaveAttribute(
			'data-comment-id',
			made._id
		);
		await expect( page.locator( TITLE ) ).toHaveText( '4 comments' );
		await expect( composer.locator( '.ql-box__field' ) ).toHaveValue( '' );

		const own = boxComment( page, made._id );
		// Like, with its count.
		const like = own.locator(
			':scope > .ql-box__main > .ql-box__actions .ql-box__like'
		);
		await like.click();
		await expect( like ).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( like ).toContainText( '1' );

		// The menu: the drawer's actions for one's own comment; edit in place (before any reply, as in the drawer).
		await own
			.locator(
				':scope > .ql-box__main > .ql-box__meta .ql-box__menu-button'
			)
			.click();
		const menu = own.locator(
			':scope > .ql-box__main > .ql-box__meta .ql-box__menu'
		);
		await expect(
			menu.getByRole( 'menuitem', { name: 'Edit' } )
		).toBeVisible();
		await expect(
			menu.getByRole( 'menuitem', { name: 'Delete' } )
		).toBeVisible();
		await menu.getByRole( 'menuitem', { name: 'Edit' } ).click();
		const edit = own.locator( '.ql-box__edit .ql-box__composer' );
		await expect( edit.locator( '.ql-box__field' ) ).toHaveValue(
			'A comment written in the box.'
		);
		await edit
			.locator( '.ql-box__field' )
			.fill( 'A comment edited in the box.' );
		await edit.locator( '.ql-box__publish' ).click();
		await expect(
			own.locator( ':scope > .ql-box__main > .ql-box__text' )
		).toContainText( 'A comment edited in the box.' );

		// Reply opens a composer under the comment; the reply shows indented, "in reply to" its author.
		await own
			.locator(
				':scope > .ql-box__main > .ql-box__actions .ql-box__reply'
			)
			.click();
		const replyComposer = own.locator(
			'.ql-box__reply-slot .ql-box__composer'
		);
		await expect( replyComposer.locator( '.ql-box__field' ) ).toBeFocused();
		const answer = await publish(
			page,
			replyComposer,
			'A reply written in the box.'
		);
		expect( answer.root ).toBe( made._id );
		const replied = own.locator(
			`.ql-box__replies .ql-box__comment[data-comment-id="${ answer._id }"]`
		);
		await expect( replied ).toBeVisible();
		await expect( replied.locator( '.ql-box__reply-to' ) ).toContainText(
			'in reply to'
		);
		await expect(
			own.locator( '.ql-box__reply-slot .ql-box__composer' )
		).toHaveCount( 0 );

		// As in the drawer, a comment with replies can no longer be edited.
		await own
			.locator(
				':scope > .ql-box__main > .ql-box__meta .ql-box__menu-button'
			)
			.click();
		await expect(
			menu.getByRole( 'menuitem', { name: 'Delete' } )
		).toBeVisible();
		await expect(
			menu.getByRole( 'menuitem', { name: 'Edit' } )
		).toHaveCount( 0 );
		await page.keyboard.press( 'Escape' );
		await expect( menu ).toBeHidden();

		// Oldest first: the post's first comment leads.
		await page
			.locator( `${ ROOT } .ql-box__sort-option[data-sort="oldest"]` )
			.click();
		await expect(
			page.locator( `${ ROOT } .ql-box__sort-option[data-sort="oldest"]` )
		).toHaveAttribute( 'aria-pressed', 'true' );
		await expect( page.locator( COMMENTS ).first() ).toContainText(
			'The first comment of the short post.'
		);
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		expect( member.errors ).toEqual( [] );

		// A guest: log in through WordPress's login, coming back to the post (no registration on this site).
		const guest = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		guest.post = short;
		await guest.page.goto( short.url );
		await scrollTo( guest.page, '[data-entity-anchor]' );
		await waitForInline( guest.page );
		await expect(
			guest.page.locator( `${ ROOT } .ql-box__guest` )
		).toContainText( 'Log in to comment and reply.' );
		await expect(
			guest.page.locator( `${ ROOT } .ql-box__register` )
		).toHaveCount( 0 );
		await guest.page.locator( `${ ROOT } .ql-box__login` ).click();
		await guest.page.waitForURL( /\/wp-login\.php\?.*redirect_to=/ );
		expect(
			decodeURIComponent(
				new URL( guest.page.url() ).searchParams.get( 'redirect_to' )
			)
		).toContain( short.url.split( '#' )[ 0 ] );
		await guest.close();
	} );

	test( 'mobile: the drawer opens from the bar and the page has no box', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: MOBILE,
			isMobile: true,
			hasTouch: true,
		} );
		visitor.post = long;
		const { page } = visitor;
		await page.goto( long.url );
		// Hidden from the first paint at mobile widths, as before.
		await expect( page.locator( LIST ) ).toBeHidden();

		await visitor.openPost();
		await visitor.openThread();

		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 1 );
		await expect(
			page.locator( '#ql-comments #ql-thread-view' )
		).toHaveCount( 1 );
		await expect( page.locator( ANY_BOX ) ).toHaveCount( 0 );
		await expect( page.locator( ACTIVE ) ).toHaveCount( 0 );
		expect( visitor.errors ).toEqual( [] );
		await visitor.close();
	} );

	test( 'listing: no container is printed, and the comment button opens the post landing on the box', async ( {
		browser,
		request,
	} ) => {
		const search = `/?s=${ encodeURIComponent( long.title ) }`;
		const html = await ( await request.get( search ) ).text();
		expect( html ).toContain( `data-entity-anchor="post-${ long.id }"` );
		expect( html ).not.toContain( 'data-quelora-inline-thread' );
		const anchor = `[data-entity-anchor="post-${ long.id }"]`;
		const button = `${ anchor } .ql-interaction [data-interaction-type="comment"]`;
		const permalink = long.url.split( '#' )[ 0 ];

		// Desktop: the post, scrolled to its box with the heading focused (spec §7.3, §10).
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		const { page } = visitor;
		await page.goto( search );
		await page.locator( anchor ).scrollIntoViewIfNeeded();
		await expect(
			page.locator(
				`${ anchor } .ql-deterministic[data-entity-ready="true"]`
			)
		).toHaveCount( 1 );
		await page.locator( button ).click();
		await page.waitForURL( ( url ) => url.href.startsWith( permalink ) );
		await waitForInline( page );
		await expect( page.locator( TITLE ) ).toBeFocused();
		const top = await settledTop( page, ROOT );
		expect( top ).toBeGreaterThanOrEqual( 0 );
		expect( top ).toBeLessThan( 150 );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		expect( visitor.errors ).toEqual( [] );
		await visitor.close();

		// Mobile: the post, with its thread in the drawer.
		const phone = await Visitor.create( browser, null, {
			viewport: MOBILE,
			isMobile: true,
			hasTouch: true,
		} );
		await phone.page.goto( search );
		await phone.page.locator( anchor ).scrollIntoViewIfNeeded();
		await expect(
			phone.page.locator(
				`${ anchor } .ql-deterministic[data-entity-ready="true"]`
			)
		).toHaveCount( 1 );
		await phone.page.locator( button ).click();
		await phone.page.waitForURL( ( url ) =>
			url.href.startsWith( permalink )
		);
		await expect( phone.page.locator( OPEN_DRAWER ) ).toHaveCount( 1 );
		await expect(
			phone.page.locator( '#ql-comments #ql-input' )
		).toBeVisible();
		await expect( phone.page.locator( ANY_BOX ) ).toHaveCount( 0 );
		expect( phone.errors ).toEqual( [] );
		await phone.close();
	} );

	test( 'listing: a click on the comment button before the bar is drawn still opens the post', async ( {
		browser,
	} ) => {
		// The stats held back: the bar stays the loading placeholder, which has no handlers of its own, while the
		// reader clicks it. The click must not be lost once the bar is drawn (widget #61).
		const search = `/?s=${ encodeURIComponent( long.title ) }`;
		const anchor = `[data-entity-anchor="post-${ long.id }"]`;
		const permalink = long.url.split( '#' )[ 0 ];
		for ( const options of [
			{ viewport: DESKTOP },
			{ viewport: MOBILE, isMobile: true, hasTouch: true },
		] ) {
			const visitor = await Visitor.create( browser, null, options );
			const { page, context } = visitor;
			let release;
			const held = new Promise( ( done ) => ( release = done ) );
			await context.route(
				( url ) => url.pathname.startsWith( API_PATH + 'posts/stats' ),
				async ( route ) => {
					await held;
					await route.continue();
				}
			);
			await page.goto( search );
			// The widget starts when the post comes into view.
			await page.locator( anchor ).scrollIntoViewIfNeeded();
			const bar = page.locator( `${ anchor } .ql-interaction` );
			await expect(
				bar.locator( '.ql-interaction--skeleton' ).first()
			).toBeAttached();
			await bar.locator( '[data-interaction-type="comment"]' ).click();
			expect( page.url() ).not.toContain( permalink );
			release();
			await page.waitForURL( ( url ) =>
				url.href.startsWith( permalink )
			);
			if ( options.isMobile ) {
				await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 1 );
			} else {
				await waitForInline( page );
				await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
			}
			expect( visitor.errors ).toEqual( [] );
			await visitor.close();
		}
	} );

	test( 'listing: sharing a post still shares the post (D75)', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		// A recording navigator.share, as listing.spec.mjs does.
		await visitor.context.addInitScript( () => {
			window.__queloraShared = [];
			Object.defineProperty( navigator, 'share', {
				configurable: true,
				value: async ( data ) => {
					window.__queloraShared.push( data );
				},
			} );
		} );
		const { page } = visitor;
		await page.goto( `/?s=${ encodeURIComponent( long.title ) }` );
		const anchor = page.locator(
			`[data-entity-anchor="post-${ long.id }"]`
		);
		// The search template shows the whole post: the anchor is below the first screen.
		await anchor.scrollIntoViewIfNeeded();
		await expect(
			anchor.locator( '.ql-deterministic[data-entity-ready="true"]' )
		).toHaveCount( 1 );
		await expect(
			anchor.locator( '.ql-interaction--skeleton' )
		).toHaveCount( 0 );
		await anchor.locator( '[data-interaction-type="share"]' ).click();
		await expect
			.poll( () => page.evaluate( () => window.__queloraShared ) )
			.toHaveLength( 1 );
		const [ shared ] = await page.evaluate( () => window.__queloraShared );
		expect( shared.url ).toBe(
			`${ long.url.split( '#' )[ 0 ] }#QUELORA-E-${ long.entity }`
		);
		await expect( page ).toHaveURL( /\/\?s=/ );
		await visitor.close();
	} );

	test( 'resize: 1280 → 375 → 1280 takes the box down for the drawer and back', async ( {
		browser,
	} ) => {
		const visitor = await Visitor.create( browser, null, {
			viewport: DESKTOP,
		} );
		visitor.post = long;
		const { page } = visitor;
		await visitor.openPost();
		await waitForInline( page );

		await page.setViewportSize( MOBILE );
		await expect( page.locator( ANY_BOX ) ).toHaveCount( 0 );
		await expect( page.locator( ACTIVE ) ).toHaveCount( 0 );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		await expect( page.locator( LIST ) ).toBeHidden();

		await visitor
			.bar()
			.locator( '[data-interaction-type="comment"]' )
			.click();
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 1 );
		await expect( page.locator( '#ql-comments #ql-input' ) ).toBeVisible();

		await page.setViewportSize( DESKTOP );
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 0 );
		await waitForInline( page );
		await expect( page.locator( ROOT ) ).toBeInViewport();
		expect( visitor.errors ).toEqual( [] );
		await visitor.close();
	} );

	test( 'the layout shift stays within the budget of the spec (§11)', async ( {
		browser,
	}, testInfo ) => {
		const measured = {};

		// The container below the first viewport; the reader scrolls to it, at a reading pace (asserted) and
		// skimming the page as fast as a wheel goes (recorded: the thread may then render on screen).
		const container = `[data-quelora-inline-thread="post-${ long.id }"]`;
		let context;
		let page;
		for ( const [ key, pause ] of [
			[ 'scrolled', 300 ],
			[ 'skimmed', 120 ],
		] ) {
			( { context, page } = await shiftRecorder( browser ) );
			await page.goto( long.url );
			await page.waitForLoadState( 'load' );
			await scrollTo( page, container, pause );
			await waitForInline( page );
			measured[ key ] = await cls( page );
			await context.close();
		}

		// A deep link to the thread.
		( { context, page } = await shiftRecorder( browser ) );
		await page.goto( `${ long.url }#QUELORA-E-${ long.entity }` );
		await waitForInline( page );
		measured.deepLink = await cls( page );
		await context.close();

		// A short post whose container is in the first viewport.
		( { context, page } = await shiftRecorder( browser ) );
		await page.goto( short.url );
		await waitForInline( page );
		measured.shortPost = await cls( page );
		await context.close();

		writeFileSync(
			testInfo.outputPath( 'inline-thread-cls.json' ),
			JSON.stringify( measured, null, 2 )
		);
		testInfo.annotations.push( {
			type: 'cls',
			description: JSON.stringify( measured ),
		} );
		// eslint-disable-next-line no-console
		console.log( `inline thread CLS ${ JSON.stringify( measured ) }` );
		expect( measured.scrolled ).toBeLessThanOrEqual( 0.01 );
		expect( measured.skimmed ).toBeLessThan( 0.1 );
		expect( measured.deepLink ).toBeLessThanOrEqual( 0.05 );
		expect( measured.shortPost ).toBeLessThanOrEqual( 0.05 );
	} );

	test( 'screenshots of the box in light, dark and right to left on the default block theme and the classic themes', async ( {
		browser,
	}, testInfo ) => {
		test.setTimeout( 300 * 1000 );
		const wanted = [
			'twentytwentyfive',
			'twentytwentyone',
			'twentytwenty',
			'astra',
			'generatepress',
		];
		const installed = wp( [ 'theme', 'list', '--field=name' ] )
			.split( '\n' )
			.map( ( name ) => name.trim() );
		const available = wanted.filter( ( name ) =>
			installed.includes( name )
		);
		for ( const name of wanted ) {
			if ( ! available.includes( name ) ) {
				testInfo.annotations.push( {
					type: 'skipped theme',
					description: `${ name } is not installed`,
				} );
			}
		}
		// The minimum-version site (WordPress 6.6) bundles none of these themes, and the suite installs none:
		// there is nothing to capture there, and the active theme is left alone.
		test.skip(
			available.length === 0,
			`none of the screenshot themes is installed (${ wanted.join(
				', '
			) })`
		);
		const theme = wp( [
			'theme',
			'list',
			'--status=active',
			'--field=name',
		] );
		const folder = process.env.QUELORA_E2E_SCREENSHOTS
			? resolve( process.env.QUELORA_E2E_SCREENSHOTS )
			: null;
		if ( folder ) {
			mkdirSync( folder, { recursive: true } );
		}
		const minHeight = Number(
			wp( [
				'eval',
				'echo \\Quelora\\Comments\\Frontend\\AnchorPlacement::INLINE_MIN_HEIGHT;',
			] )
		);
		const capture = async ( name, page ) => {
			const file = testInfo.outputPath( `inline-box-${ name }.png` );
			await page.screenshot( { path: file } );
			if ( folder ) {
				copyFileSync(
					file,
					join( folder, `inline-box-${ name }.png` )
				);
			}
			return file;
		};
		const taken = [];
		try {
			for ( const name of available ) {
				wp( [ 'theme', 'activate', name ] );
				const cases = [
					[ 'light', false ],
					[ 'dark', false ],
				];
				if ( name === available[ 0 ] ) {
					cases.push( [ 'light', true ], [ 'dark', true ] );
				}
				for ( const [ scheme, rtl ] of cases ) {
					const context = await browser.newContext( {
						viewport: { width: DESKTOP.width, height: 1200 },
						colorScheme: scheme,
						locale: 'en-US',
					} );
					if ( rtl ) {
						await context.addCookies( [
							{
								name: 'quelora_e2e_locale',
								value: 'he_IL',
								url: new URL( long.url ).origin,
							},
						] );
					}
					if ( scheme === 'dark' ) {
						// A site with a dark design: the box takes the page's scheme, whatever the reader's widget follows.
						await context.addInitScript( () =>
							document.addEventListener(
								'DOMContentLoaded',
								() => {
									const style =
										document.createElement( 'style' );
									style.textContent =
										'html,body{background:#17191d!important;color:#e4e6eb!important}' +
										'body :not(:is(#ql-theme-root,#ql-theme-root *,#ql-inline-root,#ql-inline-root *,' +
										'.ql-interaction,.ql-interaction *)){background-color:transparent!important;' +
										'color:inherit!important;border-color:#33363d!important}';
									document.head.appendChild( style );
								}
							)
						);
					}
					const page = await context.newPage();
					await page.goto(
						`${ long.url }#QUELORA-E-${ long.entity }`
					);
					await waitForInline( page );
					await expect( page.locator( ROOT ) ).toHaveAttribute(
						'data-theme',
						scheme
					);
					await expect( page.locator( ROOT ) ).toHaveAttribute(
						'dir',
						rtl ? 'rtl' : 'ltr'
					);
					// The first comment with replies shows them.
					const toggle = page
						.locator( `${ COMMENTS } .ql-box__toggle` )
						.first();
					if ( ( await toggle.count() ) > 0 ) {
						await toggle.click();
					}
					await page.waitForLoadState( 'networkidle' );
					await page
						.locator( ROOT )
						.evaluate( ( node ) =>
							node.scrollIntoView( { block: 'start' } )
						);
					await page.evaluate( () => window.scrollBy( 0, -60 ) );
					await expect(
						page.locator( COMMENTS ).first()
					).toBeInViewport();
					await page.waitForTimeout( 400 );
					taken.push(
						await capture(
							`${ name }-${ scheme }-guest${ rtl ? '-rtl' : '' }`,
							page
						)
					);

					// The empty box the container reserves room for, on the first theme.
					if (
						name === available[ 0 ] &&
						scheme === 'light' &&
						! rtl
					) {
						await page.goto( empty.url );
						await scrollTo( page, '[data-entity-anchor]' );
						await waitForInline( page );
						const height = await page
							.locator( '[data-quelora-inline-thread]' )
							.evaluate(
								( node ) => node.getBoundingClientRect().height
							);
						testInfo.annotations.push( {
							type: 'empty box height',
							description: `${ height } px (reserved ${ minHeight } px)`,
						} );
						// eslint-disable-next-line no-console
						console.log(
							`inline box empty height ${ height } px, reserved ${ minHeight } px`
						);
						expect(
							Math.abs( height - minHeight )
						).toBeLessThanOrEqual( 32 );
					}
					await context.close();
				}

				// The member's view: the composer open on top of the long thread.
				const { page } = member;
				await page.setViewportSize( {
					width: DESKTOP.width,
					height: 1200,
				} );
				await page.goto( `${ long.url }#QUELORA-E-${ long.entity }` );
				await waitForInline( page );
				await page
					.locator( `${ ROOT } .ql-box__compose .ql-box__field` )
					.click();
				await page
					.locator( ROOT )
					.evaluate( ( node ) =>
						node.scrollIntoView( { block: 'start' } )
					);
				await page.evaluate( () => window.scrollBy( 0, -60 ) );
				await page.waitForTimeout( 400 );
				taken.push( await capture( `${ name }-light-member`, page ) );
			}
		} finally {
			wp( [ 'theme', 'activate', theme ] );
		}
		expect( taken ).toHaveLength( available.length * 3 + 2 );
	} );

	test( 'with the setting off, the drawer and the markup of before, and nothing of the box', async ( {
		browser,
		request,
	} ) => {
		setDisplay( 'drawer' );
		const html = await ( await request.get( long.url ) ).text();
		expect( html ).not.toContain( 'data-quelora-inline-thread' );
		expect( html ).toContain(
			'@media (scripting:enabled){.quelora-recent-comments{display:none}}'
		);
		const config = JSON.parse(
			html.match( /window\.QUELORA_CONFIG = (\{.*?\});\n/ )[ 1 ]
		);
		expect( config.bootstrapConfig.thread ).toBeUndefined();
		// "Navigate to Entity" is the administrator's own again.
		expect( config.overrides.entityConfig.goTo ).toBeUndefined();

		const { context, page } = await shiftRecorder( browser );
		await page.goto( long.url );
		// Hidden from the first paint wherever scripting is on, as before.
		await expect( page.locator( LIST ) ).toBeHidden();
		await scrollTo( page, '[data-entity-anchor]' );
		const visitor = new Visitor( context, page, null );
		visitor.post = long;
		await visitor.waitForBar();
		const off = await cls( page );
		test.info().annotations.push( {
			type: 'cls (setting off)',
			description: String( off ),
		} );
		// eslint-disable-next-line no-console
		console.log( `inline thread CLS setting off ${ off }` );
		expect( off ).toBeLessThan( 0.1 );
		await visitor.openThread();
		await expect( page.locator( OPEN_DRAWER ) ).toHaveCount( 1 );
		await expect(
			page.locator(
				'#ql-comments #ql-thread-view .ql-community-threads > .ql-thread'
			)
		).toHaveCount( 15 );
		// Nothing of the box: the rules that apply only under #ql-inline-root (the box's own sheet; not the shared
		// `:is(#ql-root, #ql-inline-root)` and `:is(#ql-theme-root, #ql-inline-root)` rules of the drawer) match no
		// element of the page.
		await expect( page.locator( ANY_BOX ) ).toHaveCount( 0 );
		const rules = await page.evaluate( () => {
			const own = [ ...document.styleSheets ]
				.flatMap( ( sheet ) => {
					try {
						return [ ...sheet.cssRules ];
					} catch {
						return [];
					}
				} )
				.filter(
					( rule ) =>
						rule.selectorText &&
						rule.selectorText.includes( '#ql-inline-root' ) &&
						! /#ql-(theme-)?root\b/.test( rule.selectorText )
				);
			return {
				count: own.length,
				matching: own
					.filter( ( rule ) =>
						document.querySelector( rule.selectorText )
					)
					.map( ( rule ) => rule.selectorText ),
			};
		} );
		expect( rules.count ).toBeGreaterThan( 50 );
		expect( rules.matching ).toEqual( [] );
		await context.close();
	} );
} );
