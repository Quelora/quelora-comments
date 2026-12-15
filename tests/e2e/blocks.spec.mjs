/**
 * The WordPress blocks (task 11.2, specs/blocks.md): a page holding Recent comments, Most commented posts and Top
 * commenters in its content shows, on the front end, a member's newest comment with the widget's deep link, the post
 * among the most commented and the member among the top commenters; a comment with markup stays text; and the block
 * editor previews the three blocks through the server.
 *
 * The lists are the whole site's, so the test runs alone (GLOBAL_STATE). It makes its own post, member, comments and
 * page; to be first in the all-time lists whatever the site already holds, the post's and the member's comment
 * counters are raised for the test and put back afterwards.
 */
import { expect, test } from '@playwright/test';
import { logIn } from './lib/admin.mjs';
import {
	comment,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/** A comment text a browser would run if a block printed it as markup. */
const MARKUP = '<script>window.__qlBlocks=1</script><b>bold</b> & more';

/** What the excerpt shows of it: tags stripped, the rest as text. */
const SHOWN = 'bold & more';

/** Added to the counters so the test's post and member lead the all-time lists. */
const LEAD = 1000000;

/** The three blocks in a page's content. */
const CONTENT = [
	'<!-- wp:quelora-comments/recent-comments {"count":3} /-->',
	'<!-- wp:quelora-comments/most-commented {"count":3} /-->',
	'<!-- wp:quelora-comments/top-commenters {"count":3} /-->',
].join( '\n\n' );

/**
 * The selector of a block's element on the front end and in the editor.
 *
 * @param {string} name The block's name without its namespace.
 * @return {string} The selector.
 */
const block = ( name ) => `.wp-block-quelora-comments-${ name }`;

test.describe( 'WordPress blocks', GLOBAL_STATE, () => {
	let post;
	let member;
	let page;
	let profile;
	let latest;
	let prefix;

	test.beforeAll( async ( { browser } ) => {
		const stamp = Date.now();
		prefix = wp( [ 'db', 'prefix' ] );
		post = newPost( `Quelora e2e blocks ${ stamp }` );
		member = await newMember( browser, `quelora-e2e-blocks-${ stamp }` );
		await comment(
			member,
			post.entity,
			'The first comment for the blocks'
		);
		latest = await comment(
			member,
			post.entity,
			'The second comment for the blocks'
		);
		// The API strips tags from what members send: the markup is stored directly.
		sql(
			`UPDATE ${ prefix }quelora_comments SET text = '${ MARKUP }' WHERE _id = '${ latest._id }'`
		);
		profile = sql(
			`SELECT _id, name FROM ${ prefix }quelora_profiles WHERE wp_user_id = ${ member.user.id }`
		).split( '\t' );
		sql(
			`UPDATE ${ prefix }quelora_posts SET commentCount = commentCount + ${ LEAD } WHERE entity = '${ post.entity }'`
		);
		sql(
			`UPDATE ${ prefix }quelora_profiles SET commentsCount = commentsCount + ${ LEAD } WHERE _id = '${ profile[ 0 ] }'`
		);
		page = Number(
			wp( [
				'post',
				'create',
				'--post_type=page',
				'--post_status=publish',
				`--post_title=Quelora e2e blocks page ${ stamp }`,
				`--post_content=${ CONTENT }`,
				'--porcelain',
			] )
		);
	} );

	test.afterAll( async () => {
		if ( profile ) {
			sql(
				`UPDATE ${ prefix }quelora_profiles SET commentsCount = commentsCount - ${ LEAD } WHERE _id = '${ profile[ 0 ] }'`
			);
		}
		if ( post ) {
			sql(
				`UPDATE ${ prefix }quelora_posts SET commentCount = commentCount - ${ LEAD } WHERE entity = '${ post.entity }'`
			);
		}
		await removeMember( member );
		for ( const id of [ page, post?.id ] ) {
			if ( id ) {
				wp( [ 'post', 'delete', String( id ), '--force' ] );
			}
		}
	} );

	test( 'the front end shows the three lists, with the widget links and text only', async ( {
		browser,
	} ) => {
		const context = await browser.newContext();
		const visitor = await context.newPage();
		const url = wp( [ 'eval', `echo get_permalink( ${ page } );` ] );
		const postUrl = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );

		const html = await ( await visitor.request.get( url ) ).text();
		expect( html ).not.toContain( '<script>window.__qlBlocks' );
		await visitor.goto( url );

		const recent = visitor.locator( block( 'recent-comments' ) );
		// The newest first; a third is whatever the site holds next.
		const excerpts = recent.locator( '.quelora-block__excerpt' );
		await expect( excerpts.nth( 0 ) ).toHaveText( SHOWN );
		await expect( excerpts.nth( 1 ) ).toHaveText(
			'The first comment for the blocks'
		);
		await expect(
			recent.locator( '.quelora-block__author' ).first()
		).toHaveText( profile[ 1 ] );
		await expect(
			recent.locator( '.quelora-block__link' ).first()
		).toHaveText( post.title );
		await expect(
			recent.locator( '.quelora-block__link' ).first()
		).toHaveAttribute(
			'href',
			`${ postUrl }#QUELORA-Q-${ post.entity }-${ latest._id }`
		);
		expect(
			await visitor.evaluate( () => window.__qlBlocks )
		).toBeUndefined();
		await expect( recent.locator( 'b, script' ) ).toHaveCount( 0 );

		const most = visitor.locator( block( 'most-commented' ) );
		await expect(
			most.locator( '.quelora-block__link' ).first()
		).toHaveText( post.title );
		await expect(
			most.locator( '.quelora-block__count' ).first()
		).toHaveAttribute( 'href', `${ postUrl }#QUELORA-E-${ post.entity }` );

		const top = visitor.locator( block( 'top-commenters' ) );
		await expect(
			top.locator( '.quelora-block__author' ).first()
		).toHaveText( profile[ 1 ] );
		await expect(
			top.locator( '.quelora-block__count' ).first()
		).toContainText( 'comments' );
		await context.close();
	} );

	test( 'the block editor previews the three blocks', async ( {
		page: editor,
	} ) => {
		await logIn( editor, 'admin' );
		await editor.goto( `/wp-admin/post.php?post=${ page }&action=edit` );
		await editor.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId()
		);
		await editor.evaluate( () => {
			window.wp.data
				.dispatch( 'core/preferences' )
				.set( 'core/edit-post', 'welcomeGuide', false );
		} );
		// The canvas is a frame when every block in the page is apiVersion 3, as these are.
		await editor
			.locator( 'iframe[name="editor-canvas"], .editor-styles-wrapper' )
			.first()
			.waitFor();
		const canvas =
			( await editor.locator( 'iframe[name="editor-canvas"]' ).count() ) >
			0
				? editor.frameLocator( 'iframe[name="editor-canvas"]' )
				: editor;

		await expect(
			canvas
				.locator(
					`${ block( 'recent-comments' ) } .quelora-block__excerpt`
				)
				.first()
		).toHaveText( SHOWN );
		await expect(
			canvas
				.locator(
					`${ block( 'most-commented' ) } .quelora-block__link`
				)
				.first()
		).toHaveText( post.title );
		await expect(
			canvas
				.locator(
					`${ block( 'top-commenters' ) } .quelora-block__author`
				)
				.first()
		).toHaveText( profile[ 1 ] );
	} );
} );
