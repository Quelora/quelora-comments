/**
 * Embeds and code highlighting (stage 8, task 8.3; decision D133, the plan's specs/rich-content.md). A member posts a
 * YouTube link and a fenced code block holding markup; the plugin stores the code as written and strips the markup
 * outside it. A second member reads the thread: the link is a placeholder that makes no request to any other host
 * until the reader loads it from the keyboard, and the player is then an iframe from the provider's allowed origin,
 * sandboxed as the parser wrote it. The code is highlighted, left to right in the light and dark themes and on a
 * right-to-left page. The author's profile previews the comment as a labelled link and plain code, never a player.
 * Turning YouTube and the highlighting off in Settings → Embeds and code gives the comment back as before on the
 * next page load.
 *
 * No real provider is ever contacted: every provider host is answered by a stub page in the browser (route
 * interception), and each request to one is recorded. The tests change the plugin's settings (and put them back),
 * so the file is `@global-state`. Screenshots are saved in each test's results folder.
 */
import { test, expect } from '@playwright/test';
import { logIn, openScreen } from './lib/admin.mjs';
import { Visitor } from './lib/browser.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** The option holding the site settings, and its value before the tests (null when it did not exist). */
const SETTINGS = 'quelora_settings';
let savedSettings = null;

/** Every host of the five providers and their media, players and link pages alike. */
const PROVIDER_HOSTS =
	/^https?:\/\/([^/]+\.)?(youtube\.com|youtube-nocookie\.com|youtu\.be|ytimg\.com|googlevideo\.com|vimeo\.com|vimeocdn\.com|spotify\.com|scdn\.co|soundcloud\.com|sndcdn\.com|tiktok\.com|tiktokcdn\.com)(:\d+)?\//;

/** What the stub answers in place of a player. */
const STUB_PLAYER =
	'<!doctype html><title>Stub player</title><body style="margin:0;height:100vh;display:grid;place-items:center;' +
	'background:#202124;color:#fff;font:16px sans-serif">Stub player</body>';

/** The video of the comment, and the player the parser makes of it. */
const VIDEO = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
const PLAYER_ORIGIN = 'https://www.youtube-nocookie.com';
const PLAYER_SRC = `${ PLAYER_ORIGIN }/embed/dQw4w9WgXcQ`;

/** The comment: markup outside code is stripped on save, the code keeps it (D133 item 8). */
const TEXT = [
	`Watch this: ${ VIDEO }`,
	'',
	'```js',
	"const tag = '<b>x</b>'; // markup stays text",
	'  return tag;',
	'```',
	'',
	'Outside <i>tags</i> go, inside `<br>` they stay.',
].join( '\n' );

/** The sandbox and referrer policy of every player (specs/rich-content.md §4.4). */
const SANDBOX =
	'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-presentation';

test.describe.configure( { mode: 'serial' } );

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {Visitor} The member who posts. */
let author;
/** @type {Visitor} The member who reads. */
let reader;
/** @type {Object} The comment. */
let made;
/** @type {Map<import('@playwright/test').BrowserContext, string[]>} Provider requests by browser. */
const providerRequests = new Map();

/**
 * Answers every provider host of a browser with the stub and records the requests.
 *
 * @param {Visitor} visitor The browser.
 */
async function stubProviders( visitor ) {
	const seen = [];
	providerRequests.set( visitor.context, seen );
	await visitor.context.route( PROVIDER_HOSTS, ( route ) => {
		seen.push( route.request().url() );
		return route.fulfill( {
			status: 200,
			contentType: 'text/html',
			body: STUB_PLAYER,
		} );
	} );
}

/**
 * Changes the stored `richContent` module, the other modules as they are.
 *
 * @param {?Object} module The module, or null for none (the defaults).
 */
