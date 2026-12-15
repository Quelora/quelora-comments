/**
 * Everything the ported screens expect around them (specs/admin-ui-porting.md §4.5): the scoped emotion cache, the
 * MUI theme in the user's mode, direction and admin color scheme (decision D79), the theme's values as CSS variables
 * on the root element for the scoped legacy CSS (styles/variables.css), the date-fns locale of the interface language, a baseline that
 * normalizes only inside the app (no global `CssBaseline`, which would restyle wp-admin), and the confirmations,
 * prompts and toasts that replace the dashboard's sweetalert2 popups (§2.8).
 *
 * The date pickers' own provider is not here: it would bring the pickers' adapter and date-fns into the app's first
 * download. The components with a date picker wrap it in platform/dates/DatesProvider.jsx, which reads the locale
 * given here.
 *
 * SPDX-License-Identifier: MIT
 */
import { useMemo } from 'react';
import { CacheProvider } from '@emotion/react';
import GlobalStyles from '@mui/material/GlobalStyles';
import { ThemeProvider } from '@mui/material/styles';
import ScopedCssBaseline from '@mui/material/ScopedCssBaseline';
import { DateLocaleContext } from '../platform/dates/DateLocaleContext';
import {
	createScopedCache,
	ROOT_ID,
} from '../platform/emotion/createScopedCache';
import { readAdminColor } from '../platform/theme/adminColor';
import { createAdminTheme } from '../platform/theme/createAdminTheme';
import NotifyProvider from '../platform/notify/NotifyProvider';

/**
 * @param {Object}          props
 * @param {boolean}         props.rtl          Whether the interface is right to left.
 * @param {'light'|'dark'}  props.mode         Palette mode.
 * @param {Object}          [props.dateLocale] date-fns locale of the interface language (none for English).
 * @param {React.ReactNode} props.children     The app.
 * @return {Element} The providers.
 */
export default function AppProviders( { rtl, mode, dateLocale, children } ) {
	const cache = useMemo( () => createScopedCache( { rtl } ), [ rtl ] );
	// The admin color scheme, read once: changing it in the profile reloads the page.
	const scheme = useMemo( () => readAdminColor(), [] );
	const theme = useMemo(
		() => createAdminTheme( mode, rtl ? 'rtl' : 'ltr', scheme ),
		[ mode, rtl, scheme ]
	);
	const variables = useMemo(
		() => ( {
			[ `#${ ROOT_ID }` ]: {
				'--qlc-accent': theme.wp.accent,
				'--qlc-accent-darker-10': theme.wp.accentDarker10,
				'--qlc-accent-darker-20': theme.wp.accentDarker20,
				'--qlc-accent-text': theme.wp.accentText,
				'--qlc-popover-shadow': theme.wp.popoverShadow,
			},
		} ),
		[ theme ]
	);

	return (
		<CacheProvider value={ cache }>
			<ThemeProvider theme={ theme }>
				<GlobalStyles styles={ variables } />
				<DateLocaleContext.Provider value={ dateLocale }>
					<ScopedCssBaseline>
						<NotifyProvider>{ children }</NotifyProvider>
					</ScopedCssBaseline>
				</DateLocaleContext.Provider>
			</ThemeProvider>
		</CacheProvider>
	);
}
