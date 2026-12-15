/**
 * The push key file of Settings → Push notifications (decision D153): its name and text for the download, a chosen
 * file read before it is sent, and the messages of the import's answers. Without DOM access, so the unit tests read
 * it. Plugin addition, not ported.
 *
 * SPDX-License-Identifier: MIT
 */

/** A key file is about 300 bytes; anything far larger is not one, and is not read. */
export const KEY_FILE_MAX_BYTES = 16384;

/** The message of each refusal: the import's codes, and `invalid_json` for a file that is not JSON. */
const IMPORT_ERRORS = {
	invalid_json: 'admin.settings.push_import_invalid_json',
	invalid_format: 'admin.settings.push_import_invalid_format',
	unsupported_version: 'admin.settings.push_import_unsupported_version',
	invalid_encoding: 'admin.settings.push_import_invalid_encoding',
	invalid_private_key: 'admin.settings.push_import_invalid_private_key',
	invalid_public_key: 'admin.settings.push_import_invalid_public_key',
	key_mismatch: 'admin.settings.push_import_key_mismatch',
};

/**
 * The download's name: `quelora-push-keys-<host>-<date the keys were made>.json`, so the files of several sites
 * (a network) or of several pairs are told apart.
 *
 * @param {string} host      The site's host name.
 * @param {number} createdAt When the keys were made (Unix time), if known.
 * @return {string} The file name.
 */
export function keyFileName( host, createdAt ) {
	const site = String( host || '' )
		.toLowerCase()
		.replace( /[^a-z0-9.-]+/g, '-' )
		.replace( /^[-.]+|[-.]+$/g, '' );
	const date =
		Number.isInteger( createdAt ) && createdAt > 0
			? new Date( createdAt * 1000 ).toISOString().slice( 0, 10 )
			: '';
	return (
		[ 'quelora-push-keys', site, date ].filter( Boolean ).join( '-' ) +
		'.json'
	);
}

/**
 * The file's text: the export's five fields, in their order, and nothing else.
 *
 * @param {Object} file The export's answer.
 * @return {string} JSON, indented, with a final newline.
 */
export function keyFileText( file ) {
	const { format, version, publicKey, privateKey, createdAt } = file;
	return (
		JSON.stringify(
			{ format, version, publicKey, privateKey, createdAt },
			null,
			2
		) + '\n'
	);
}

/**
 * Reads a chosen file's text. The site checks the keys; this only tells a file that is not JSON at all.
 *
 * @param {string} text The file's text.
 * @return {{file: Object}|{error: string}} The fields to send, or the refusal's code.
 */
export function readKeyFile( text ) {
	const raw = String( text ?? '' );
	if ( raw.length > KEY_FILE_MAX_BYTES ) {
		return { error: 'invalid_format' };
	}
	let value;
	try {
		value = JSON.parse( raw.replace( /^\uFEFF/, '' ) );
	} catch {
		return { error: 'invalid_json' };
	}
	if ( ! value || typeof value !== 'object' || Array.isArray( value ) ) {
		return { error: 'invalid_format' };
	}
	return { file: value };
}

/**
 * The message key of a refusal, or null for another failure (shown with the server's text).
 *
 * @param {string} code The refusal's code.
 * @return {string|null} The key.
 */
export function importErrorKey( code ) {
	return Object.prototype.hasOwnProperty.call( IMPORT_ERRORS, code )
		? IMPORT_ERRORS[ code ]
		: null;
}

/**
 * The message of an accepted import.
 *
 * @param {Object} answer The import's answer.
 * @return {{key: string, values: Object, severity: string}} The message key, its values and the notice's severity.
 */
export function importOutcome( answer ) {
	if ( answer?.imported === 'unchanged' ) {
		return {
			key: 'admin.settings.push_import_unchanged',
			values: {},
			severity: 'info',
		};
	}
	if ( answer?.imported === 'restored' ) {
		return {
			key: 'admin.settings.push_import_restored',
			values: {},
			severity: 'success',
		};
	}
	return answer?.removed > 0
		? {
				key: 'admin.settings.push_import_replaced_removed',
				values: { number: answer.removed },
				severity: 'success',
			}
		: {
				key: 'admin.settings.push_import_replaced',
				values: {},
				severity: 'success',
			};
}
