/**
 * The date pickers' localization (specs/admin-ui-porting.md §2.9): MUI X's provider with the date-fns adapter, in
 * the interface language (./DateLocaleContext.js). Components that show a date picker wrap it in this provider, so
 * the pickers and date-fns load with them, not with the app's first download.
 *
 * SPDX-License-Identifier: MIT
 */
import { useContext } from 'react';
import { LocalizationProvider } from '@mui/x-date-pickers/LocalizationProvider';
import { AdapterDateFns } from '@mui/x-date-pickers/AdapterDateFns';
import { DateLocaleContext } from './DateLocaleContext';

/**
 * @param {Object}          props
 * @param {React.ReactNode} props.children The date pickers.
 * @return {Element} The provider.
 */
export default function DatesProvider( { children } ) {
	const dateLocale = useContext( DateLocaleContext );
	return (
		<LocalizationProvider
			dateAdapter={ AdapterDateFns }
			adapterLocale={ dateLocale }
		>
			{ children }
		</LocalizationProvider>
	);
}
