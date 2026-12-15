/**
 * The text of a code the cloud routes answer (`cloud.code.<code>`), in the user's language; the server's English
 * text, or a generic one, for a code the app does not know (a newer server, a package problem the import names).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import { codeKey, failureOf, problemCodes } from './cloud';

/**
 * @return {{codeText: (code: ?string, fallback?: ?string) => string, errorText: (error: Object) => string,
 *         problemText: (problem: ?{code: string, message: string}) => string}} The text of a code, of a failed
 *         request, and of the problem an upload or a download from Quelora Cloud stopped with.
 */
export default function useCloudText() {
	const { t, i18n } = useTranslation();
	const codeText = useCallback(
		( code, fallback = null ) => {
			const key = codeKey( code );
			if ( code && i18n.exists( key ) ) {
				return t( key );
			}
			return fallback || t( 'cloud.code.unknown' );
		},
		[ t, i18n ]
	);
	const errorText = useCallback(
		( error ) => {
			const { code, text } = failureOf( error );
			if ( ! code && ! text && error?.code === 'ERR_NETWORK' ) {
				return t( 'cloud.code.network' );
			}
			return codeText( code, text );
		},
		[ codeText, t ]
	);
	const problemText = useCallback(
		( problem ) => {
			const known = problemCodes( problem?.code ).find( ( code ) =>
				i18n.exists( codeKey( code ) )
			);
			return known
				? t( codeKey( known ) )
				: problem?.message || t( 'cloud.code.unknown' );
		},
		[ t, i18n ]
	);
	return { codeText, errorText, problemText };
}
