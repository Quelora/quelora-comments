/**
 * Translations of the gamification texts an administrator writes (task 7.10, specs/gamification.md §3.13, decision
 * D138):
 *
 * - The administrator gives a new quest a Spanish title in the quest's Translations part and saves it; the editor
 *   reads it back.
 * - A member whose widget shows Spanish (`settings.interface.defaultLanguage`, which the widget keeps) sees the
 *   Spanish title in the Karma panel; a member whose widget shows German, a language the quest has no title in, sees
 *   the base title.
 * - With comment translation set up (Google Translate, answered by the site's stand-in, tests/e2e/site/mu-plugin.php),
 *   "Translate automatically" fills the empty languages only: the Spanish title typed by the administrator stays, the
 *   site's language (English) is not asked for, and nothing is stored before the administrator saves.
 *
 * Turning gamification on and setting up translation are site-wide, so the tests run with the `@global-state` ones and
 * put both back.
 */
import { expect, test } from '@playwright/test';
import { APP_PATH, logIn, openScreen, record } from './lib/admin.mjs';
import { newMember, newPost, removeMember, sql } from './lib/moderation.mjs';
import {
	clearCaptures,
	outbound,
	restoreOptions,
	saveOptions,
} from './lib/services.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/**
 * Turns the extension on or off through the plugin's extension registry, as the admin switch does (task 7.6).
 *
 * @param {boolean} on Whether to turn it on.
 */
function switchGamification( on ) {
	wp( [
		'eval',
		"\\Quelora\\Comments\\Plugin::extensions( $GLOBALS['wpdb'], new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(), new \\Quelora\\Comments\\Extensions\\ExtensionPoints( static function () {} ) )->" +
			( on ? 'enable' : 'disable' ) +
			"( 'gamification' );",
	] );
}

/**
 * A request to the admin API as the logged-in administrator of the page, with the REST nonce.
 *
 * @param {import('@playwright/test').Page} page   The administrator's page, on the plugin's screen.
 * @param {string}                          method HTTP method.
 * @param {string}                          path   Path under the admin API.
 * @param {Object}                          [body] JSON body.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
function asAdmin( page, method, path, body ) {
	return page.evaluate(
		async ( { verb, route, json } ) => {
			const { restRoot, nonce } = window.QueloraCommentsAdmin;
			const response = await window.fetch( restRoot + route, {
				method: verb,
				headers: {
					'X-WP-Nonce': nonce,
					'Content-Type': 'application/json',
				},
				body: json ? JSON.stringify( json ) : undefined,
			} );
			return { status: response.status, body: await response.json() };
		},
		{ verb: method, route: path, json: body }
	);
}

/**
 * Opens a language's panel of the Translations part, unless it is open.
 *
 * @param {import('@playwright/test').Page} page     The administrator's page.
 * @param {string}                          language The language.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function languagePanel( page, language ) {
	const panel = page.getByTestId(
		`qlc-gamification-translation-${ language }`
	);
	const header = panel.locator(
		`#qlc-gamification-translation-${ language }-header`
	);
	if ( ( await header.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await header.click();
	}
	await expect( header ).toHaveAttribute( 'aria-expanded', 'true' );
	return panel;
}

/** The WordPress locale of each language the members read. */
const LOCALES = { es: 'es_ES', de: 'de_DE' };

