/**
 * The emoji picker (decision D36): Emoji Mart, its data and its labels are served by the site, so opening the picker
 * and choosing an emoji make no request to another host.
 */
import { test, expect } from '@playwright/test';
import { Visitor } from './lib/browser.mjs';
import { newMember, newPost, removeMember } from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

/**
 * The vendored Emoji Mart, in the widget build.
 */
const EMOJI_PATH = '/widget/vendor/emoji-mart/';

test( 'the emoji picker opens from the site alone and inserts an emoji', async ( {
	browser,
} ) => {
	const visitor = await Visitor.create( browser, 'a' );
	await visitor.logIn();
	await visitor.openPost();
	await visitor.openThread();

	const button = visitor.page.locator(
		'.emoji-button[data-target-id="ql-input"]'
	);
	await expect( button ).toBeVisible();
	// The picker listens for clicks once Emoji Mart has loaded.
	await expect
		.poll( () => visitor.page.evaluate( () => typeof window.EmojiMart ) )
		.toBe( 'object' );
	await button.click();
	const picker = visitor.page.locator( '#ql-picker-container' );
	await expect( picker ).toBeVisible();
	// Emoji buttons, unlike the category tabs, carry their position in the grid.
	const emoji = picker.locator( 'button[aria-posinset]' ).first();
	await expect( emoji ).toBeVisible();
	await emoji.click();

	await expect( visitor.page.locator( '#ql-input' ) ).not.toHaveText( '' );
	const vendored = visitor.requests
		.map( ( request ) => request.url )
		.filter( ( url ) => url.includes( EMOJI_PATH ) )
		.map( ( url ) => new URL( url ).pathname.split( EMOJI_PATH )[ 1 ] );
	expect( vendored ).toEqual(
		expect.arrayContaining( [
			'browser.js',
			'native.json',
			'i18n/en.json',
		] )
	);
	expect( visitor.foreignRequests() ).toEqual( [] );
	await visitor.close();
} );

/** The site settings store, through WP-CLI ("Show comments": the drawer, or the box in the page on desktop). */
const STORE =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher(' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() ) ) )';

/** @return {string} The stored "Show comments" value. */
function display() {
	return wp( [ 'eval', `echo ${ STORE }->load()->thread()->display();` ] );
}

/** @param {string} value `drawer` or `inline_desktop`. */
function setDisplay( value ) {
	wp( [
		'eval',
		`${ STORE }->saveThread( [ 'display' => '${ value }' ] );`,
	] );
}

test.describe(
	'the emoji picker in the box shown in the page',
	GLOBAL_STATE,
	() => {
		test( "it takes the page's theme, not the widget's, and closes after a choice so the field shows", async ( {
			browser,
		} ) => {
			const shown = display();
			setDisplay( 'inline_desktop' );
			const made = newPost( `Quelora e2e emoji box ${ Date.now() }` );
			const url = wp( [ 'eval', `echo get_permalink( ${ made.id } );` ] );
			const member = await newMember(
				browser,
				`quelora-e2e-emo-${ Date.now() }`
			);
			try {
				const { page } = member;
				await page.goto( url );
				await expect(
					page.locator( '[data-quelora-inline-state="active"]' )
				).toHaveCount( 1 );
				await expect
					.poll( () =>
						page.evaluate( () => typeof window.EmojiMart )
					)
					.toBe( 'object' );
				// The site's widget is dark; the page, and so the box, is light.
				await page.evaluate( () =>
					document
						.getElementById( 'ql-theme-root' )
						.setAttribute( 'data-theme', 'dark' )
				);
				await expect(
					page.locator( '#ql-inline-root' )
				).toHaveAttribute( 'data-theme', 'light' );
				const field = page.locator(
					'#ql-inline-root .ql-box__compose .ql-box__field'
				);
				await field.click();
				await page
					.locator( '#ql-inline-root .ql-box__compose .emoji-button' )
					.click();
				const picker = page.locator( '#ql-picker-container' );
				await expect( picker ).toBeVisible();
				await expect(
					picker.locator( '[data-theme]' )
				).toHaveAttribute( 'data-theme', 'light' );
				await picker.locator( 'button[aria-posinset]' ).first().click();
				await expect( picker ).toBeHidden();
				await expect( field ).not.toHaveValue( '' );
				await expect( field ).toBeInViewport();
			} finally {
				setDisplay( shown );
				await removeMember( member );
				wp( [ 'post', 'delete', String( made.id ), '--force' ] );
			}
		} );
	}
);
