/**
 * The site's saved settings (S1), read once, for screens that only look at them: the Dashboard's setup alert (task
 * 3.16, decision D147). Null while loading, when `enabled` is false (the settings API is for administrators) and when
 * the request fails (the screen then shows nothing about the setup; the Settings tab reports the failure).
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { fetchSessionClients } from '../api/settings';

/**
 * @param {boolean} enabled Whether to read the settings.
 * @return {Object|null} The site, or null.
 */
export default function useSavedSite( enabled ) {
	const [ site, setSite ] = useState( null );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		let live = true;
		fetchSessionClients()
			.then( ( [ client ] ) => {
				if ( live ) {
					setSite( client || null );
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ enabled ] );

	return site;
}
