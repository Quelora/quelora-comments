/**
 * Helpers of the Web Push end-to-end tests (decision D141): a stubbed browser push service, the widget's push switch
 * and the subscriptions the site stored.
 */
import { expect } from '@playwright/test';
import { sql } from './moderation.mjs';

/**
 * Stubs the browser's push service in every page of a context: a subscription with the given keys, no request to a
 * vendor. It lasts across page views and tabs of the origin, as a real one does (kept in localStorage). The
 * notification permission reads `granted`. `window.__qlcPushCalls()` lists the `subscribe` and `unsubscribe` calls.
 *
 * @param {import('@playwright/test').BrowserContext} context       The member's browser context.
 * @param {Object}                                    keys          The subscription's keys.
 * @param {string}                                    keys.endpoint The push service address.
 * @param {Buffer}                                    keys.p256dh   The browser's public key.
 * @param {Buffer}                                    keys.auth     The browser's authentication secret.
 */
export async function stubPushService( context, { endpoint, p256dh, auth } ) {
	await context.addInitScript(
		( { endpoint: address, p256dh: browserKey, auth: secret } ) => {
			const STORE = '__qlcPushKey';
			const bytes = ( text ) =>
				Uint8Array.from( atob( text ), ( c ) => c.charCodeAt( 0 ) )
					.buffer;
			const text = ( buffer ) =>
				btoa( String.fromCharCode( ...new Uint8Array( buffer ) ) );
			const calls = () =>
				JSON.parse(
					window.localStorage.getItem( '__qlcPushCalls' ) || '[]'
				);
			const call = ( name ) =>
				window.localStorage.setItem(
					'__qlcPushCalls',
					JSON.stringify( [ ...calls(), name ] )
				);
			const subscription = ( key ) => ( {
				endpoint: address,
				expirationTime: null,
				options: {
					userVisibleOnly: true,
					applicationServerKey: bytes( key ),
				},
				getKey: ( name ) =>
					bytes( 'p256dh' === name ? browserKey : secret ),
				toJSON: () => ( {
					endpoint: address,
					keys: { p256dh: browserKey, auth: secret },
				} ),
				unsubscribe: async () => {
					call( 'unsubscribe' );
					window.localStorage.removeItem( STORE );
					return true;
				},
			} );
			window.__qlcPushCalls = calls;
			// The headless browser answers `denied` whatever the context grants; a member who allowed
			// notifications has `granted`.
			Object.defineProperty( window.Notification, 'permission', {
				get: () => 'granted',
			} );
			window.Notification.requestPermission = async () => 'granted';
			window.PushManager.prototype.getSubscription = async () => {
				const key = window.localStorage.getItem( STORE );
				return key ? subscription( key ) : null;
			};
			window.PushManager.prototype.subscribe = async ( options ) => {
				call( 'subscribe' );
				const key = text( options.applicationServerKey );
				window.localStorage.setItem( STORE, key );
				return subscription( key );
			};
		},
		{
			endpoint,
			p256dh: p256dh.toString( 'base64' ),
			auth: auth.toString( 'base64' ),
		}
	);
}

/**
 * A member's stored subscriptions.
 *
 * @param {import('./browser.mjs').Visitor} member The member.
 * @return {string[]} Their endpoints.
 */
export function storedEndpoints( member ) {
	const out = sql(
		`SELECT s.endpoint FROM wp_quelora_push_subscriptions s JOIN wp_quelora_profiles p ON p._id = s.profile_id WHERE p.wp_user_id = ${ Number(
			member.user.id
		) }`
	);
	return out ? out.split( '\n' ) : [];
}

/**
 * Opens the member's settings in a new page view of their post and returns the push switch.
 *
 * @param {import('./browser.mjs').Visitor} member The member.
 * @return {Promise<import('@playwright/test').Locator>} The switch's input.
 */
export async function pushSwitch( member ) {
	await member.page.goto( member.post.url );
	await member.openPost();
	await member.openThread();
	await countPushSwitchWrites( member.page );
	await member.page.locator( '#ql-comment-bar .profile-settings' ).click();
	await member.page
		.locator( '.ql-profile-dropup__item[data-action="settings"]' )
		.click();
	const settings = member.page.locator( '#ql-community-settings' );
	await expect( settings ).toBeVisible();
	const option = settings.locator(
		'.ql-settings__option:has(> .ql-switch [data-setting-key="notifications.push"])'
	);
	await expect( option ).not.toHaveCSS( 'display', 'none' );
	// The notification switches sit in an accordion, closed when the settings open (its content keeps a size, so
	// the header's state says whether it is open).
	const header = settings.locator(
		'.ql-accordion__item:has([data-setting-key="notifications.push"]) > .ql-accordion__header'
	);
	if ( ( await header.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await header.click();
	}
	await expect( header ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( option ).toBeVisible();
	// Opening the settings sets the switches twice from the member's profile: at once from the session's copy, and
	// again from a copy the drawer fetches anew, which the widget picks up on its next 400 ms check. A click before
	// the second would be undone by it (the fetch started before the click), so the switch is returned only then.
	await expect
		.poll( () =>
			member.page.evaluate( () => window.__qlcPushSwitchWrites )
		)
		.toBe( 2 );
	return option.locator( '[data-setting-key="notifications.push"]' );
}

/**
 * Counts, from now on, the times the page's scripts set the push switch's `checked` (a click by the member is not
 * counted: the browser toggles it without the setter), in `window.__qlcPushSwitchWrites`.
 *
 * @param {import('@playwright/test').Page} page The member's page.
 */
async function countPushSwitchWrites( page ) {
	await page.evaluate( () => {
		if ( undefined === window.__qlcPushSwitchWrites ) {
			const { get, set } = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'checked'
			);
			Object.defineProperty(
				window.HTMLInputElement.prototype,
				'checked',
				{
					configurable: true,
					enumerable: true,
					get,
					set( value ) {
						if (
							'notifications.push' === this.dataset.settingKey
						) {
							window.__qlcPushSwitchWrites += 1;
						}
						set.call( this, value );
					},
				}
			);
		}
		window.__qlcPushSwitchWrites = 0;
	} );
}

/**
 * Turns a switch on or off as a member does, by clicking it.
 *
 * @param {import('@playwright/test').Locator} input The switch's input.
 * @param {boolean}                            on    Whether to turn it on.
 */
export async function turn( input, on ) {
	await expect( input ).toBeChecked( { checked: ! on } );
	// The input lies over the drawn slider, so it is what takes the click.
	await input.click();
	await expect( input ).toBeChecked( { checked: on } );
}
