/**
 * Helpers of the moderation screens' end-to-end tests: a post and members of a test's own, made through WP-CLI and
 * the public API as the widget does, and the site's database for what the API strips or does not show.
 */
import { createHash, randomBytes } from 'node:crypto';
import { expect } from '@playwright/test';
import { API_PATH, Visitor } from './browser.mjs';
import { site, wp } from './site.mjs';

/**
 * A user name made of markup a browser would run if the admin app rendered it, unique to the caller: profile names
 * are unique, so two specs that set the same one at the same time collide. Call it once per spec file.
 *
 * @return {string} `<b>` and eight random hexadecimal digits `</b>`: 15 characters, the most a name may have.
 */
export function markupName() {
	return `<b>${ randomBytes( 4 ).toString( 'hex' ) }</b>`;
}

/** A comment text with markup a browser would run if the admin app rendered it. */
export const TEXT_HTML = '<img src=x onerror="window.__qlcXss=1">';

/** One paragraph of a long post: plain words, no quote or markup, so it can sit inside PHP and HTML as it is. */
const PARAGRAPH =
	'Synthetic article text for the end-to-end suite. Every sentence here stands in for the body of a real post, ' +
	'long enough that the comments area sits well below the first screen, as it does on most articles. The words ' +
	'carry no meaning and no data about anyone: they only take up the room a reader scrolls through before reaching ' +
	'the conversation at the end of the page, where the widget is expected to start loading.';

/**
 * Runs SQL on the site's database.
 *
 * @param {string} statement The statement.
 * @return {string} What it printed, without column names.
 */
export function sql( statement ) {
	return wp( [ 'db', 'query', statement, '--skip-column-names' ] );
}

/**
 * A published post of the test's own.
 *
 * @param {string} title      Its title.
 * @param {number} paragraphs Paragraphs of synthetic text in its content (about 70 words each), so that the
 *                            comments area sits that far down the page; none by default.
 * @return {{id: number, title: string, entity: string}} The post and the entity the plugin derives from its node id
 *                                                         (specs/identifiers.md).
 */
export function newPost( title, paragraphs = 0 ) {
	const id = Number(
		wp( [
			'post',
			'create',
			'--post_status=publish',
			`--post_title=${ title }`,
			'--porcelain',
		] )
	);
	if ( paragraphs > 0 ) {
		// Made by PHP in the site: WP-CLI takes no content this long as an argument everywhere.
		wp( [
			'eval',
			`wp_update_post( [ 'ID' => ${ id }, 'post_content' => str_repeat( "<!-- wp:paragraph -->\n<p>${ PARAGRAPH }</p>\n<!-- /wp:paragraph -->\n\n", ${ Number(
				paragraphs
			) } ) ] );`,
		] );
	}
	const entity = createHash( 'sha256' )
		.update( `post-${ id }` )
		.digest( 'hex' )
		.slice( 0, 24 );
	return { id, title, entity };
}

/**
 * A subscriber of the test's own, logged in in a browser of their own.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string}                             login   Their login.
 * @return {Promise<Visitor>} Their browser; `visitor.user` is `{ id, login }`.
 */
export async function newMember( browser, login ) {
	const id = Number(
		wp( [
			'user',
			'create',
			login,
			`${ login }@example.test`,
			'--role=subscriber',
			`--user_pass=${ site().password }`,
			'--porcelain',
		] )
	);
	const context = await browser.newContext();
	const visitor = new Visitor( context, await context.newPage(), {
		id,
		login,
	} );
	await visitor.logIn();
	return visitor;
}

/**
 * Closes a member's browser and deletes the member.
 *
 * @param {Visitor|undefined} visitor The member's browser.
 */
export async function removeMember( visitor ) {
	if ( visitor ) {
		await visitor.close();
		wp( [ 'user', 'delete', String( visitor.user.id ), '--yes' ] );
	}
}

/**
 * A request to the public API as a member, from their page, with a token minted as the loader does.
 *
 * @param {Visitor} visitor The member's browser.
 * @param {string}  method  HTTP method.
 * @param {string}  path    Path under the API.
 * @param {Object}  body    JSON body.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
export async function asMember( visitor, method, path, body ) {
	const minted = await visitor.mint();
	return visitor.page.evaluate(
		async ( { url, verb, json, token, clientId } ) => {
			const response = await window.fetch( url, {
				method: verb,
				headers: {
					Authorization: `Bearer ${ token }`,
					'Content-Type': 'application/json',
					'X-Client-Id': clientId,
				},
				body: JSON.stringify( json ),
			} );
			return { status: response.status, body: await response.json() };
		},
		{
			url: API_PATH + path,
			verb: method,
			json: body,
			token: minted.data.token,
			clientId: wp( [ 'option', 'get', 'quelora_client_id' ] ),
		}
	);
}

/**
 * Posts a comment as a member and checks it was created.
 *
 * @param {Visitor} visitor  The member's browser.
 * @param {string}  entity   The post's entity.
 * @param {string}  text     The comment.
 * @param {string}  [parent] The comment it replies to.
 * @return {Promise<Object>} The created comment.
 */
export async function comment( visitor, entity, text, parent ) {
	const created = await asMember(
		visitor,
		'POST',
		`comments/${ entity }/comment${ parent ? `/${ parent }/reply` : '' }`,
		{ text }
	);
	expect( created.status ).toBe( 201 );
	return created.body.comment;
}

/**
 * Rows for the admin's list screens, whatever the site already holds: a post of the caller's own, a member's comment
 * on it, and a report of that comment by a second member, so the posts, users and reports screens list one row at
 * least. The shared tests site keeps such rows from earlier runs; a clean site, as the release acceptance test
 * installs (tests/release/run.sh), has none until a test makes them.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string}                             label   A short name for the logins and the post's title.
 * @return {Promise<function(): Promise<void>>} What removes the members and the post again; its `post` property is
 *                                              the post (`{ id, title, entity }`), for a test that opens it.
 */
export async function listedRows( browser, label ) {
	const stamp = Date.now();
	const post = newPost( `Quelora e2e ${ label } ${ stamp }` );
	const author = await newMember(
		browser,
		`quelora-e2e-${ label }-a-${ stamp }`
	);
	const reporter = await newMember(
		browser,
		`quelora-e2e-${ label }-r-${ stamp }`
	);
	const made = await comment(
		author,
		post.entity,
		`An e2e comment listed for the ${ label } tests`
	);
	const report = await asMember(
		reporter,
		'POST',
		`comments/${ post.entity }/comment/${ made._id }/report`,
		{ reason: 'spam', observation: '', source: 'community' }
	);
	expect( report.status ).toBe( 200 );
	const remove = async () => {
		await removeMember( author );
		await removeMember( reporter );
		wp( [ 'post', 'delete', String( post.id ), '--force' ] );
	};
	remove.post = post;
	return remove;
}
