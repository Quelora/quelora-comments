/**
 * The widget in a right-to-left language (stage 6.3): on a site in Hebrew, the plugin gives the widget the site's
 * language (decision D74), the widget mirrors itself (`dir="rtl"` on its root), and the post's bar and the comments
 * drawer, with a thread of a Hebrew comment and an English reply, stay inside the window without a sideways scroll and
 * with nothing cut off (a comment's settings icon included), on a desktop and a phone. A comment's time stands apart
 * on the left of its author's Latin name, its text takes its own direction (`unicode-bidi: plaintext`), and no
 * untranslated key (`{{key}}`) is shown.
 *
 * The site is in Hebrew for this visitor only (the `quelora_e2e_locale` cookie of tests/e2e/site/mu-plugin.php), so
 * the other tests keep it in English. Screenshots of the bar and the open drawer are saved in the test's results
 * (`tests/e2e/.results/`) for review.
 */
import { test, expect } from '@playwright/test';
import { Visitor } from './lib/browser.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** The site's locale for the visitor, and the widget language it maps to. */
const LOCALE = 'he_IL';
const LANGUAGE = 'he';

/**
 * What sticks out: whether the page scrolls sideways, the visible elements of the post's bar that leave the window,
 * the drawer if it leaves the window, and the visible elements of the drawer that leave the box clipping them (the
 * nearest container that hides its overflow, or the drawer), so cut off, by more than 1 px. Content of a container
 * that scrolls sideways is left out: it can be reached.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<{scrolls: boolean, outside: string[]}>} The findings.
 */
function overflow( page ) {
	return page.evaluate( () => {
		const width = document.documentElement.clientWidth;
		const drawer = document.querySelector( '#ql-comments' );
		const outside = [];
		const check = ( element, left, right ) => {
			const box = element.getBoundingClientRect();
			if (
				box.width > 0 &&
				element.checkVisibility( { visibilityProperty: true } ) &&
				( box.left < left - 1 || box.right > right + 1 )
			) {
				outside.push(
					`${ element.tagName.toLowerCase() }.${ String(
						element.className
					).trim() } [${ Math.round( box.left ) }, ${ Math.round(
						box.right
					) }]`
				);
			}
		};
		check( drawer, 0, width );
		for ( const element of document.querySelectorAll(
			'[data-entity-anchor] *'
		) ) {
			check( element, 0, width );
		}
		for ( const element of drawer.querySelectorAll( '*' ) ) {
			// An absolutely positioned element is clipped only by its containing block and what clips that: the
			// containers between them do not hide it.
			let escapes =
				window.getComputedStyle( element ).position === 'absolute';
			let clip = element.parentElement;
			while ( clip !== drawer ) {
				const style = window.getComputedStyle( clip );
				const positioned = style.position !== 'static';
				if (
					( ! escapes || positioned ) &&
					style.overflowX !== 'visible'
				) {
					break;
				}
				if ( positioned ) {
					escapes = style.position === 'absolute';
				}
				clip = clip.parentElement;
			}
			const mode = window.getComputedStyle( clip ).overflowX;
			if ( mode !== 'auto' && mode !== 'scroll' ) {
				const box = clip.getBoundingClientRect();
				check( element, box.left, box.right );
			}
		}
		return {
			scrolls: document.documentElement.scrollWidth > width,
			outside,
		};
	} );
}

/**
 * The space between the first comment's author name and its time, right to left: from the right edge of the time's
 * text (its padding left out) to the left edge of the name. Negative when the time is not left of the name.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<number>} The space, in pixels.
 */
function nameToTime( page ) {
	return page.evaluate( () => {
		const thread = document.querySelector( '#ql-comments .ql-thread' );
		const name = thread
			.querySelector( '.ql-thread__author' )
			.getBoundingClientRect();
		const range = document.createRange();
		range.selectNodeContents( thread.querySelector( '.ql-thread__date' ) );
		return name.left - range.getBoundingClientRect().right;
	} );
}

/**
 * Visible texts of the open drawer that are a translation key the widget did not find (`{{key}}`).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<string[]>} The texts.
 */
