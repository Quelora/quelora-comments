/**
 * The top of the React tree: the user's light/dark mode, the providers and the app.
 *
 * SPDX-License-Identifier: MIT
 */
import { useMemo } from 'react';
import { ThemeModeContext, useThemeMode } from '../platform/theme/useThemeMode';
import AppProviders from './AppProviders';
import AdminApp from './AdminApp';

/**
 * @param {Object}  props
 * @param {Object}  props.bootstrap  The bootstrap object (platform/bootstrap.js).
 * @param {boolean} props.rtl        Whether the interface language is right to left.
 * @param {Object}  props.dateLocale date-fns locale of the interface language.
 * @return {Element} The app.
 */
export default function AdminRoot( { bootstrap, rtl, dateLocale } ) {
	const [ mode, toggleMode ] = useThemeMode( bootstrap.user.id, true );
	const themeMode = useMemo(
		() => ( { mode, toggleMode } ),
		[ mode, toggleMode ]
	);

	return (
		<ThemeModeContext.Provider value={ themeMode }>
			<AppProviders rtl={ rtl } mode={ mode } dateLocale={ dateLocale }>
				<AdminApp bootstrap={ bootstrap } />
			</AppProviders>
		</ThemeModeContext.Provider>
	);
}
