/**
 * A section an extension draws (src/Extensions/AdminScreen.php, specs/gamification.md §11.1 item 9). The extension's
 * script, loaded before the app, registers the screen by slug:
 *
 *     window.QueloraCommentsAdminScreens[ slug ] = { mount( element, context ) { …; return unmount; } };
 *
 * The screen draws itself into the element this component renders, with `context` holding the admin API's root and
 * nonce, the user's locale and capabilities (dark mode is the `quelora-comments-dark` class on `<html>`), and the
 * returned `unmount`, if any, runs when the user leaves the section. A screen that is not registered once the page
 * has loaded, or whose `mount` throws, shows an error instead.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import CircularProgress from '@mui/material/CircularProgress';
import { screenOf } from './extensionScreens';

/**
 * @param {Object} props
 * @param {string} props.slug      The section.
 * @param {Object} props.bootstrap The bootstrap object (platform/bootstrap.js).
 * @return {Element} The section.
 */
export default function ExtensionScreen( { slug, bootstrap } ) {
	const { t } = useTranslation();
	const element = useRef( null );
	const [ state, setState ] = useState( () =>
		screenOf( slug ) ? 'ready' : 'waiting'
	);

	// A script WordPress printed after the app's registers its screen by the time the page has loaded.
	useEffect( () => {
		if ( state !== 'waiting' ) {
			return undefined;
		}
		const check = () => setState( screenOf( slug ) ? 'ready' : 'missing' );
		if ( document.readyState === 'complete' ) {
			check();
			return undefined;
		}
		window.addEventListener( 'load', check );
		return () => window.removeEventListener( 'load', check );
	}, [ slug, state ] );

	useEffect( () => {
		const screen = screenOf( slug );
		const target = element.current;
		if ( state !== 'ready' || ! screen || ! target ) {
			return undefined;
		}
		let unmount;
		try {
			unmount = screen.mount( target, {
				restRoot: bootstrap.restRoot,
				nonce: bootstrap.nonce,
				locale: bootstrap.locale,
				caps: { ...bootstrap.caps },
			} );
		} catch {
			setState( 'failed' );
			return undefined;
		}
		return () => {
			if ( typeof unmount === 'function' ) {
				try {
					unmount();
				} catch {
					// The section is gone either way.
				}
			}
			target.replaceChildren();
		};
	}, [ slug, state, bootstrap ] );

	if ( state === 'missing' || state === 'failed' ) {
		return (
			<Alert severity="error" data-testid="qlc-extension-unavailable">
				{ t( 'admin.extension_unavailable' ) }
			</Alert>
		);
	}
	return (
		<>
			{ state === 'waiting' && <CircularProgress /> }
			<Box ref={ element } data-testid={ `qlc-extension-${ slug }` } />
		</>
	);
}