function untranslated( page ) {
	return page.evaluate( () =>
		[ ...document.querySelectorAll( '#ql-comments *' ) ]
			.filter(
				( element ) =>
					element.checkVisibility( { visibilityProperty: true } ) &&
					/\{\{\w+\}\}/.test(
						[ ...element.childNodes ]
							.filter( ( node ) => node.nodeType === 3 )
							.map( ( node ) => node.textContent )
							.join( '' ) +
							( element.getAttribute( 'placeholder' ) || '' )
					)
			)
			.map( ( element ) => element.outerHTML.slice( 0, 80 ) )
	);
}

test.describe( 'widget right to left', () => {
	let post;
	let member;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		const created = newPost( `Quelora e2e right to left ${ stamp }` );
		post = {
			...created,
			url: wp( [ 'eval', `echo get_permalink( ${ created.id } );` ] ),
		};
		member = await newMember( browser, `quelora-e2e-rtl-${ stamp }` );
		const first = await comment(
			member,
			post.entity,
			'תגובה ראשונה לבדיקת כיוון הכתיבה מימין לשמאל.'
		);
		await comment(
			member,
			post.entity,
			'An English reply in a Hebrew thread.',
			first._id
		);
	} );

	test.afterAll( async () => {
		await removeMember( member );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	for ( const [ device, options ] of [
		[ 'desktop', {} ],
		[
			'phone',
			{
				viewport: { width: 390, height: 844 },
				isMobile: true,
				hasTouch: true,
			},
		],
	] ) {
		test( `the widget reads right to left in Hebrew on a ${ device }`, async ( {
			browser,
		}, testInfo ) => {
			const visitor = await Visitor.create( browser, null, options );
			visitor.post = post;
			const { page } = visitor;
			await visitor.context.addCookies( [
				{
					name: 'quelora_e2e_locale',
					value: LOCALE,
					url: visitor.origin,
				},
			] );

			await visitor.openPost();
			// The site itself is in Hebrew for this visitor, as a site with the language installed would be.
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'dir',
				'rtl'
			);
			const root = page.locator( '#ql-theme-root' );
			await expect( root ).toHaveAttribute( 'lang', LANGUAGE );
			await expect( root ).toHaveAttribute( 'dir', 'rtl' );
			await visitor.bar().scrollIntoViewIfNeeded();
			await visitor.bar().screenshot( {
				path: testInfo.outputPath(
					`${ LANGUAGE }-${ device }-bar.png`
				),
			} );

			await visitor.openThread();
			await expect(
				page.locator( '#ql-comments .ql-thread' )
			).toHaveCount( 1 );
			const drawer = page.locator( '#ql-comments' );
			await expect( drawer ).toHaveCSS( 'direction', 'rtl' );
			await expect( page.locator( '#ql-input' ) ).toHaveCSS(
				'direction',
				'rtl'
			);
			if ( device === 'desktop' ) {
				// Mirrored: the drawer's title is on the right of its close button (a phone's drawer has a handle instead).
				const header = drawer.locator( '.drawer-header' ).first();
				const title = await header
					.locator( '.t' )
					.first()
					.boundingBox();
				const close = await header
					.locator( '.drawer-close-btn' )
					.boundingBox();
				expect( title.x ).toBeGreaterThan( close.x + close.width );
			}
			// The drawer slides in before it settles.
			await expect
				.poll( () => overflow( page ) )
				.toEqual( { scrolls: false, outside: [] } );
			// The time sits left of the (Latin) name, apart from it, and the comment's text takes its own direction.
			expect( await nameToTime( page ) ).toBeGreaterThanOrEqual( 10 );
			await expect(
				drawer.locator( '.ql-thread .ql-body-container' ).first()
			).toHaveCSS( 'unicode-bidi', 'plaintext' );
			expect( await untranslated( page ) ).toEqual( [] );
			await page.screenshot( {
				path: testInfo.outputPath(
					`${ LANGUAGE }-${ device }-comments.png`
				),
			} );

			expect( visitor.foreignRequests() ).toEqual( [] );
			await visitor.close();
		} );
	}
} );
