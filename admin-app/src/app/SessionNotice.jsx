/**
 * The expired-session notice (specs/admin-ui-porting.md §2.4): the admin API answered 401, or the nonce could not
 * be refreshed. The dashboard redirected to its login page; in wp-admin the user reloads, and WordPress asks for
 * the login if needed. The alert itself (./SessionExpiredAlert.jsx) loads when the session expires, not with the
 * app.
 *
 * SPDX-License-Identifier: MIT
 */
import { lazy, Suspense, useEffect, useState } from 'react';
import { SESSION_EXPIRED_EVENT } from '../platform/http/client';

const SessionExpiredAlert = lazy(
	() =>
		import(
			/* webpackChunkName: "session-expired" */ './SessionExpiredAlert'
		)
);

/**
 * @return {Element|null} The notice, once the session has expired.
 */
export default function SessionNotice() {
	const [ expired, setExpired ] = useState( false );

	useEffect( () => {
		const onExpired = () => setExpired( true );
		window.addEventListener( SESSION_EXPIRED_EVENT, onExpired );
		return () =>
			window.removeEventListener( SESSION_EXPIRED_EVENT, onExpired );
	}, [] );

	if ( ! expired ) {
		return null;
	}
	return (
		<Suspense fallback={ null }>
			<SessionExpiredAlert />
		</Suspense>
	);
}
