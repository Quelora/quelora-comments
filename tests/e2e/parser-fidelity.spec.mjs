/**
 * Parser fidelity (stage 8, task 8.4; decision D136, the plan's specs/rich-content.md §13, findings R4, R5, R6 and
 * R11). With the site's `richContent` the widget adds the parser's `FIDELITY` flag: a member posts comments with
 * entities, paragraphs and a line break, a nested list, indented code, a Markdown link, a table, a task list, a
 * `[!NOTE]` callout and a footnote, and a second member reads each one as specified, with nothing injected and no
 * error in the page. A third member reads the same thread with `richContent` taken out of the page's configuration,
 * as the cloud's `/config` has none: the widget then calls `parse_markdown`, and the comments read as they did before
 * the task (entities decoded and the markup they make dropped, no table, no checkbox, no callout, links with the old
 * label).
 */
import { test, expect } from '@playwright/test';
import {
	comment,
	newMember,
	newPost,
	removeMember,
} from './lib/moderation.mjs';
import { wp } from './lib/site.mjs';

test.describe.configure( { mode: 'serial' } );

/** The comments, each under the site's 200-character limit. */
const TEXTS = {
	entities: 'x &lt;b&gt; y &amp;amp; z\n\nSecond paragraph\nline two',
	nested: '- one\n  - two\n    - three\n- four',
	code: 'Code:\n\n    const a = 1;\n      return a;',
	link: 'Read [the docs](https://e.example/docs "Docs") now',
	table: '| Left | Right |\n|:-----|------:|\n| 1 | 2 |',
	tasks: '- [x] done\n- [ ] todo',
	callout: '> [!NOTE]\n> Read this first',
	footnote: 'Claim[^1]\n\n[^1]: The source',
};

/** Elements and attributes markup in a comment would add. */
const INJECTED = [ 'script', 'iframe', 'b', 'img', '[onerror]', '[onload]' ]
	.map( ( what ) => `.ql-community-threads ${ what }` )
	.join( ', ' );

/** @type {{id: number, title: string, entity: string, url: string}} */
let post;
/** @type {import('./lib/browser.mjs').Visitor} */
let author;
/** @type {import('./lib/browser.mjs').Visitor} */
let reader;
/** @type {import('./lib/browser.mjs').Visitor} */
let cloudReader;
/** @type {Object<string, Object>} The comments by name. */
const made = {};

/**
 * Opens the post's thread and waits until every comment is parsed (each has a paragraph, a list, a table or a quote,
 * which only the parser's output holds).
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The reader.
 */
async function openParsed( visitor ) {
	await visitor.openPost();
	await visitor.openThread();
	for ( const [ key, one ] of Object.entries( made ) ) {
		await expect(
			visitor
				.commentBody( one._id )
				.locator( 'p, ul, ol, table, blockquote, pre' )
				.first(),
			`The parsed ${ key } comment`
		).toBeAttached();
	}
}

