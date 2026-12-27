/**
 * The stage 2 scenario (task 2.8), told in order by two members: A comments, B replies with a mention, likes,
 * reports and bookmarks, A reads the notifications, edits within the window and deletes, including a comment with a
 * reply, which stays as a placeholder over the reply (decision D28).
 *
 * The scenario runs twice, each time on a new post. The second run turns the outside services on through the admin
 * API (stage 4 exit criteria; tests/e2e/lib/services.mjs): every new comment and reply passes a Turnstile captcha and
 * is scored by Perspective and moderated by the language model of WordPress's AI Client (on a WordPress that has
 * it; an older one lets the text pass); A's comments the providers refuse are not published and the widget says
 * why; the reply and the mention reach A by e-mail, sent from the job queue. The providers are answered by the site
 * with recorded answers, the language model by a provider that lives in the tests and Turnstile's script by the
 * test, so nothing leaves the machine.
 *
 * Every step also checks that no request left the site's host (but Turnstile's script, which the test serves).
 */
import { test, expect } from '@playwright/test';
import { MINT_PATH, Visitor } from './lib/browser.mjs';
import { asMember, sql } from './lib/moderation.mjs';
import {
	AI_CLIENT,
	AI_PROVIDER,
	BLOCKED,
	INSULT,
	INSULT_REASON,
	TOXIC,
	TURNSTILE,
	clearCaptures,
	enableServices,
	hasAiClient,
	mails,
	modelCalls,
	outbound,
	restoreOptions,
	routeTurnstile,
	runJobs,
	saveOptions,
} from './lib/services.mjs';
import { GLOBAL_STATE, site, wp } from './lib/site.mjs';

/**
 * A table of the plugin.
 *
 * @param {string} name The table's name without the site's prefix.
 * @return {string} Its full name.
 */
function table( name ) {
	prefix ??= wp( [ 'db', 'prefix' ] );
	return prefix + name;
}

/** The site's table prefix, once known. */
let prefix;

// The run with services turns them on for the whole site, so it runs alone, after the other tests (GLOBAL_STATE).
for ( const services of [ false, true ] ) {
	test.describe(
		services ? 'with captcha, moderation and e-mails' : 'without services',
		services ? GLOBAL_STATE : {},
		() => journey( services )
	);
}

/**
 * The scenario's steps.
 *
 * @param {boolean} services Whether the outside services are on.
 */
