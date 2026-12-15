/**
 * The common components the list and statistics screens are built from (specs/admin-ui-porting.md T7): the date
 * range bar, the text field, the light/dark switch, and a paginated table fed by usePaginatedList from synthetic
 * rows held in memory, so sorting, the debounced search and the pagination can be tried without data.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Stack from '@mui/material/Stack';
import TableCell from '@mui/material/TableCell';
import TableRow from '@mui/material/TableRow';
import CustomTextField from '../../components/Common/CustomTextField';
import DateRangeSelector from '../../components/Common/DateRangeSelector';
import PaginatedTable from '../../components/Common/PaginatedTable';
import ThemeSwitcher from '../../components/Common/ThemeSwitcher';
import usePaginatedList from '../../hooks/usePaginatedList';
import { useThemeModeContext } from '../../platform/theme/useThemeMode';

/**
 * Synthetic rows.
 */
const ROWS = Array.from( { length: 23 }, ( _, index ) => ( {
	_id: `row-${ index + 1 }`,
	title: `Sample post ${ String( index + 1 ).padStart( 2, '0' ) }`,
	commentCount: ( index * 7 ) % 31,
} ) );

/**
 * An API function over ROWS with the list contract of the admin API.
 *
 * @param {string} cid           Ignored.
 * @param {Object} params        The list's parameters.
 * @param {number} params.page   1-based page.
 * @param {number} params.limit  Rows per page.
 * @param {string} params.search Text the title must contain.
 * @param {string} params.sort   `title` or `commentCount`.
 * @param {string} params.order  `asc` or `desc`.
 * @return {Promise<Object>} `{ posts, pagination: { totalItems } }`.
 */
async function sampleRows( cid, { page, limit, search, sort, order } ) {
	const found = ROWS.filter( ( row ) =>
		row.title.toLowerCase().includes( ( search || '' ).toLowerCase() )
	);
	const key = sort === 'commentCount' ? 'commentCount' : 'title';
	found.sort( ( a, b ) => {
		const diff = a[ key ] > b[ key ] ? 1 : -1;
		return order === 'asc' ? diff : -diff;
	} );
	return {
		posts: found.slice( ( page - 1 ) * limit, page * limit ),
		pagination: { totalItems: found.length },
	};
}

const HEADERS = [
	{ id: 'title', labelKey: 'clientPosts.title', sortable: true },
	{
		id: 'commentCount',
		labelKey: 'dashboard.statistics.comments',
		sortable: true,
		numeric: true,
	},
];

/**
 * @return {Element} The sample.
 */
export default function CommonSample() {
	const { t } = useTranslation();
	const { mode, toggleMode } = useThemeModeContext();
	const [ range, setRange ] = useState( { dateFrom: null, dateTo: null } );
	const [ realTime, setRealTime ] = useState( false );
	const list = usePaginatedList( sampleRows, null, { sort: 'title' } );

	const renderRow = useCallback(
		( row ) => (
			<TableRow key={ row._id } data-testid="qlc-sample-row">
				<TableCell>{ row.title }</TableCell>
				<TableCell align="right">{ row.commentCount }</TableCell>
			</TableRow>
		),
		[]
	);

	return (
		<Stack spacing={ 2 } data-testid="qlc-common-sample">
			<DateRangeSelector
				dateFrom={ range.dateFrom }
				dateTo={ range.dateTo }
				onRangeChange={ setRange }
				isRealTimeActive={ realTime }
				onRealTimeToggle={ setRealTime }
			/>
			<Stack direction="row" spacing={ 2 } alignItems="center">
				<CustomTextField
					label={ t( 'clientPosts.search' ) }
					value={ list.tempInputs.search }
					onChange={ ( event ) =>
						list.handleDebouncedFilterChange(
							'search',
							event.target.value
						)
					}
					sx={ { maxWidth: 320 } }
					inputProps={ { 'data-testid': 'qlc-sample-search' } }
				/>
				<ThemeSwitcher
					theme={ mode }
					toggleTheme={ toggleMode }
					inputProps={ { 'aria-label': mode } }
				/>
			</Stack>
			<PaginatedTable
				headers={ HEADERS }
				data={ list.data }
				loading={ list.loading }
				error={ list.error }
				pagination={ list.pagination }
				filters={ list.filters }
				fetchData={ list.fetchData }
				handleSort={ list.handleSortChange }
				handlePageChange={ list.handlePageChange }
				handleLimitChange={ list.handleLimitChange }
				renderRow={ renderRow }
			/>
		</Stack>
	);
}