test.describe( 'parser fidelity', () => {
	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		post = newPost( `Quelora e2e parser fidelity ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		author = await newMember( browser, `quelora-e2e-fa-${ stamp }` );
		reader = await newMember( browser, `quelora-e2e-fr-${ stamp }` );
		cloudReader = await newMember( browser, `quelora-e2e-fc-${ stamp }` );
		for ( const visitor of [ author, reader, cloudReader ] ) {
			visitor.post = { id: post.id, url: post.url };
		}
		for ( const [ key, text ] of Object.entries( TEXTS ) ) {
			made[ key ] = await comment( author, post.entity, text );
		}
	} );

	test.afterEach( () => {
		for ( const visitor of [ author, reader, cloudReader ] ) {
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
		await removeMember( cloudReader );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'the comments are stored with their entities, breaks and indentation', () => {
		expect( made.entities.text ).toContain( 'x &lt;b&gt; y &amp;amp; z' );
		expect( made.code.text ).toContain(
			'\n    const a = 1;\n      return a;'
		);
		expect( made.footnote.text ).toContain( '[^1]: The source' );
	} );

	test( 'with richContent each comment renders as typed', async () => {
		await openParsed( reader );
		const body = ( key ) => reader.commentBody( made[ key ]._id );

		// R4: entities show as typed, never decoded into markup.
		const entities = body( 'entities' );
		await expect( entities.locator( 'p' ) ).toHaveCount( 2 );
		await expect( entities.locator( 'p' ).first() ).toHaveText(
			'x &lt;b&gt; y &amp;amp; z'
		);
		// R5: a line break inside a paragraph is kept.
		await expect(
			entities.locator( 'p' ).nth( 1 ).locator( 'br' )
		).toHaveCount( 1 );
		await expect( entities.locator( 'p' ).nth( 1 ) ).toContainText(
			'Second paragraph'
		);

		// R5: nested lists.
		const nested = body( 'nested' );
		await expect( nested.locator( 'ul ul ul > li' ) ).toHaveText( 'three' );
		await expect(
			nested.locator( ':scope ul' ).first().locator( ':scope > li' )
		).toHaveCount( 2 );

		// R5: indented code is a code block with its indentation.
		const code = body( 'code' ).locator( 'pre code' );
		await expect( code ).toHaveCount( 1 );
		expect( await code.textContent() ).toContain(
			'const a = 1;\n  return a;'
		);

		// R6: a Markdown link is one link showing its own text.
		const link = body( 'link' ).locator( 'a' );
		await expect( link ).toHaveCount( 1 );
		await expect( link ).toHaveText( 'the docs' );
		await expect( link ).toHaveAttribute(
			'href',
			'https://e.example/docs'
		);
		await expect( link ).toHaveAttribute( 'title', 'Docs' );
		await expect( link ).toHaveAttribute( 'rel', 'noopener noreferrer' );

		// R11: a table in its scrolling wrapper, with the alignment as classes.
		const table = body( 'table' ).locator( '.ql-table > table' );
		await expect( table ).toHaveCount( 1 );
		await expect( table.locator( 'thead th' ) ).toHaveText( [
			'Left',
			'Right',
		] );
		await expect( table.locator( 'th.ql-align-left' ) ).toHaveCount( 1 );
		await expect( table.locator( 'td.ql-align-right' ) ).toHaveText( '2' );

		// R11: a read-only task list.
		const boxes = body( 'tasks' ).locator( 'li input[type="checkbox"]' );
		await expect( boxes ).toHaveCount( 2 );
		await expect( boxes.first() ).toBeChecked();
		await expect( boxes.nth( 1 ) ).not.toBeChecked();
		for ( const box of await boxes.all() ) {
			await expect( box ).toBeDisabled();
		}

		// R11: a callout, titled by the widget in the page's language.
		const callout = body( 'callout' ).locator(
			'blockquote.ql-callout[data-callout="note"]'
		);
		await expect( callout ).toHaveCount( 1 );
		await expect( callout.locator( '.ql-callout__title' ) ).toHaveText(
			'Note'
		);
		await expect( callout ).toContainText( 'Read this first' );
		await expect( callout ).not.toContainText( '[!NOTE]' );

		// R11: a footnote, without ids or links.
		const footnote = body( 'footnote' );
		await expect( footnote.locator( 'sup.ql-footnote-ref' ) ).toHaveText(
			'1'
		);
		await expect( footnote.locator( '.ql-footnote' ) ).toContainText(
			'The source'
		);
		await expect(
			footnote
				.locator( '.ql-body-container' )
				.locator( '[id], [name], a' )
		).toHaveCount( 0 );

		await expect( reader.page.locator( INJECTED ) ).toHaveCount( 0 );
	} );

	test( 'without richContent (the cloud path) the comments read as before', async () => {
		// The page's configuration is the `/config` body; the cloud's has no `richContent`.
		let removed = 0;
		await cloudReader.page.route( post.url, async ( route ) => {
			const response = await route.fetch();
			const html = ( await response.text() ).replace(
				/"richContent":\{"embeds":\{[^{}]*\},"codeHighlighting":(?:true|false)\},/g,
				() => {
					removed++;
					return '';
				}
			);
			await route.fulfill( { response, body: html } );
		} );
		await cloudReader.openPost();
		await cloudReader.openThread();
		expect( removed ).toBeGreaterThan( 0 );
		const body = ( key ) => cloudReader.commentBody( made[ key ]._id );

		// `parse_markdown` decodes the entities and drops the markup they make (plan specs/rich-content.md §2, R4).
		await expect( body( 'entities' ) ).toContainText( 'y & z' );
		await expect( body( 'entities' ) ).not.toContainText( '&lt;b&gt;' );
		// Its links carry the old label before their text (R6).
		await expect( body( 'link' ).locator( 'a' ) ).toContainText(
			'Open Link'
		);
		// No table, task list, callout or footnote (R11): their source stays text, the callout a plain quote.
		await expect( body( 'table' ) ).toContainText( '| Left | Right |' );
		await expect( body( 'footnote' ) ).toContainText( '[^1]: The source' );
		await expect(
			cloudReader.page
				.locator( '.ql-community-threads' )
				.locator(
					'table, input, .ql-callout, .ql-footnote, .ql-footnote-ref, a.ql-link-text'
				)
		).toHaveCount( 0 );
		await expect( cloudReader.page.locator( INJECTED ) ).toHaveCount( 0 );
	} );
} );