function journey( services ) {
	test.describe.configure( { mode: 'serial' } );

	/** @type {Visitor} */
	let a;
	/** @type {Visitor} */
	let b;

	/**
	 * What the steps create, for the later steps.
	 */
	const state = {};

	/** The settings before the run with services. */
	let saved;

	test.beforeAll( async ( { browser } ) => {
		a = await Visitor.create( browser, 'a' );
		b = await Visitor.create( browser, 'b' );
		if ( services ) {
			saved = saveOptions();
			clearCaptures();
			await enableServices( browser );
			const { run } = site();
			// A post of its own, as the global setup makes the first run's (tests/e2e/site/setup.php).
			const id = Number(
				wp( [
					'post',
					'create',
					'--post_status=publish',
					'--comment_status=open',
					'--post_author=1',
					`--post_title=Quelora end-to-end with services ${ run }`,
					'--post_content=<!-- wp:paragraph -->\n<p>A post for the end-to-end scenario with services.</p>\n<!-- /wp:paragraph -->',
					'--porcelain',
				] )
			);
			const url = wp( [ 'eval', `echo get_permalink( ${ id } );` ] );
			for ( const visitor of [ a, b ] ) {
				visitor.post = { id, url };
				await routeTurnstile( visitor.context );
			}
		}
	} );

	/**
	 * Requests of a visitor to other hosts than the site's, but Turnstile's script, which the test serves.
	 *
	 * @param {Visitor} visitor The visitor.
	 * @return {string[]} Their URLs.
	 */
	function foreign( visitor ) {
		return visitor
			.foreignRequests()
			.filter( ( url ) => ! ( services && url === TURNSTILE.script ) );
	}

	test.afterEach( () => {
		expect( foreign( a ), 'Requests of A to other hosts' ).toEqual( [] );
		expect( foreign( b ), 'Requests of B to other hosts' ).toEqual( [] );
	} );

	test.afterAll( async () => {
		await a?.close();
		await b?.close();
		if ( saved ) {
			restoreOptions( saved );
		}
	} );

	test( 'A logs in, opens the post and receives a token by one POST to the mint endpoint', async () => {
		await a.logIn();
		await a.openPost();

		const mints = a.requestsTo( MINT_PATH );
		expect( mints ).toHaveLength( 1 );
		expect( mints[ 0 ].method ).toBe( 'POST' );
		const cookies = await a.context.cookies();
		expect( cookies.map( ( cookie ) => cookie.name ) ).toContain(
			'quelora_li'
		);
	} );

	test( 'A comments on the post', async () => {
		const { run } = site();
		await a.openThread();

		state.first = await a.send( `First comment by A, run ${ run }` );
		state.second = await a.send( `Second comment by A, run ${ run }` );

		await expect( a.commentBody( state.first._id ) ).toContainText(
			`First comment by A, run ${ run }`
		);
		state.entity = await a.page
			.locator( '.ql-community-threads' )
			.getAttribute( 'data-threads-entity' );
		expect( state.entity ).toMatch( /^[0-9a-f]{24}$/ );

		if ( services ) {
			// Each comment passed the captcha with the token of Turnstile's script, then was scored and moderated.
			const answered = outbound();
			expect(
				answered
					.filter( ( entry ) => entry.service === 'turnstile' )
					.map( ( entry ) => entry.token )
			).toEqual( [ TURNSTILE.token, TURNSTILE.token ] );
			for ( const comment of [ state.first, state.second ] ) {
				expect( answered ).toContainEqual( {
					service: 'perspective',
					text: comment.text,
				} );
				// The language model is asked where WordPress has the AI Client.
				expect(
					answered.some(
						( entry ) =>
							entry.service === AI_CLIENT &&
							entry.text.includes( comment.text )
					)
				).toBe( hasAiClient() );
			}
			// The comment keeps its scores (decision D25): the recorded polite answer's toxicity.
			expect(
				Number(
					sql(
						`SELECT toxicity_score FROM ${ table(
							'quelora_comments'
						) } WHERE _id = '${ state.first._id }'`
					)
				)
			).toBeCloseTo( 0.0212, 3 );
		}
	} );

	if ( services ) {
		test( "A's comments the providers refuse are not published, and the widget says why", async () => {
			const { run } = site();
			const calls = modelCalls( AI_PROVIDER );
			const refusals = [
				// Perspective scores it as toxic: refused before the language model is asked.
				[ `A rude text ${ TOXIC }, run ${ run }`, BLOCKED, 0 ],
			];
			if ( hasAiClient() ) {
				// Perspective lets it pass and the language model rejects it, with its reason for the author.
				refusals.push( [
					`An unkind text ${ INSULT }, run ${ run }`,
					INSULT_REASON,
					1,
				] );
			}
			for ( const [ text, message, asked ] of refusals ) {
				const before = outbound( AI_CLIENT ).length;
				await a.page.locator( '#ql-input' ).click();
				await a.page.keyboard.type( text );
				const response = await a.answerTo(
					'POST',
					/\/comments\/[^/]+\/comment$/,
					() => a.page.locator( '#ql-send' ).click()
				);

				expect( response.status() ).toBe( 500 );
				expect( await response.json() ).toEqual( { message } );
				await expect(
					a.page.locator( '.comment-error-message' ).first()
				).toContainText( message );
				expect( outbound( AI_CLIENT ).length - before ).toBe( asked );
				expect(
					sql(
						`SELECT COUNT(*) FROM ${ table(
							'quelora_comments'
						) } WHERE text = '${ text }'`
					)
				).toBe( '0' );
				// The widget gives the text back to its author; this step does not send it again.
				await a.page.locator( '#ql-input' ).fill( '' );
			}

			// Every text passed the captcha first; the language model's tokens of the second are counted.
			expect( outbound( 'turnstile' ) ).toHaveLength(
				2 + refusals.length
			);
			expect( modelCalls( AI_PROVIDER ) ).toBe(
				calls + refusals.length - 1
			);
		} );
	}

	test( 'B logs in, replies to A and mentions A', async () => {
		const { run } = site();
		await b.logIn();
		await b.openPost();
		await b.openThread();
		await expect( b.comment( state.first._id ) ).toBeVisible();
		state.handleA = (
			await b
				.comment( state.first._id )
				.locator( ':scope > .ql-thread__header .ql-thread__author' )
				.innerText()
		).trim();
		expect( state.handleA ).toMatch( /^[A-Za-z0-9]{3,15}$/ );

		await b
			.comment( state.first._id )
			.locator( ':scope > .ql-thread__actions .reply-text' )
			.click();
		state.reply = await b.send(
			`@${ state.handleA } thanks for this, run ${ run }`
		);

		expect( state.reply.root ).toBe( state.first._id );
		await expect(
			b
				.comment( state.first._id )
				.locator(
					`.ql-thread__replies .ql-thread[data-comment-id="${ state.reply._id }"]`
				)
		).toBeVisible();
		await expect( b.commentBody( state.reply._id ) ).toContainText(
			`@${ state.handleA }`
		);

		// A mention outside a reply: A is notified of it as a mention.
		state.mention = await b.send(
			`Hello @${ state.handleA }, run ${ run }`
		);
	} );

	if ( services ) {
		test( 'the reply and the mention reach A by e-mail, sent from the job queue', async () => {
			const { users } = site();
			const address = ( key ) => `${ users[ key ].login }@example.test`;
			const kinds = {
				reply: [
					state.reply._id,
					`#QUELORA-Q-${ state.entity }-${ state.first._id }-${ state.reply._id }`,
				],
				mention: [
					state.mention._id,
					`#QUELORA-Q-${ state.entity }-${ state.mention._id }`,
				],
			};
			// The jobs of A's e-mails (the post's author may get one about the new comment too, decision D67).
			const jobs = () =>
				sql(
					`SELECT payload, status FROM ${ table(
						'quelora_jobs'
					) } WHERE type = 'notification-email' AND (${ Object.values(
						kinds
					)
						.map( ( [ id ] ) => `payload LIKE '%"${ id }"%'` )
						.join( ' OR ' ) })`
				)
					.split( '\n' )
					.filter( ( row ) => row.includes( `"kind":"` ) );
			const statusOf = ( rows, kind ) =>
				rows
					.filter(
						( row ) =>
							row.includes( `"kind":"${ kind }"` ) &&
							row.includes( `"${ kinds[ kind ][ 0 ] }"` )
					)
					.map( ( row ) => row.split( '\t' ).pop() );
			const sentTo = ( everything, key, link ) =>
				everything.filter(
					( mail ) =>
						mail.to.includes( address( key ) ) &&
						mail.message.includes( link )
				);

			// The requests only queued the e-mails: nothing is sent before the queue runs.
			const queued = jobs();
			const before = mails();
			for ( const [ kind, [ , link ] ] of Object.entries( kinds ) ) {
				expect( statusOf( queued, kind ), kind ).toEqual( [
					'pending',
				] );
				expect( sentTo( before, 'a', link ) ).toEqual( [] );
			}

			runJobs();

			const done = jobs();
			const after = mails();
			for ( const [ kind, [ , link ] ] of Object.entries( kinds ) ) {
				expect( statusOf( done, kind ), kind ).toEqual( [ 'success' ] );
				const delivered = sentTo( after, 'a', link );
				expect( delivered, `The ${ kind } e-mail` ).toHaveLength( 1 );
				const [ mail ] = delivered;
				expect( mail.to ).toEqual( [ address( 'a' ) ] );
				expect( mail.queue ).toBe( true );
				expect( mail.subject ).not.toBe( '' );
				expect( mail.headers ).toEqual(
					expect.arrayContaining( [
						expect.stringMatching(
							/^List-Unsubscribe: <https?:\/\//
						),
						'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
					] )
				);
				// B acted: nobody is told of their own action.
				expect( sentTo( after, 'b', link ) ).toEqual( [] );
			}
			// The reply's e-mail quotes A's comment.
			expect(
				sentTo( after, 'a', kinds.reply[ 1 ] )[ 0 ].message
			).toContain( state.first.text );
		} );
	}

	test( "B likes A's comment", async () => {
		const header = b
			.comment( state.first._id )
			.locator( ':scope > .ql-thread__header' );

		const response = await b.answerTo(
			'PUT',
			/\/comment\/[^/]+\/like$/,
			() => header.locator( '.ql-thread__like-icon' ).click()
		);

		expect( response.status() ).toBe( 200 );
		expect( await response.json() ).toMatchObject( {
			liked: true,
			likesCount: 1,
		} );
		await expect( header.locator( '.ql-thread__like-count' ) ).toHaveText(
			'1'
		);
		await expect(
			header.locator( '.ql-thread__like-icon' )
		).toHaveAttribute( 'data-liked', 'true' );
	} );

	test( "B reports A's second comment", async () => {
		await b.openCommentMenu( state.second._id );
		// B is not the author: the dialog offers a report, and neither edit nor delete. The widget speaks B's language,
		// so the dialog and its buttons are found by role and class, not by name.
		const dialog = b.page.getByRole( 'dialog' );
		await expect( dialog ).toBeVisible();
		await expect( b.page.locator( '#ql-input-edit' ) ).toHaveCount( 0 );
		await expect( b.page.locator( 'button.delete-button' ) ).toHaveCount(
			0
		);
		await dialog.locator( 'button.report-button' ).click();

		// The report dialog replaces the comment's in the same dialog. The reasons are radios, visually hidden but
		// reachable by keyboard; the send button waits for one.
		const send = dialog.locator( 'button.ql-btn--primary.report-button' );
		await expect( send ).toBeDisabled();
		// The member clicks the reason's row, its label.
		const row = dialog
			.locator( 'label.report-option' )
			.filter( { has: b.page.locator( 'input[value="spam"]' ) } );
		const spam = row.getByRole( 'radio' );
		await row.click();
		await expect( spam ).toBeChecked();
		await expect( send ).toBeEnabled();

		const response = await b.answerTo(
			'POST',
			/\/comment\/[^/]+\/report$/,
			() => send.click()
		);

		expect( response.ok() ).toBe( true );
		expect( response.request().postDataJSON() ).toMatchObject( {
			reason: 'spam',
		} );
	} );

	test( 'B bookmarks the post', async () => {
		await b.page.locator( '#ql-comments .drawer-close-btn' ).click();
		const bookmark = b.bar().locator( '.ql-interaction__bookmark' );

		const response = await b.answerTo(
			'POST',
			/\/profile\/[^/]+\/bookmark$/,
			() => bookmark.click()
		);

		expect( response.ok() ).toBe( true );
		await expect( bookmark ).toHaveClass(
			/ql-interaction__bookmark--active/
		);

		// The bookmark is kept: a new page view shows it from the post's stats.
		await b.page.reload();
		await b.openPost();
		await expect(
			b.bar().locator( '.ql-interaction__bookmark' )
		).toHaveClass( /ql-interaction__bookmark--active/ );
	} );

	test( 'A sees the reply, the mention and the like in the notifications drawer', async () => {
		await a.page.reload();
		await a.openPost();
		await a.openThread();

		await a.page.locator( '#ql-comment-bar .profile-settings' ).click();
		await a.page
			.locator( '.ql-profile-dropup__item[data-action="activity"]' )
			.click();

		const list = a.page.locator( '#community-ql-notification-list' );
		await expect( list ).toBeVisible();
		for ( const type of [ 'reply', 'mention', 'like' ] ) {
			await expect(
				list
					.locator( `li.ql-notification-item[data-type="${ type }"]` )
					.first(),
				`A ${ type } notification`
			).toBeVisible();
		}
		await a.page
			.locator( '#ql-notification-list .drawer-close-btn' )
			.click();
		await expect( list ).toBeHidden();
		// Closing it also closes the comments drawer, animated: the next step starts from a new page view instead.
		await a.page.reload();
		await a.openPost();
	} );

	test( 'A edits the second comment within the edit window', async () => {
		const { run } = site();
		const edited = `Second comment by A, edited, run ${ run }`;
		await a.openCommentMenu( state.second._id );
		const input = a.page.locator( '#ql-input-edit' );
		await expect( input ).toBeVisible();
		await input.click();
		await a.page.keyboard.press( 'ControlOrMeta+A' );
		await a.page.keyboard.type( edited );

		const response = await a.answerTo(
			'PATCH',
			/\/comment\/[^/]+\/edit$/,
			() =>
				a.page
					.getByRole( 'dialog' )
					.locator( 'button.save-button' )
					.click()
		);

		expect( response.status() ).toBe( 200 );
		expect( ( await response.json() ).comment.text ).toBe( edited );
		await expect( a.commentBody( state.second._id ) ).toContainText(
			edited
		);
	} );

	test( 'A deletes the second comment, which has no reply', async () => {
		await a.openCommentMenu( state.second._id );

		// The widget waits five seconds, during which the deletion can be cancelled.
		const response = await a.answerTo(
			'DELETE',
			/\/comment\/[^/]+\/delete$/,
			() =>
				a.page
					.getByRole( 'dialog' )
					.locator( 'button.delete-button' )
					.click()
		);

		expect( response.status() ).toBe( 200 );
		await expect( a.comment( state.second._id ) ).toHaveCount( 0 );
	} );

	test( 'A deletes the first comment, which has a reply, from the widget', async () => {
		// The page config turns on comments.deleteWithReplies: the API keeps a placeholder over the replies (D28).
		await a.openCommentMenu( state.first._id );
		await expect( a.page.locator( '#ql-input-edit' ) ).toHaveCount( 0 );

		const response = await a.answerTo(
			'DELETE',
			/\/comment\/[^/]+\/delete$/,
			() =>
				a.page
					.getByRole( 'dialog' )
					.locator( 'button.delete-button' )
					.click()
		);

		expect( response.status() ).toBe( 200 );
		await expect( a.comment( state.first._id ) ).toHaveCount( 0 );
	} );

	test( 'A comment deleted with a reply stays as a placeholder over the reply (D28)', async () => {
		await b.page.reload();
		await b.openPost();
		await b.openThread();
		const placeholder = b.comment( state.first._id );
		// The widget writes the placeholder in its own language (the browser's or the site's), without author, like or
		// actions; the server's English text is not shown as is.
		await expect( b.commentBody( state.first._id ) ).toContainText(
			/This comment was removed\.|Este comentario fue eliminado\./
		);
		await expect( placeholder ).toHaveAttribute( 'data-removed', 'true' );
		await expect( placeholder ).not.toContainText( 'First comment by A' );
		await expect(
			placeholder.locator(
				':scope > .ql-thread__header .ql-thread__author, :scope > .ql-thread__header [class*="like"]'
			)
		).toHaveCount( 0 );
		await expect(
			placeholder.locator(
				':scope > .ql-thread__actions .reply-text, :scope > .ql-thread__actions .share-text'
			)
		).toHaveCount( 0 );
		await placeholder
			.locator( ':scope > .ql-thread__actions .view-replies' )
			.click();
		await expect( b.commentBody( state.reply._id ) ).toContainText(
			`@${ state.handleA }`
		);
	} );

	if ( services ) {
		test( 'a comment without a captcha token is refused', async () => {
			const answer = await asMember(
				a,
				'POST',
				`comments/${ state.entity }/comment`,
				{ text: `Sent around the widget, run ${ site().run }` }
			);

			expect( answer.status ).toBe( 400 );
			expect( answer.body ).toEqual( {
				message: 'CAPTCHA token is required',
			} );
		} );
	}
}
