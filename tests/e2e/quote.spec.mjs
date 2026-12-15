/**
 * The quote tool (widget PR #42): "Quote" on a comment marks its whole text, the end handle narrows the range to part
 * of it, the range is painted (a CSS Custom Highlight named `ql-quote`, or the native selection with the source made
 * selectable where the API is missing), the popup offers Quote, and Quote writes the chosen part, with its author,
 * into the comment box as a Markdown quote.
 *
 * The test makes its own post, member and comment, and removes them afterwards.
 */
import { test, expect } from '@playwright/test';
import {
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

/** The comment to quote: its first words are the part the test keeps. */
const TEXT = 'Alpha bravo charlie delta echo foxtrot golf hotel';

/** The part the end handle is dragged to. */
const PART = 'Alpha bravo charlie';

/** @type {{ id: number, title: string, entity: string, url: string }} */
let post;

/** @type {import('./lib/browser.mjs').Visitor} */
let member;

/** @type {Object} */
let quoted;

test.beforeAll( async ( { browser } ) => {
	const stamp = Date.now();
	post = newPost( `Quelora e2e quote ${ stamp }` );
	post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
	member = await newMember( browser, `quelora-e2e-qt-${ stamp }` );
	member.post = { id: post.id, url: post.url };
	quoted = await comment( member, post.entity, TEXT );
} );

test.afterAll( async () => {
	await removeMember( member );
	if ( post ) {
		wp( [ 'post', 'delete', String( post.id ), '--force' ] );
	}
} );

/**
 * What the tool paints: the text of the `ql-quote` highlight, or of the native selection inside a source marked
 * selectable (browsers without the Custom Highlight API); null when nothing is painted.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<?{ mode: string, text: string }>} The painted range.
 */
function painted( page ) {
	return page.evaluate( () => {
		if ( window.CSS?.highlights?.has( 'ql-quote' ) ) {
			const [ range ] = [ ...window.CSS.highlights.get( 'ql-quote' ) ];
			return { mode: 'highlight', text: range ? range.toString() : '' };
		}
		if ( document.querySelector( '.ql-quote-source' ) ) {
			return {
				mode: 'selection',
				text: String( document.defaultView.getSelection() ),
			};
		}
		return null;
	} );
}

test( 'quoting part of a comment highlights it and writes it into the comment box', async () => {
	const { page } = member;
	await member.openPost();
	await member.openThread();
	const body = member.commentBody( quoted._id );
	await expect( body ).toContainText( TEXT );

	// "Quote" marks the whole comment and shows the popup and both handles.
	await member
		.comment( quoted._id )
		.locator( ':scope > .ql-thread__actions .quote-text' )
		.click();
	const popup = page.locator( '.ql-quote-popup' );
	const quoteButton = popup.locator( '.ql-btn-action' );
	const endHandle = page.locator( '.ql-quote-handle--end' );
	await expect( popup ).toBeVisible();
	await expect( quoteButton ).toHaveText( 'Quote' );
	await expect( page.locator( '.ql-quote-handle--start' ) ).toBeVisible();
	await expect( endHandle ).toBeVisible();
	await expect.poll( () => painted( page ) ).toMatchObject( { text: TEXT } );
	// The drawer's text is not selectable: Chromium paints the range with the Custom Highlight, not a selection.
	expect( ( await painted( page ) ).mode ).toBe( 'highlight' );

	// Drag the end handle from the end of the text to the end of PART: the handle's line follows the pointer.
	const geometry = await body.evaluate( ( element, part ) => {
		const walker = document.createTreeWalker(
			element,
			window.NodeFilter.SHOW_TEXT
		);
		let node;
		while ( ( node = walker.nextNode() ) ) {
			const at = node.data.indexOf( part );
			if ( at >= 0 ) {
				const last = document.createRange();
				last.setStart( node, at + part.length - 1 );
				last.setEnd( node, at + part.length );
				const glyph = last.getBoundingClientRect();
				const line = document
					.querySelector( '.ql-quote-handle--end' )
					.getBoundingClientRect();
				const hit = document
					.querySelector(
						'.ql-quote-handle--end .ql-quote-handle__hit'
					)
					.getBoundingClientRect();
				return {
					// Inside the last glyph of PART, past its middle: the caret goes after it.
					target: {
						x: glyph.right - 1,
						y: glyph.top + glyph.height / 2,
					},
					line: {
						x: line.left + line.width / 2,
						y: line.top + line.height / 2,
					},
					grab: {
						x: hit.left + hit.width / 2,
						y: hit.top + hit.height / 2,
					},
				};
			}
		}
		return null;
	}, PART );
	expect( geometry ).not.toBeNull();
	const { target, line, grab } = geometry;
	// The pointer lands on the end handle's touch target, nothing in front of it.
	expect(
		await page.evaluate(
			( { x, y } ) =>
				Boolean(
					document
						.elementFromPoint( x, y )
						?.closest( '.ql-quote-handle--end' )
				),
			grab
		)
	).toBe( true );
	await page.mouse.move( grab.x, grab.y );
	await page.mouse.down();
	await page.mouse.move(
		grab.x + ( target.x - line.x ),
		grab.y + ( target.y - line.y ),
		{ steps: 8 }
	);
	await page.mouse.up();

	// The painted range is now the part, and the popup is back.
	await expect
		.poll( async () => ( await painted( page ) )?.text.trim() )
		.toBe( PART );
	await expect( popup ).toBeVisible();

	// Quote writes the part, with its author, into the comment box and closes the tool.
	await quoteButton.click();
	const input = page.locator( '#ql-input' );
	await expect( input ).toHaveText( new RegExp( `^> ${ PART } ?- @\\S` ) );
	await expect( input ).not.toContainText( 'delta' );
	await expect( popup ).toBeHidden();
	await expect( endHandle ).toBeHidden();
	expect( await painted( page ) ).toBeNull();
	expect( member.errors ).toEqual( [] );
	expect( member.foreignRequests() ).toEqual( [] );
} );
