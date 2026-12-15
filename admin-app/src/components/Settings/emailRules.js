/**
 * Settings → E-mail notifications' form rules (EmailConfig, decision D155): the notification types and their labels,
 * the brand color's check, and the message of a test e-mail's answer. Without React, so the unit tests read it.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * Every type the plugin sends by e-mail, in the order the server lists them, with its label.
 */
export const EMAIL_TYPES = [
	{ key: 'reply', labelKey: 'admin.settings.email_type_reply' },
	{ key: 'comment', labelKey: 'admin.settings.email_type_comment' },
	{ key: 'mention', labelKey: 'admin.settings.email_type_mention' },
	{ key: 'follower', labelKey: 'admin.settings.email_type_follower' },
	{
		key: 'follow_request',
		labelKey: 'admin.settings.email_type_follow_request',
	},
	{
		key: 'follow_approved',
		labelKey: 'admin.settings.email_type_follow_approved',
	},
];

/** Where WordPress lists the plugins that send e-mail through an SMTP server. */
export const SMTP_PLUGINS_URL = 'https://wordpress.org/plugins/tags/smtp/';

const HEX = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i;

/**
 * Whether the brand color field holds something the server refuses. Empty means the template's own color.
 *
 * @param {string} value The field.
 * @return {boolean} Whether it is wrong.
 */
export function colorError( value ) {
	const text = String( value ?? '' ).trim();
	return text !== '' && ! HEX.test( text );
}

/**
 * The color the server stores for the field: null when it is empty, lowercased otherwise.
 *
 * @param {string} value The field (colorError() is false).
 * @return {string|null} The color.
 */
export function colorValue( value ) {
	const text = String( value ?? '' ).trim();
	return text === '' ? null : text.toLowerCase();
}

/**
 * The color as a native color input takes it (`#rrggbb`): `#abc` becomes `#aabbcc`; anything else the fallback.
 *
 * @param {string} value    The field.
 * @param {string} fallback A `#rrggbb` color.
 * @return {string} The color.
 */
export function pickerValue( value, fallback ) {
	const text = String( value ?? '' ).trim();
	if ( ! HEX.test( text ) ) {
		return fallback;
	}
	if ( text.length === 4 ) {
		return `#${ [ ...text.slice( 1 ) ]
			.map( ( digit ) => digit + digit )
			.join( '' ) }`.toLowerCase();
	}
	return text.toLowerCase();
}

/**
 * The message of a failed test e-mail: its translation key, its values and whether to point to an SMTP plugin.
 *
 * @param {Object} failure The rejected request.
 * @return {{key: string, values: Object, smtp: boolean}} The message.
 */
export function testFailure( failure ) {
	const data = failure?.response?.data || {};
	switch ( data.code ) {
		case 'mail_failed':
			return {
				key: 'admin.settings.email_test_failed',
				values: {},
				smtp: true,
			};
		case 'rate_limited':
			return {
				key: 'admin.settings.email_test_rate_limited',
				values: {
					minutes: Math.max(
						1,
						Math.ceil( ( Number( data.retryAfter ) || 60 ) / 60 )
					),
				},
				smtp: false,
			};
		case 'no_address':
			return {
				key: 'admin.settings.email_test_no_address',
				values: {},
				smtp: false,
			};
		default:
			return {
				key: 'admin.settings.email_error',
				values: { detail: data.error || failure?.message || '' },
				smtp: false,
			};
	}
}
