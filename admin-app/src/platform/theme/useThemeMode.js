/**
 * The light/dark mode of the app (decision D57): kept per WordPress user in the browser's storage, under the
 * plugin's `qlc:` prefix, and set as `data-theme` on the app's root element, so the app's dark CSS variables apply
 * inside the app only. On the admin page a class on `<html>` also darkens the page around the app; WordPress's own
 * menu and admin bar keep their colors.
 *
 * SPDX-License-Identifier: MIT
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useState,
} from 'react';
import { ROOT_ID } from '../emotion/createScopedCache';

/**
 * The class on `<html>` that darkens the page around the app (AdminAssets::DARK_CLASS).
 */
export const DARK_PAGE_CLASS = 'quelora-comments-dark';

/**
 * Reads the stored mode.
 *
 * @param {string} key Storage key.
 * @return {'light'|'dark'} The mode.
 */
function storedMode( key ) {
	try {
		return window.localStorage.getItem( key ) === 'dark' ? 'dark' : 'light';
	} catch {
		// Storage can be disabled; the app then starts light.
		return 'light';
	}
}

/**
 * The mode and a function that switches it.
 *
 * @param {number}  userId     The WordPress user id.
 * @param {boolean} [darkPage] Whether the page around the app follows the mode (the admin page; not the editor's
 *                             dialog).
 * @return {[string, () => void]} `[mode, toggleMode]`.
 */
export function useThemeMode( userId, darkPage = false ) {
	const key = `qlc:theme:${ userId }`;
	const [ mode, setMode ] = useState( () => storedMode( key ) );

	useEffect( () => {
		document.getElementById( ROOT_ID )?.setAttribute( 'data-theme', mode );
		// The page around the app follows (src/Admin/App/AdminAssets.php, which sets the class before the first paint).
		if ( darkPage ) {
			document.documentElement.classList.toggle(
				DARK_PAGE_CLASS,
				mode === 'dark'
			);
		}
		try {
			window.localStorage.setItem( key, mode );
		} catch {
			// Not kept: the next page load starts light.
		}
	}, [ key, mode, darkPage ] );

	const toggleMode = useCallback(
		() =>
			setMode( ( current ) => ( current === 'dark' ? 'light' : 'dark' ) ),
		[]
	);

	return [ mode, toggleMode ];
}

/**
 * The mode and its toggle, for components below the app's root (the theme switch).
 */
export const ThemeModeContext = createContext( {
	mode: 'light',
	toggleMode: () => {},
} );

/**
 * Reads ThemeModeContext.
 *
 * @return {{mode: string, toggleMode: () => void}} The mode and its toggle.
 */
export function useThemeModeContext() {
	return useContext( ThemeModeContext );
}