test.describe( 'gamification translations', GLOBAL_STATE, () => {
	test.describe.configure( { mode: 'serial', timeout: 120 * 1000 } );

	const stamp = Date.now();
	const title = `E2E translated quest ${ stamp }`;
	const spanish = `Misión traducida ${ stamp }`;
	/** @type {import('@playwright/test').Page} */
	let admin;
	/** @type {import('./lib/browser.mjs').Visitor} */
	let member;
	/** @type {?string} */
	let questId = null;
	/** @type {string} */
	let prefix;
	/** @type {?number} */
	let postId = null;
	/** @type {Object} */
	let savedOptions;

	test.beforeAll( async ( { browser } ) => {
		prefix = wp( [ 'db', 'prefix' ] );
		savedOptions = saveOptions();
		switchGamification( true );
		admin = await ( await browser.newContext() ).newPage();
		await logIn( admin, 'admin' );
		await admin.goto( APP_PATH );
	} );

	test.afterAll( async () => {
		if ( admin && questId ) {
			await admin.goto( APP_PATH );
			await asAdmin(
				admin,
				'DELETE',
				`gamification/quests/${ questId }`
			);
		}
		switchGamification( false );
		if ( savedOptions ) {
			restoreOptions( savedOptions );
		}
		await removeMember( member );
		if ( postId ) {
			wp( [ 'post', 'delete', String( postId ), '--force' ] );
		}
		await admin?.context().close();
	} );

	test( 'the administrator enters and saves translations', async () => {
		const recorded = record( admin );
		await openScreen(
			admin,
			'&tab=gamification&section=quests',
			'qlc-gamification-quests'
		);
		await admin.getByTestId( 'qlc-gamification-quest-add' ).click();
		await admin.getByTestId( 'qlc-gamification-quest-title' ).fill( title );
		await admin.getByTestId( 'qlc-gamification-quest-target' ).fill( '5' );
		const translations = admin.getByTestId(
			'qlc-gamification-translations'
		);
		await expect( translations ).toBeVisible();
		// Twelve languages, none translated; automatic translation is not set up yet.
		await expect(
			translations.locator(
				'[data-testid^="qlc-gamification-translation-"][data-state]'
			)
		).toHaveCount( 12 );
		await expect(
			admin.getByTestId( 'qlc-gamification-translate' )
		).toBeDisabled();
		await expect(
			admin.getByTestId( 'qlc-gamification-translate-unavailable' )
		).toBeVisible();

		const es = await languagePanel( admin, 'es' );
		await es
			.getByTestId( 'qlc-gamification-translation-es-title' )
			.fill( `  ${ spanish } ` );
		await expect( es ).toHaveAttribute( 'data-state', 'complete' );
		await admin.getByTestId( 'qlc-gamification-quest-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Quest saved.'
		);
		await expect( admin ).toHaveURL( /[?&]quest=[0-9a-f]{24}\b/ );
		questId = new URL( admin.url() ).searchParams.get( 'quest' );

		const quests = await asAdmin( admin, 'GET', 'gamification/quests' );
		const stored = quests.body.find( ( quest ) => quest._id === questId );
		expect( stored.title ).toBe( title );
		expect( stored.translations ).toEqual( { es: { title: spanish } } );

		// Read back by the editor.
		await admin.reload();
		const again = await languagePanel( admin, 'es' );
		await expect(
			again.getByTestId( 'qlc-gamification-translation-es-title' )
		).toHaveValue( spanish );
		await expect(
			admin.getByTestId( 'qlc-gamification-translation-de' )
		).toHaveAttribute( 'data-state', 'none' );
		expect( recorded.errors ).toEqual( [] );
	} );

	test( 'a Spanish widget shows the Spanish title, a German one the base title', async ( {
		browser,
	} ) => {
		expect( questId ).toBeTruthy();
		const post = newPost(
			`Quelora e2e gamification translations ${ stamp }`
		);
		postId = post.id;
		member = await newMember( browser, `quelora-e2e-gamit-${ stamp }` );
		member.post = {
			id: post.id,
			url: wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] ),
		};
		const { page } = member;
		await member.openPost();

		/**
		 * The title the member's Karma panel shows for the quest, the widget showing a language.
		 *
		 * @param {string} language The language of the member's widget.
		 * @return {Promise<import('@playwright/test').Locator>} The quest's title.
		 */
		const titleIn = async ( language ) => {
			// The member's language: their widget shows it (the site's language for their browser, as
			// tests/e2e/widget-rtl.spec.mjs sets it) and their profile keeps it (`settings.interface.defaultLanguage`,
			// as the widget stores a member's choice), which the API reads. The widget's copy of the profile is dropped
			// so it reads the new one.
			sql(
				`UPDATE ${ prefix }quelora_profiles SET settings_interface_defaultLanguage = '${ language }' WHERE wp_user_id = ${ member.user.id }`
			);
			await member.context.addCookies( [
				{
					name: 'quelora_e2e_locale',
					value: LOCALES[ language ],
					url: member.origin,
				},
			] );
			await page.evaluate( () =>
				window.sessionStorage.removeItem( 'ql_profile' )
			);
			await page.reload();
			await member.openPost();
			await member.ensureThread();
			await expect( page.locator( '#ql-theme-root' ) ).toHaveAttribute(
				'lang',
				language
			);
			await page.locator( '#ql-comments .profile-settings' ).click();
			await page
				.locator(
					'#ql-comments .ql-profile-dropup__item[data-action="gamification"]'
				)
				.click();
			const panel = page.locator( '#ql-gamification' );
			await expect( panel ).toHaveClass( /\bactive\b/ );
			await expect( panel.locator( '.ql-gamification' ) ).toHaveAttribute(
				'aria-busy',
				'false'
			);
			return panel.locator(
				`.ql-gamification__quest[data-quest-id="${ questId }"] .ql-gamification__quest-title`
			);
		};

		await expect( await titleIn( 'es' ) ).toHaveText( spanish );
		await expect( await titleIn( 'de' ) ).toHaveText( title );
		expect( member.errors ).toEqual( [] );
	} );

	test( 'automatic translation fills the empty languages only, for review', async () => {
		expect( questId ).toBeTruthy();
		await admin.goto( APP_PATH );
		// Comment translation set up as the Translation settings save it: Google Translate with a synthetic key.
		const clients = await asAdmin( admin, 'GET', 'user/clients' );
		const client = clients.body.clients[ 0 ];
		client.config.translation = {
			...client.config.translation,
			enabled: true,
			provider: 'Google Translate',
			apiKey: 'e2e-google-translate-key',
		};
		const saved = await asAdmin(
			admin,
			'PUT',
			'client/update-cid',
			client
		);
		expect( saved.status, JSON.stringify( saved.body ) ).toBe( 200 );
		clearCaptures();

		const recorded = record( admin );
		await openScreen(
			admin,
			`&tab=gamification&section=quests&quest=${ questId }`,
			'qlc-gamification-quest-editor'
		);
		const button = admin.getByTestId( 'qlc-gamification-translate' );
		await expect( button ).toBeEnabled();
		await button.click();
		await expect(
			admin.getByTestId( 'qlc-gamification-translate-result' )
		).toContainText( 'Review the texts, then save.' );

		// Spanish kept as typed; English, the site's language, left empty; the others filled from the base title.
		const field = ( language ) =>
			admin.getByTestId(
				`qlc-gamification-translation-${ language }-title`
			);
		await languagePanel( admin, 'es' );
		await expect( field( 'es' ) ).toHaveValue( spanish );
		await languagePanel( admin, 'en' );
		await expect( field( 'en' ) ).toHaveValue( '' );
		for ( const language of [ 'fr', 'de', 'ja', 'he' ] ) {
			await expect( field( language ) ).toHaveValue(
				`[${ language }] ${ title }`
			);
		}
		const asked = outbound( 'google-translate' );
		expect( asked.map( ( entry ) => entry.target ).sort() ).toEqual( [
			'ar',
			'de',
			'fr',
			'he',
			'hi',
			'it',
			'ja',
			'pt',
			'ru',
			'zh',
		] );
		expect( new Set( asked.map( ( entry ) => entry.text ) ) ).toEqual(
			new Set( [ title ] )
		);

		// Nothing stored before saving.
		let quests = await asAdmin( admin, 'GET', 'gamification/quests' );
		expect(
			quests.body.find( ( quest ) => quest._id === questId ).translations
		).toEqual( { es: { title: spanish } } );
		await admin.getByTestId( 'qlc-gamification-quest-save' ).click();
		await expect( admin.getByTestId( 'qlc-toast' ) ).toContainText(
			'Quest saved.'
		);
		quests = await asAdmin( admin, 'GET', 'gamification/quests' );
		const stored = quests.body.find( ( quest ) => quest._id === questId );
		expect( Object.keys( stored.translations ) ).toEqual( [
			'ar',
			'de',
			'es',
			'fr',
			'he',
			'hi',
			'it',
			'ja',
			'pt',
			'ru',
			'zh',
		] );
		expect( stored.translations.es ).toEqual( { title: spanish } );
		expect( stored.translations.ja ).toEqual( {
			title: `[ja] ${ title }`,
		} );

		// Every language translated now: nothing left to fill.
		await expect( button ).toBeDisabled();
		expect( recorded.errors ).toEqual( [] );
	} );
} );