function setRichContent( module ) {
	wp( [
		'eval',
		`$tree = json_decode( (string) get_option( '${ SETTINGS }', '{}' ), true );
		$tree = is_array( $tree ) ? $tree : array();
		unset( $tree['richContent'] );
		${
			module
				? `$tree['richContent'] = json_decode( '${ JSON.stringify(
						module
					) }', true );`
				: ''
		}
		update_option( '${ SETTINGS }', wp_json_encode( $tree ) );`,
	] );
}

/**
 * Opens the post's thread in a new page view.
 *
 * @param {Visitor} visitor The reader.
 * @return {Promise<import('@playwright/test').Locator>} The comment's body.
 */
async function openComment( visitor ) {
	await visitor.page.goto( visitor.post.url );
	await visitor.openPost();
	await visitor.openThread();
	const body = visitor.commentBody( made._id );
	await expect( body.locator( 'a' ).first() ).toBeAttached();
	return body;
}

/**
 * The computed styles of the first element a locator finds.
 *
 * @param {import('@playwright/test').Locator} locator The element.
 * @param {string[]}                           names   CSS properties.
 * @return {Promise<Object<string, string>>} Their values.
 */
function styles( locator, names ) {
	return locator.first().evaluate( ( element, properties ) => {
		const style = window.getComputedStyle( element );
		return Object.fromEntries(
			properties.map( ( name ) => [
				name,
				style.getPropertyValue( name ),
			] )
		);
	}, names );
}

test.describe( 'embeds and code highlighting', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		try {
			savedSettings = wp( [ 'option', 'get', SETTINGS ] );
		} catch {
			savedSettings = null;
		}
		setRichContent( null );
		const stamp = Date.now();
		post = newPost( `Quelora e2e rich content ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		author = await newMember( browser, `quelora-e2e-rca-${ stamp }` );
		reader = await newMember( browser, `quelora-e2e-rcr-${ stamp }` );
		for ( const visitor of [ author, reader ] ) {
			visitor.post = { id: post.id, url: post.url };
			await stubProviders( visitor );
		}
		made = await comment( author, post.entity, TEXT );
	} );

	test.afterEach( () => {
		for ( const visitor of [ author, reader ] ) {
			expect(
				visitor.errors,
				`Errors in the page of ${ visitor.user.login }`
			).toEqual( [] );
			// Only the player loaded by a click may reach another host, and only its stub.
			expect(
				visitor
					.foreignRequests()
					.filter(
						( url ) => ! url.startsWith( PLAYER_ORIGIN + '/' )
					),
				`Requests of ${ visitor.user.login } to other hosts`
			).toEqual( [] );
		}
	} );

	test.afterAll( async () => {
		if ( savedSettings === null ) {
			wp( [ 'option', 'delete', SETTINGS ] );
		} else {
			wp( [ 'option', 'update', SETTINGS, savedSettings ] );
		}
		await removeMember( author );
		await removeMember( reader );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'the code is stored as written; markup outside it is stripped', () => {
		expect( made.text ).toContain( "const tag = '<b>x</b>';" );
		expect( made.text ).toContain( '\n  return tag;\n' );
		expect( made.text ).toContain( 'inside `<br>` they stay.' );
		expect( made.text ).toContain( 'Outside tags go,' );
	} );

	test( 'the placeholder makes no request until the reader loads the player from the keyboard', async ( {}, testInfo ) => {
		const body = await openComment( reader );
		const embed = body.locator( '.ql-embed[data-embed="youtube"]' );
		await expect( embed ).toBeVisible();
		await expect( embed ).toHaveAttribute( 'role', 'group' );
		await expect( embed ).toHaveAttribute( 'aria-label', 'YouTube' );
		const link = embed.locator( 'a.ql-embed__link' );
		await expect( link ).toHaveAttribute( 'href', VIDEO );
		await expect( link ).toHaveAttribute( 'dir', 'ltr' );
		const button = embed.locator( 'button.ql-embed__load' );
		await expect( button ).toHaveText( 'Load video' );
		await expect( embed.locator( '.ql-embed__notice' ) ).toHaveText(
			'Loading it connects to YouTube, which receives your IP address and may set cookies.'
		);
		await expect(
			reader.page.locator( 'iframe.ql-embed__frame' )
		).toHaveCount( 0 );
		// The page has settled: the thread, its avatars and the placeholder drawn, and nothing went to a provider.
		await reader.page.waitForLoadState( 'load' );
		expect( providerRequests.get( reader.context ) ).toEqual( [] );
		expect( reader.foreignRequests() ).toEqual( [] );
		await embed.screenshot( {
			path: testInfo.outputPath( 'rich-content-placeholder.png' ),
		} );

		// From the link, Tab reaches the button; Enter loads the player in its place and moves the focus to it.
		await link.focus();
		await reader.page.keyboard.press( 'Tab' );
		await expect( button ).toBeFocused();
		await reader.page.keyboard.press( 'Enter' );
		const frame = embed.locator( 'iframe.ql-embed__frame' );
		await expect( frame ).toHaveCount( 1 );
		await expect( frame ).toHaveAttribute( 'src', PLAYER_SRC );
		await expect( frame ).toHaveAttribute( 'sandbox', SANDBOX );
		await expect( frame ).toHaveAttribute(
			'referrerpolicy',
			'strict-origin-when-cross-origin'
		);
		await expect( frame ).toHaveAttribute(
			'allow',
			'autoplay; encrypted-media; fullscreen; picture-in-picture'
		);
		await expect( frame ).toHaveAttribute( 'title', 'YouTube player' );
		await expect( frame ).toBeFocused();
		await expect( embed ).toHaveClass( /\bis-loaded\b/ );
		await expect( embed.locator( 'button, template' ) ).toHaveCount( 0 );
		await expect
			.poll( () => providerRequests.get( reader.context ) )
			.toEqual( [ PLAYER_SRC ] );
		await expect(
			reader.page
				.frameLocator( 'iframe.ql-embed__frame' )
				.getByText( 'Stub player' )
		).toBeVisible();
		await embed.screenshot( {
			path: testInfo.outputPath( 'rich-content-player.png' ),
		} );
	} );

	test( 'the code is highlighted, left to right, in the dark and light themes', async ( {}, testInfo ) => {
		providerRequests.get( reader.context ).length = 0;
		const body = await openComment( reader );
		const pre = body.locator( 'pre.ql-code' );
		await expect( pre ).toHaveAttribute( 'data-lang', 'JavaScript' );
		await expect( pre ).toHaveAttribute( 'dir', 'ltr' );
		await expect( pre ).toHaveAttribute( 'tabindex', '0' );
		const code = pre.locator( 'code.language-javascript' );
		await expect( code.locator( '.qlc-kw' ).first() ).toHaveText( 'const' );
		await expect( code.locator( '.qlc-str' ) ).toHaveText( "'<b>x</b>'" );
		await expect( code.locator( '.qlc-com' ) ).toHaveText(
			'// markup stays text'
		);
		expect( await code.textContent() ).toContain( '\n  return tag;' );
		await expect( body.locator( 'pre b, p i, code br' ) ).toHaveCount( 0 );
		await expect( body.locator( ':not(pre) > code' ) ).toHaveText( '<br>' );
		expect( providerRequests.get( reader.context ) ).toEqual( [] );

		const themeRoot = reader.page.locator( '#ql-theme-root' );
		for ( const [ theme, background, keyword ] of [
			[ 'dark', 'rgb(22, 27, 34)', 'rgb(255, 123, 114)' ],
			[ 'light', 'rgb(246, 248, 250)', 'rgb(207, 34, 46)' ],
		] ) {
			await themeRoot.evaluate(
				( element, value ) =>
					element.setAttribute( 'data-theme', value ),
				theme
			);
			expect(
				await styles( pre, [
					'background-color',
					'direction',
					'overflow-x',
					'white-space',
				] )
			).toEqual( {
				'background-color': background,
				direction: 'ltr',
				'overflow-x': 'auto',
				'white-space': 'pre',
			} );
			expect(
				( await styles( code.locator( '.qlc-kw' ), [ 'color' ] ) ).color
			).toBe( keyword );
			expect(
				(
					await styles( code.locator( '.qlc-com' ), [ 'font-style' ] )
				)[ 'font-style' ]
			).toBe( 'italic' );
			await body.screenshot( {
				path: testInfo.outputPath( `rich-content-code-${ theme }.png` ),
			} );
		}
	} );

	test( 'on a right-to-left page the code and the link stay left to right', async ( {
		browser,
	}, testInfo ) => {
		const visitor = await Visitor.create( browser );
		try {
			visitor.post = { id: post.id, url: post.url };
			await stubProviders( visitor );
			await visitor.context.addCookies( [
				{
					name: 'quelora_e2e_locale',
					value: 'he_IL',
					url: visitor.origin,
				},
			] );
			const body = await openComment( visitor );
			await expect( visitor.page.locator( 'html' ) ).toHaveAttribute(
				'dir',
				'rtl'
			);
			const embed = body.locator( '.ql-embed' );
			await expect( embed.locator( 'button.ql-embed__load' ) ).toHaveText(
				'טעינת הסרטון'
			);
			expect( ( await styles( embed, [ 'direction' ] ) ).direction ).toBe(
				'rtl'
			);
			expect(
				(
					await styles( embed.locator( '.ql-embed__link' ), [
						'direction',
					] )
				).direction
			).toBe( 'ltr' );
			expect(
				await styles( body.locator( 'pre.ql-code' ), [
					'direction',
					'text-align',
				] )
			).toEqual( { direction: 'ltr', 'text-align': 'left' } );
			await body.screenshot( {
				path: testInfo.outputPath( 'rich-content-rtl.png' ),
			} );
			expect( providerRequests.get( visitor.context ) ).toEqual( [] );
			expect( visitor.foreignRequests() ).toEqual( [] );
			expect( visitor.errors ).toEqual( [] );
		} finally {
			await visitor.close();
		}
	} );

	test( 'the author’s profile previews the comment as a labelled link and plain code, never a player', async () => {
		providerRequests.get( reader.context ).length = 0;
		await openComment( reader );
		await reader
			.comment( made._id )
			.locator( '.ql-avatar' )
			.first()
			.click();
		const list = reader.page.locator(
			'#ql-member-profile-container .ql-profile__content.comments .ql-profile__list'
		);
		const preview = list.locator(
			`a.ql-embed-link[data-embed="youtube"][href="${ VIDEO }"]`
		);
		await expect( preview ).toHaveText( '🔗 YouTube' );
		await expect( list.locator( 'pre.ql-code--preview' ) ).toHaveCount( 1 );
		await expect(
			list.locator( '.ql-embed, button.ql-embed__load, [class^="qlc-"]' )
		).toHaveCount( 0 );
		expect(
			await list.evaluate(
				( element ) =>
					element.querySelectorAll( 'template, iframe' ).length
			)
		).toBe( 0 );
		expect( providerRequests.get( reader.context ) ).toEqual( [] );
	} );

	test( 'turning YouTube and the highlighting off in Settings gives the comment back as before', async ( {
		browser,
	}, testInfo ) => {
		providerRequests.get( reader.context ).length = 0;
		const context = await browser.newContext();
		const page = await context.newPage();
		try {
			await logIn( page, 'admin' );
			await openScreen(
				page,
				'&tab=settings&section=embeds',
				'qlc-settings-embeds'
			);
			const section = page.getByTestId( 'qlc-settings-embeds' );
			for ( const [ key, on ] of [
				[ 'youtube', true ],
				[ 'vimeo', true ],
				[ 'spotify', true ],
				[ 'soundcloud', true ],
				[ 'tiktok', false ],
			] ) {
				const box = page.getByTestId( `qlc-settings-embed-${ key }` );
				await ( on
					? expect( box ).toBeChecked()
					: expect( box ).not.toBeChecked() );
			}
			await expect(
				section.getByText(
					'After a click, the player loads from www.youtube-nocookie.com.'
				)
			).toBeVisible();
			await page.getByTestId( 'qlc-settings-embed-youtube' ).uncheck();
			await page
				.getByTestId( 'qlc-settings-code-highlighting' )
				.uncheck();
			await section.screenshot( {
				path: testInfo.outputPath( 'rich-content-settings.png' ),
			} );
			await page.getByTestId( 'qlc-settings-save' ).click();
			await expect( page.getByTestId( 'qlc-toast' ) ).toHaveText(
				'Settings saved.'
			);
		} finally {
			await context.close();
		}

		const body = await openComment( reader );
		// A link shows its own text (FIDELITY, always on with richContent: plan specs/rich-content.md §13, R6).
		await expect(
			body.locator( `a.ql-link-external.ql-link-text[href="${ VIDEO }"]` )
		).toHaveText( VIDEO );
		await expect(
			body.locator(
				'.ql-embed, .ql-embed-link, pre.ql-code, [class^="qlc-"]'
			)
		).toHaveCount( 0 );
		await expect( body.locator( 'pre > code.language-js' ) ).toHaveCount(
			1
		);
		// Without highlighting, the block is the unhighlighted one, its indentation kept (FIDELITY, R5).
		expect(
			await body.locator( 'pre > code.language-js' ).textContent()
		).toContain( '\n  return tag;' );
		expect(
			await reader.page.evaluate(
				() =>
					document.querySelectorAll(
						'#ql-root template, #ql-root iframe'
					).length
			)
		).toBe( 0 );
		const withOthersOn = await body.innerHTML();

		// Every switch off sends FIDELITY alone (0x400): the comment reads exactly the same, so the other providers'
		// bits changed nothing in it either.
		setRichContent( {
			embeds: {
				youtube: false,
				vimeo: false,
				spotify: false,
				soundcloud: false,
				tiktok: false,
			},
			codeHighlighting: false,
		} );
		const legacy = await openComment( reader );
		expect( await legacy.innerHTML() ).toBe( withOthersOn );
		expect( providerRequests.get( reader.context ) ).toEqual( [] );
	} );
} );
